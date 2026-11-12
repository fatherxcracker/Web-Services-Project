<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Errors\ApiException;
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
class AuthController
{
    private const USERNAME_PATTERN = '/^[A-Za-z0-9_]{3,50}$/'; // users.username VARCHAR(50)
    private const MAX_EMAIL = 255;                              // users.email VARCHAR(255)
    private const MIN_PASSWORD = 8;
    private const MAX_PASSWORD = 72;                            // bcrypt ignores anything after 72 bytes

    // same answer for "no such email" and "wrong password", so nobody can find out which emails exist
    private const LOGIN_FAILED = 'Invalid email or password';

    // a real bcrypt hash of a random password nobody knows: checked when the email doesn't exist,
    // so an unknown email takes as long as a wrong password
    private const DUMMY_HASH = '$2y$10$jR8UKAovBk99M0ikvySxhee9iQ9uRfN6brtQXF0zsCKWbzUPRdhxK';

    public function __construct(
        private UserRepository $users,
        private TokenRepository $tokens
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

        $user = $this->users->findByEmail(strtolower(trim($email)));

        // password_verify always runs, even for an unknown email, so both failures take the same time
        $hash = $user['password_hash'] ?? self::DUMMY_HASH;
        if (!password_verify($password, $hash) || $user === null) {
            throw ApiException::unauthorized(self::LOGIN_FAILED);
        }

        if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
            $this->users->updatePasswordHash((int) $user['user_id'], password_hash($password, PASSWORD_DEFAULT));
        }

        $this->tokens->deleteExpired();
        [$token, $expiresAt] = $this->tokens->issue((int) $user['user_id']);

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
        $token = $this->requireToken($request);
        $this->tokens->revoke($token);
        return $response->withStatus(204);
    }

    // GET /v1/auth/me   Authorization: Bearer <token>
    public function me(Request $request, Response $response): Response
    {
        $token = $this->requireToken($request);
        return $this->json($response, $this->tokens->findUser($token));
    }

    // the token from "Authorization: Bearer <token>", if it is valid and not expired; otherwise 401
    // (the AuthMiddleware issue will move this check into middleware for every protected route)
    private function requireToken(Request $request): string
    {
        $header = $request->getHeaderLine('Authorization');
        if (!preg_match('/^Bearer\s+(\S+)$/i', $header, $m)) {
            throw ApiException::unauthorized('Missing bearer token');
        }
        if ($this->tokens->findUser($m[1]) === null) {
            throw ApiException::unauthorized('Invalid or expired token');
        }
        return $m[1];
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
