<?php
declare(strict_types=1);

namespace App\Logging;

use Throwable;

// very small file logger: one line per entry in logs/app.log
// every line includes the request ID so all lines for one request can be found together
class Logger
{
    private string $file;

    public function __construct(?string $file = null)
    {
        $this->file = $file ?? dirname(__DIR__, 2) . '/logs/app.log';
    }

    public function info(string $requestId, string $message): void
    {
        $this->write('INFO', $requestId, $message);
    }

    public function warning(string $requestId, string $message): void
    {
        $this->write('WARNING', $requestId, $message);
    }

    // for 500s: logs the exception class, message, file:line and the stack trace
    public function error(string $requestId, string $message, ?Throwable $e = null): void
    {
        if ($e !== null) {
            $message .= ' ' . get_class($e) . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine()
                . "\n    " . str_replace("\n", "\n    ", $e->getTraceAsString());
        }
        $this->write('ERROR', $requestId, $message);
    }

    // safety net: hides anything that looks like a secret, even if some future code tries to log it.
    // The replacements don't contain the words "Bearer", "password" or "api_key",
    // so a search of the log for those words (tests/log_check.php) stays empty.
    public static function redact(string $text): string
    {
        return preg_replace([
            '/\bBearer\s+\S+/i',                          // Authorization: Bearer <token>
            '/\b[0-9a-f]{64}\b/i',                          // a login token (64 hex characters) or its hash
            '/\bapi_key=[^&\s)\'"]*/i',                    // TMDB key in a URL
            '/"password"\s*:\s*"(?:[^"\\\\]|\\\\.)*"/i', // "password":"..." in a JSON body
            '/\bpassword=[^&\s]*/i',                        // password=... in a query string or form
        ], [
            '[token hidden]',
            '[token hidden]',
            '[key hidden]',
            '"[secret hidden]"',
            '[secret hidden]',
        ], $text) ?? '[log line hidden: could not be checked]';
    }

    // e.g. 2026-10-30T15:20:01-04:00 INFO [c470fd91978a4149] GET /v1/movies/1 200 4.2ms
    private function write(string $level, string $requestId, string $message): void
    {
        $line = sprintf("%s %s [%s] %s\n", date('c'), $level, $requestId, self::redact($message));

        // logging must never break a request: if the file can't be written, fall back to the PHP error log
        try {
            $dir = dirname($this->file);
            if (!is_dir($dir)) {
                mkdir($dir, 0775, true);
            }
            if (file_put_contents($this->file, $line, FILE_APPEND | LOCK_EX) === false) {
                error_log(rtrim($line));
            }
        } catch (Throwable) {
            error_log(rtrim($line));
        }
    }
}
