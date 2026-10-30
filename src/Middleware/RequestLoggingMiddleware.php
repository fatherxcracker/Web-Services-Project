<?php
declare(strict_types=1);

namespace App\Middleware;

use App\Logging\Logger;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as Handler;

// writes one log line per request: method, path, status and how long it took
// level depends on the status: INFO for 2xx/3xx, WARNING for 4xx, ERROR for 5xx
class RequestLoggingMiddleware implements MiddlewareInterface
{
    public function __construct(private Logger $logger)
    {
    }

    public function process(Request $request, Handler $handler): Response
    {
        $start = hrtime(true);
        $response = $handler->handle($request);
        $ms = (hrtime(true) - $start) / 1e6;

        $uri = $request->getUri();
        $target = $uri->getPath() . ($uri->getQuery() !== '' ? '?' . $uri->getQuery() : '');
        $status = $response->getStatusCode();
        $requestId = $request->getAttribute('requestId', '-');

        $line = sprintf('%s %s %d %.1fms', $request->getMethod(), $target, $status, $ms);

        match (true) {
            $status >= 500 => $this->logger->error($requestId, $line),
            $status >= 400 => $this->logger->warning($requestId, $line),
            default        => $this->logger->info($requestId, $line),
        };

        return $response;
    }
}
