<?php
declare(strict_types=1);

namespace App\Middleware;

use App\Errors\ApiException;
use App\Http\Negotiator;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as Handler;

// Content negotiation for the API (/v1/...), so movies.html and the redirect on / are untouched.
//   Accept: application/json (default) -> JSON
//   Accept: application/xml or text/xml -> the same data as XML
//   406 -> the Accept header allows neither JSON nor XML
//   415 -> a POST/PUT/PATCH body is not application/json (XML input is planned for Build 3)
// Controllers always build JSON; when the client asked for XML this middleware converts the response.
// It throws ApiException, so the global ErrorHandler builds the standard error (in JSON or XML).
// It must sit INSIDE the error middleware.
class ContentNegotiationMiddleware implements MiddlewareInterface
{
    public function __construct(private StreamFactoryInterface $streams)
    {
    }

    public function process(Request $request, Handler $handler): Response
    {
        if (!str_starts_with($request->getUri()->getPath(), '/v1/')) {
            return $handler->handle($request);
        }

        // 1. Accept: what the client wants back
        $format = Negotiator::pick($request->getHeaderLine('Accept'));
        if ($format === null) {
            throw ApiException::notAcceptable('Not Acceptable. Supported formats: application/json, application/xml, application/yaml.');
        }

        // 2. Content-Type: only checked when a body is actually sent
        //    (POST /v1/auth/logout has no body, so it needs no Content-Type)
        $hasBody = trim((string) $request->getBody()) !== '';
        if ($hasBody && in_array($request->getMethod(), ['POST', 'PUT', 'PATCH'], true)) {
            $contentType = $request->getHeaderLine('Content-Type');
            if (!str_contains($contentType, 'application/json')) {
                throw ApiException::unsupportedMediaType('Unsupported Media Type. Please send application/json.');
            }
        }

        // controllers can read the chosen format if they ever need it
        $response = $handler->handle($request->withAttribute('format', $format));

        // tell caches the answer depends on the Accept header
        $response = $response->withAddedHeader('Vary', 'Accept');

        // 3. convert the JSON body to XML or YAML when the client asked for one of those
        if ($format !== Negotiator::JSON && str_starts_with($response->getHeaderLine('Content-Type'), 'application/json')) {
            $data = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);

            if (is_array($data)) {
                $response = $response
                    ->withBody($this->streams->createStream(Negotiator::encode($data, $format)))
                    ->withHeader('Content-Type', Negotiator::contentType($format));
            }
        }

        return $response;
    }
}
