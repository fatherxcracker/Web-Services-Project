<?php
declare(strict_types=1);

namespace App\Middleware;

use App\Errors\ApiException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as Handler;

// Lab 6 content negotiation, as Slim middleware.
//   406 -> the client's Accept header does not allow JSON
//   415 -> a POST/PUT/PATCH body is not application/json
// Only applies to the API (/v1/...), so movies.html and the redirect on / are untouched.
// It throws ApiException, so the global ErrorHandler builds the standard error JSON
// (code, requestId, X-Request-Id header). It must sit INSIDE the error middleware.
class ContentNegotiationMiddleware implements MiddlewareInterface
{
    public function process(Request $request, Handler $handler): Response
    {
        if (!str_starts_with($request->getUri()->getPath(), '/v1/')) {
            return $handler->handle($request);
        }

        // 1. Accept: what the client wants back (missing header = anything is fine)
        $accept = $request->getHeaderLine('Accept');
        if (
            $accept !== ''
            && !str_contains($accept, 'application/json')
            && !str_contains($accept, 'application/*')
            && !str_contains($accept, '*/*')
        ) {
            throw ApiException::notAcceptable('Not Acceptable. This API only provides application/json.');
        }

        // 2. Content-Type: only checked for methods that send a body
        if (in_array($request->getMethod(), ['POST', 'PUT', 'PATCH'], true)) {
            $contentType = $request->getHeaderLine('Content-Type');
            if (!str_contains($contentType, 'application/json')) {
                throw ApiException::unsupportedMediaType('Unsupported Media Type. Please send application/json.');
            }
        }

        return $handler->handle($request);
    }
}