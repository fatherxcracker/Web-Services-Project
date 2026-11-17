<?php
declare(strict_types=1);

namespace App\Errors;

use App\Http\Negotiator;
use App\Logging\Logger;
use JsonException;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Exception\HttpException;
use Slim\Exception\HttpMethodNotAllowedException;
use Slim\Exception\HttpNotFoundException;
use Throwable;

// global exception handler: every error in the app ends up here
// and leaves as the same safe shape (JSON by default, XML or YAML if the client's Accept asks for it):
// {"error":{"status":404,"code":"NOT_FOUND","message":"...","requestId":"..."}}  (or the same in XML / YAML)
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
        429 => 'RATE_LIMITED',
        500 => 'INTERNAL_ERROR',
    ];

    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private Logger $logger
    ) {
    }

    // Slim calls this with the request and the exception that was thrown
    public function __invoke(Request $request, Throwable $e): Response
    {
        // set by RequestIdMiddleware; the fallback only matters if that middleware is ever removed
        $requestId = $request->getAttribute('requestId') ?? bin2hex(random_bytes(8));

        // Safety net: a duplicate-key error nobody caught in a controller is a 409, never a 500.
        // (The raw database message names the duplicate value, e.g. an email, so it is not logged or shown.)
        if (ApiException::isDuplicateKey($e)) {
            $e = ApiException::conflict('This item already exists');
        }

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

        // same format rules as ContentNegotiationMiddleware; if the client accepts neither (406), use JSON
        $format = Negotiator::pick($request->getHeaderLine('Accept')) ?? Negotiator::JSON;

        $response = $this->responseFactory->createResponse($status)
            ->withHeader('Content-Type', Negotiator::contentType($format))
            ->withHeader('Vary', 'Accept')
            ->withHeader('X-Request-Id', $requestId);

        if ($e instanceof HttpMethodNotAllowedException) {
            $response = $response->withHeader('Allow', implode(', ', $e->getAllowedMethods()));
        }

        // headers an ApiException asks for, e.g. Retry-After on a 429
        if ($e instanceof ApiException) {
            foreach ($e->getHeaders() as $name => $value) {
                $response = $response->withHeader($name, $value);
            }
        }

        // RFC 9110: a 401 must say which authentication scheme to use
        if ($status === 401) {
            $response = $response->withHeader('WWW-Authenticate', 'Bearer');
        }

        $body = Negotiator::encode(['error' => $error], $format);

        $response->getBody()->write($body);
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
    // (the RequestLoggingMiddleware also writes the method/path/status line with the same request ID)
    // 401, 403 and 429 log only the code: their messages are about logins and tokens, and the
    // AuthMiddleware already writes an "AUTH ..." line with the user id (never the token or password)
    private function log(Request $request, Throwable $e, int $status, string $requestId): void
    {
        $line = sprintf('%d %s %s', $status, $request->getMethod(), $request->getUri()->getPath());

        if ($status >= 500) {
            $this->logger->error($requestId, $line, $e);
        } elseif (in_array($status, [401, 403, 429], true)) {
            $this->logger->warning($requestId, $line . ' ' . self::CODES[$status]);
        } else {
            $this->logger->warning($requestId, $line . ' ' . $e->getMessage());
        }
    }
}
