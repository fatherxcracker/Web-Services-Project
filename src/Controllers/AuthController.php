<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Auth\Auth;
use App\Errors\ApiException;
use App\Logging\Logger;
use App\Repositories\LoginAttemptRepository;
use App\Repositories\TokenRepository;
use App\Repositories\UserRepository;
use PDOException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

// Build 3 accounts and login (SECURITY_PLAN.md section 4: opaque bearer tokens)
//   POST /v1/auth/register   create an account                  201 / 409 / 422
//   POST /v1/auth/login      email + password -> token          200 / 401
//   POST /v1/auth/logout     the token stops working            204 / 401
//   GET  /v1/auth/me         who does this token belong to?     200 / 401
//
// Log lines (logs/app.log) carry only user ids, never an email, password or token:
//   AUTH register user=6 / AUTH login ok user=1 / AUTH login failed user=1 / AUTH login failed (unknown account) / AUTH logout user=1
class AuthController
{
    private const USERNAME_PATTERN = '/^[A-Za-z0-9_]{3,50}$/'; // users.username VARCHAR(50)
    private const MAX_EMAIL = 255;                              // users.email VARCHAR(255)
    private const MIN_PASSWORD = 8;
    private const MAX_PASSWORD = 72;                            // bcrypt ignores anything after 72 bytes

    // rate limit (SECURITY_PLAN.md section 4): 5 failed logins for one email within 15 minutes -> 429.
    // The IP limit is higher, so several people behind one address (a classroom, localhost during
    // peer testing) aren't all locked out by one person's typos; it still stops one machine guessing many accounts.
    private const WINDOW_SECONDS = 15 * 60;
    private const MAX_FAILURES_PER_EMAIL = 5;
    private const MAX_FAILURES_PER_IP = 20;

    // same answer for "no such email" and "wrong password", so nobody can find out which emails exist
    private const LOGIN_FAILED = 'Invalid email or password';

    // a real bcrypt hash of a random password nobody knows: checked when the email doesn't exist,
    // so an unknown email takes as long as a wrong password
    private const DUMMY_HASH = '$2y$10$jR8UKAovBk99M0ikvySxhee9iQ9uRfN6brtQXF0zsCKWbzUPRdhxK';

    public function __construct(
        private UserRepository $users,
        private TokenRepository $tokens,
        private LoginAttemptRepository $attempts,
        private Logger $logger
    ) {
    }

    // POST /v1/auth/register   {"username":"...","email":"...","password":"..."}
    public function register(Request $request, Response $response): Response
    {
        $input = $this->readJsonObject($request);
        $errors = [];

        $username = $input['username'] ?? null;
        if (!is_string($username) || !preg_match(self::USERNAME_PATTERN, $username)) {
            $errors[] = ['field' => 'username', 'message' => 'must be 3 to 50 letters, digits or underscores'];
        }

        $email = is_string($input['email'] ?? null) ? strtolower(trim($input['email'])) : null;
        if ($email === null || mb_strlen($email) > self::MAX_EMAIL || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors[] = ['field' => 'email', 'message' => 'must be a valid email address of at most 255 characters'];
        }

        $password = $input['password'] ?? null;
        if (!is_string($password) || strlen($password) < self::MIN_PASSWORD || strlen($password) > self::MAX_PASSWORD) {
            $errors[] = ['field' => 'password', 'message' => 'must be 8 to 72 characters'];
        }

        if ($errors) {
            throw ApiException::validation($errors);
        }

        // 409 Conflict: valid request, but the email or username is already taken
        if ($this->users->emailExists($email)) {
            throw ApiException::conflict('An account with this email already exists');
        }
        if ($this->users->usernameExists($username)) {
            throw ApiException::conflict("The username $username is already taken");
        }

        try {
            $id = $this->users->create($username, $email, password_hash($password, PASSWORD_DEFAULT));
        } catch (PDOException $e) {
            // two registrations at the same moment can both pass the checks above;
            // the UNIQUE keys stop the second one (error 1062), which is also a 409
            if ((int) ($e->errorInfo[1] ?? 0) === 1062) {
                throw ApiException::conflict('This email or username is already taken');
            }
            throw $e;
        }

        $this->audit($request, "register user={$id}");

        return $this->json($response, $this->users->findById($id), 201)
            ->withHeader('Location', '/v1/auth/me');
    }

