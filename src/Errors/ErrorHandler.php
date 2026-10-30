<?php
declare(strict_types=1);

namespace App\Errors;

use JsonException;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Exception\HttpException;
use Slim\Exception\HttpMethodNotAllowedException;
use Slim\Exception\HttpNotFoundException;
use Throwable;

// global exception handler: every error in the app ends up here
// and leaves as the same safe JSON shape:
// {"error":{"status":404,"code":"NOT_FOUND","message":"...","requestId":"..."}}
// stack traces and PHP warnings are only written to the log, never sent to the client
class ErrorHandler
{
    private const CODES = [
        400 => 'BAD_REQUEST',
        401 => 'UNAUTHORIZED',
        403 => 'FORBIDDEN',
        404 => 'NOT_FOUND',
        405 => 'METHOD_NOT_ALLOWED',
        406 => 'NOT_ACCEPTABLE',
        409 => 'CONFLICT',
        415 => 'UNSUPPORTED_MEDIA_TYPE',
        422 => 'VALIDATION_FAILED',
        500 => 'INTERNAL_ERROR',
    ];

    public function __construct(private ResponseFactoryInterface $responseFactory)
    {
    }

    // Slim calls this with the request and the exception that was thrown
    public function __invoke(Request $request, Throwable $e): Response
    {
        // the request-ID middleware (separate issue) will set this attribute;
        // until then we make one here so every error can be matched to a log line
        $requestId = $request->getAttribute('requestId') ?? bin2hex(random_bytes(8));

        [$status, $message, $details] = $this->describe($request, $e);
        $this->log($request, $e, $status, $requestId);

        $error = [
            'status'    => $status,
            'code'      => self::CODES[$status] ?? 'ERROR',
            'message'   => $message,
            'requestId' => $requestId,
        ];
        if ($details !== null) {
            $error['details'] = $details;
        }

        $response = $this->responseFactory->createResponse($status)
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('X-Request-Id', $requestId);

        if ($e instanceof HttpMethodNotAllowedException) {
            $response = $response->withHeader('Allow', implode(', ', $e->getAllowedMethods()));
        }

        $response->getBody()->write(json_encode(['error' => $error], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        return $response;
    }

    // work out status, message and details for each kind of exception
    private function describe(Request $request, Throwable $e): array
    {
        $method = $request->getMethod();
        $path = $request->getUri()->getPath();

        return match (true) {
            // our own errors thrown from controllers
            $e instanceof ApiException => [$e->getStatus(), $e->getMessage(), $e->getDetails()],

            // Slim routing errors
            $e instanceof HttpNotFoundException => [404, "No route matches {$method} {$path}", null],
            $e instanceof HttpMethodNotAllowedException => [
                405,
                "Method {$method} not allowed on {$path}. Allowed: " . implode(', ', $e->getAllowedMethods()),
                null,
            ],
            $e instanceof HttpException => [$e->getCode(), $e->getMessage(), null],

            // broken JSON in a request body (json_decode with JSON_THROW_ON_ERROR)
            $e instanceof JsonException => [400, 'Request body is not valid JSON', null],

            // anything else is our bug (database down, PHP warning, ...): hide the details
            default => [500, 'Internal server error', null],
        };
    }

    // 4xx = client mistake, one short line; 5xx = our bug, full exception with stack trace
    private function log(Request $request, Throwable $e, int $status, string $requestId): void
    {
        $line = sprintf('[%s] %d %s %s', $requestId, $status, $request->getMethod(), $request->getUri()->getPath());

        if ($status >= 500) {
            error_log($line . ' ' . get_class($e) . ': ' . $e->getMessage()
                . ' in ' . $e->getFile() . ':' . $e->getLine() . "\n" . $e->getTraceAsString());
        } else {
            error_log($line . ' ' . $e->getMessage());
        }
    }
}
