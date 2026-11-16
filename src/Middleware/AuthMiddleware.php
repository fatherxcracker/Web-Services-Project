<?php
declare(strict_types=1);

namespace App\Middleware;

use App\Errors\ApiException;
use App\Logging\Logger;
use App\Repositories\TokenRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as Handler;

// works out WHO is making the request (authentication), for every request:
// - "Authorization: Bearer <token>" with a valid, unexpired token -> the 'user' attribute is that user
// - no header, or a bad / expired token -> 'user' is null: the request carries on as a guest
//
// It never rejects a request itself, so public routes keep working for guests.
// Each protected route decides WHAT is allowed (authorization) with the App\Auth\Auth helpers,
// which throw 401 for guests and 403 for users who aren't allowed.
//
// It also writes the AUTH log lines for 401, 403 and 429, with the user id only, e.g.
//   AUTH 401 GET /v1/auth/me (no token)
//   AUTH 403 user=2 POST /v1/movies
// The token and the Authorization header are never logged.
class AuthMiddleware implements MiddlewareInterface
{
    public function __construct(private TokenRepository $tokens, private Logger $logger)
    {
    }

    public function process(Request $request, Handler $handler): Response
    {
        $user = null;
        $token = null;
        $authError = null;

        $header = $request->getHeaderLine('Authorization');
        if ($header !== '') {
            if (preg_match('/^Bearer\s+(\S+)$/i', $header, $m)) {
                $user = $this->tokens->findUser($m[1]);
                $token = $user !== null ? $m[1] : null;
                $authError = $user === null ? 'Invalid or expired token' : null;
            } else {
                $authError = 'Authorization header must be: Bearer <token>';
            }
        }

        // 'authError' only gives a clearer 401 message later ("Invalid or expired token" vs "Login required")
        try {
            return $handler->handle(
                $request
                    ->withAttribute('user', $user)
                    ->withAttribute('token', $token)
                    ->withAttribute('authError', $authError)
            );
        } catch (ApiException $e) {
            $this->logDenied($request, $e, $user, $header);
            throw $e; // the ErrorHandler still builds the response
        }
    }

    private function logDenied(Request $request, ApiException $e, ?array $user, string $header): void
    {
        $status = $e->getStatus();
        $path = $request->getUri()->getPath();

        // a wrong password is logged by AuthController ("AUTH login failed user=..."), so it isn't logged twice
        if (!in_array($status, [401, 403, 429], true) || ($status === 401 && $path === '/v1/auth/login')) {
            return;
        }

        $who = $user !== null ? 'user=' . $user['id'] : match (true) {
            $header === ''                                => '(no token)',
            preg_match('/^Bearer\s+\S+$/i', $header) === 1 => '(invalid or expired token)',
            default                                       => '(malformed Authorization header)',
        };

        $this->logger->warning(
            $request->getAttribute('requestId', '-'),
            sprintf('AUTH %d %s %s %s', $status, $who, $request->getMethod(), $path)
        );
    }
}
