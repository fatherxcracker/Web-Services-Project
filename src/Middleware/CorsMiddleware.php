<?php
declare(strict_types=1);

namespace App\Middleware;

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as Handler;

// CORS for the API (/v1/...), so browser clients on another origin (e.g. client/ on port 5500)
// can call it.
//
//   Preflight (OPTIONS + Origin + Access-Control-Request-Method):
//     allowed origin     -> 204 with the Access-Control-Allow-* headers, the route is never run
//     not allowed origin -> 403 in the standard error shape (the browser then blocks the request)
//   Normal request with an allowed Origin -> the response gets Access-Control-Allow-Origin
//   Normal request from any other origin  -> no CORS headers, so the browser won't let that page read it
//   No Origin header (same-origin pages, curl, the PHP consumer) -> untouched
//
// Only listed origins are allowed (never "*"). The list comes from CORS_ALLOWED_ORIGINS in
// config.local.php, or the CORS_ALLOWED_ORIGINS environment variable (comma-separated).
// Sits outside the error middleware, so error responses (404, 422, 500...) get the headers too.
class CorsMiddleware implements MiddlewareInterface
{
    public const DEFAULT_ORIGINS = ['http://localhost:5500', 'http://127.0.0.1:5500'];

    private const METHODS = 'GET, POST, PUT, PATCH, DELETE, OPTIONS';
    // Authorization is listed already for the Build 3 bearer tokens
    private const HEADERS = 'Accept, Content-Type, X-Request-Id, Authorization';
    // headers the client's JavaScript may read (Location after a 201, the request id for errors)
    private const EXPOSE = 'Location, X-Request-Id';
    private const MAX_AGE_SECONDS = 600; // browsers may cache a preflight for 10 minutes

    /** @param string[] $allowedOrigins */
    public function __construct(private ResponseFactoryInterface $responses, private array $allowedOrigins)
    {
    }

    public static function fromConfig(ResponseFactoryInterface $responses): self
    {
        $list = getenv('CORS_ALLOWED_ORIGINS')
            ?: (defined('CORS_ALLOWED_ORIGINS') ? (string) constant('CORS_ALLOWED_ORIGINS') : '');

        $origins = $list === ''
            ? self::DEFAULT_ORIGINS
            : array_values(array_filter(array_map(fn ($o) => rtrim(trim($o), '/'), explode(',', $list))));

        return new self($responses, $origins);
    }

    public function process(Request $request, Handler $handler): Response
    {
        if (!str_starts_with($request->getUri()->getPath(), '/v1/')) {
            return $handler->handle($request);
        }

        $origin = $request->getHeaderLine('Origin');
        $allowed = $origin !== '' && in_array($origin, $this->allowedOrigins, true);

        // preflight: answer it here, before routing (Slim has no OPTIONS routes)
        if ($request->getMethod() === 'OPTIONS' && $origin !== '' && $request->hasHeader('Access-Control-Request-Method')) {
            if (!$allowed) {
                return $this->forbidden($request, $origin);
            }
            return $this->withCors($this->responses->createResponse(204), $origin)
                ->withHeader('Access-Control-Allow-Methods', self::METHODS)
                ->withHeader('Access-Control-Allow-Headers', self::HEADERS)
                ->withHeader('Access-Control-Max-Age', (string) self::MAX_AGE_SECONDS);
        }

        $response = $handler->handle($request);

        return $allowed ? $this->withCors($response, $origin) : $response;
    }

    private function withCors(Response $response, string $origin): Response
    {
        return $response
            ->withHeader('Access-Control-Allow-Origin', $origin)
            ->withHeader('Access-Control-Expose-Headers', self::EXPOSE)
            // the answer depends on Origin, so caches must not share it between origins
            ->withAddedHeader('Vary', 'Origin');
    }

    private function forbidden(Request $request, string $origin): Response
    {
        $response = $this->responses->createResponse(403)->withHeader('Content-Type', 'application/json');
        $response->getBody()->write(json_encode(['error' => [
            'status'    => 403,
            'code'      => 'FORBIDDEN',
            'message'   => "Origin {$origin} is not allowed (CORS)",
            'requestId' => (string) ($request->getAttribute('requestId') ?? ''),
        ]], JSON_UNESCAPED_SLASHES));

        return $response->withAddedHeader('Vary', 'Origin');
    }
}
