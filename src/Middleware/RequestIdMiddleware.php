<?php
declare(strict_types=1);

namespace App\Middleware;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as Handler;

// gives every request an ID:
// - stored on the request as the 'requestId' attribute (used by the logger and the ErrorHandler)
// - sent back in the X-Request-Id response header
// if the client already sent a sensible X-Request-Id, we reuse it so both sides can match logs
class RequestIdMiddleware implements MiddlewareInterface
{
    public function process(Request $request, Handler $handler): Response
    {
        $incoming = $request->getHeaderLine('X-Request-Id');
        $requestId = preg_match('/^[A-Za-z0-9-]{8,64}$/', $incoming) ? $incoming : bin2hex(random_bytes(8));

        $response = $handler->handle($request->withAttribute('requestId', $requestId));

        return $response->withHeader('X-Request-Id', $requestId);
    }
}