    // POST /v1/auth/login   {"email":"...","password":"..."}
    public function login(Request $request, Response $response): Response
    {
        $input = $this->readJsonObject($request);

        $email = $input['email'] ?? null;
        $password = $input['password'] ?? null;
        $errors = [];
        if (!is_string($email) || trim($email) === '') {
            $errors[] = ['field' => 'email', 'message' => 'is required'];
        }
        if (!is_string($password) || $password === '') {
            $errors[] = ['field' => 'password', 'message' => 'is required'];
        }
        if ($errors) {
            throw ApiException::validation($errors);
        }

        $email = strtolower(trim($email));
        $ip = $request->getServerParams()['REMOTE_ADDR'] ?? 'unknown';

        // too many recent failures -> 429, checked BEFORE the password, so guessing stops even
        // when the next guess would be right
        $wait = max(
            $this->attempts->secondsBlocked('email', $email, self::MAX_FAILURES_PER_EMAIL, self::WINDOW_SECONDS),
            $this->attempts->secondsBlocked('ip', $ip, self::MAX_FAILURES_PER_IP, self::WINDOW_SECONDS)
        );
        if ($wait > 0) {
            $minutes = (int) ceil($wait / 60);
            throw ApiException::tooManyRequests(
                "Too many failed logins. Try again in $minutes minute" . ($minutes === 1 ? '' : 's') . '.',
                $wait
            );
        }

        $user = $this->users->findByEmail($email);

        // password_verify always runs, even for an unknown email, so both failures take the same time
        $hash = $user['password_hash'] ?? self::DUMMY_HASH;
        if (!password_verify($password, $hash) || $user === null) {
            $this->attempts->record($email, $ip);   // counted for the rate limit (never the password)
            $this->audit($request, 'login failed ' . ($user !== null ? 'user=' . $user['user_id'] : '(unknown account)'));
            throw ApiException::unauthorized(self::LOGIN_FAILED);
        }

        $this->attempts->clearEmail($email);
        $this->attempts->deleteOld();

        if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
            $this->users->updatePasswordHash((int) $user['user_id'], password_hash($password, PASSWORD_DEFAULT));
        }

        $this->tokens->deleteExpired();
        [$token, $expiresAt] = $this->tokens->issue((int) $user['user_id']);
        $this->audit($request, 'login ok user=' . $user['user_id']);

        // the only time the token is ever shown: the database keeps just its hash
        return $this->json($response, [
            'token'     => $token,
            'tokenType' => 'Bearer',
            'expiresAt' => $expiresAt,
            'user'      => UserRepository::toPublic($user),
        ]);
    }

    // POST /v1/auth/logout   Authorization: Bearer <token>
    public function logout(Request $request, Response $response): Response
    {
        $user = Auth::requireUser($request);
        $this->tokens->revoke($request->getAttribute('token'));
        $this->audit($request, 'logout user=' . $user['id']);
        return $response->withStatus(204);
    }

    // GET /v1/auth/me   Authorization: Bearer <token>
    public function me(Request $request, Response $response): Response
    {
        return $this->json($response, Auth::requireUser($request));
    }

    // one "AUTH ..." line with the request ID (see the list at the top)
    private function audit(Request $request, string $event): void
    {
        $this->logger->info($request->getAttribute('requestId', '-'), 'AUTH ' . $event);
    }

    private function readJsonObject(Request $request): array
    {
        $input = json_decode((string) $request->getBody(), true, 512, JSON_THROW_ON_ERROR);

        if (!is_array($input) || array_is_list($input) && $input !== []) {
            throw ApiException::badRequest('Request body must be a JSON object');
        }

        return $input;
    }

    private function json(Response $response, array $payload, int $status = 200): Response
    {
        $response->getBody()->write(
            json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
        );
        return $response
            ->withHeader('Content-Type', 'application/json')
            ->withStatus($status);
    }
}
