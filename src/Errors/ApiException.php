<?php
declare(strict_types=1);

namespace App\Errors;

use RuntimeException;
use Throwable;

// throw this from controllers when the client did something wrong
// the ErrorHandler turns it into the standard JSON error response
class ApiException extends RuntimeException
{
    // extra response headers, e.g. Retry-After on a 429
    private array $headers = [];

    public function __construct(
        private int $status,
        string $message,
        private ?array $details = null,
        ?Throwable $previous = null
    ) {
        parent::__construct($message, $status, $previous);
    }

    public function getStatus(): int
    {
        return $this->status;
    }

    public function getHeaders(): array
    {
        return $this->headers;
    }

    // extra info, e.g. which fields failed validation
    public function getDetails(): ?array
    {
        return $this->details;
    }

    // 400: request is malformed (bad query parameter, broken JSON body)
    public static function badRequest(string $message, ?array $details = null): self
    {
        return new self(400, $message, $details);
    }

    // 401: no token, or the token is invalid or expired (the ErrorHandler adds WWW-Authenticate: Bearer)
    public static function unauthorized(string $message = 'Authentication required'): self
    {
        return new self(401, $message);
    }

    // 403: logged in, but not allowed to do this (wrong role, or someone else's resource)
    public static function forbidden(string $message = 'You are not allowed to do this'): self
    {
        return new self(403, $message);
    }

    // 404: the resource does not exist
    public static function notFound(string $message): self
    {
        return new self(404, $message);
    }

    // 406: client asked for a format we can't produce (Accept header)
    public static function notAcceptable(string $message): self
    {
        return new self(406, $message);
    }

    // 409: the request is valid but clashes with what already exists (e.g. email already registered)
    public static function conflict(string $message): self
    {
        return new self(409, $message);
    }

    // 429: too many attempts; Retry-After tells the client how many seconds to wait
    public static function tooManyRequests(string $message, int $retryAfterSeconds): self
    {
        $e = new self(429, $message);
        $e->headers['Retry-After'] = (string) $retryAfterSeconds;
        return $e;
    }

    // 415: client sent a body format we don't accept (Content-Type header)
    public static function unsupportedMediaType(string $message): self
    {
        return new self(415, $message);
    }

    // 422: body is valid JSON but the values break the rules
    // $errors = [['field' => 'rating', 'message' => 'must be between 1 and 10'], ...]
    public static function validation(array $errors, string $message = 'Validation failed'): self
    {
        return new self(422, $message, $errors);
    }
}
