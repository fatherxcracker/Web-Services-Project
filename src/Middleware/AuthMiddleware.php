<?php
declare(strict_types=1);

namespace App\Middleware;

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
class AuthMiddleware implements MiddlewareInterface
{
    public function __construct(private TokenRepository $tokens)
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
        return $handler->handle(
            $request
                ->withAttribute('user', $user)
                ->withAttribute('token', $token)
                ->withAttribute('authError', $authError)
        );
    }
}
