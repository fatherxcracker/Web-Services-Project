<?php
declare(strict_types=1);

namespace App\External;

use App\Logging\Logger;
use Composer\CaBundle\CaBundle;

// Small client for The Movie Database (TMDB) API.
// It never throws and never crashes a request. Every call returns one of:
//   ['status' => 'ok',          'data'   => [...]]   bounded, validated fields only
//   ['status' => 'unavailable', 'reason' => '...']   see REASONS below
// so the composite endpoint can always serve our own data and just mark TMDB as unavailable.
//
// Failure policy:
//   - timeout of TIMEOUT_SECONDS total (connection + response), no retries
//   - redirects are not followed, only http/https, responses over MAX_BODY_BYTES are dropped
//   - only a validated numeric tmdb_id is ever sent upstream (never user text)
//   - the API key is never logged and never returned to clients
final class TmdbClient
{
    public const REASONS = [
        'not_configured', // no TMDB_API_KEY in config.local.php
        'no_tmdb_id',     // the movie has no tmdb_id yet
        'invalid_input',  // tmdb_id or type failed validation
        'timeout',        // TMDB took longer than the timeout
        'unreachable',    // network/DNS/SSL problem
        'unauthorized',   // TMDB rejected the API key (401)
        'not_found',      // TMDB has no such id (404)
        'rate_limited',   // TMDB said slow down (429)
        'upstream_error', // TMDB returned another error status
        'bad_response',   // TMDB answered with something we can't use
    ];

    private const TIMEOUT_SECONDS = 3.0;
    private const MAX_BODY_BYTES = 1_000_000;
    private const MAX_TMDB_ID = 99_999_999;
    private const MAX_OVERVIEW = 1000;
    private const MAX_GENRES = 10;
    private const MAX_CAST = 5;
    private const MAX_NAME = 200;
    private const MAX_RUNTIME = 1000;    // same limit as our movies.runtime_minutes validation
    private const MAX_LIST_ITEMS = 20;   // TMDB sends 20 per page
    private const MAX_LIST_PAGE = 500;   // TMDB never serves pages beyond 500
    private const TYPES = ['movie', 'series'];
    private const LISTS = ['popular', 'top_rated'];

    public function __construct(
        private string $apiKey,
        private Logger $logger,
        private string $baseUrl = 'https://api.themoviedb.org/3',
        private string $imageBaseUrl = 'https://image.tmdb.org/t/p/w500',
        private float $timeoutSeconds = self::TIMEOUT_SECONDS
    ) {
        $this->baseUrl = rtrim($this->baseUrl, '/');
    }

    // builds the client from config.local.php (TMDB_API_KEY).
    // TMDB_BASE_URL (environment variable) can point it at a test server
    public static function fromConfig(Logger $logger): self
    {
        $key = defined('TMDB_API_KEY') ? (string) constant('TMDB_API_KEY') : '';
        $base = getenv('TMDB_BASE_URL') ?: 'https://api.themoviedb.org/3';

        return new self($key, $logger, $base);
    }

    // one movie or series with credits.
    // $type is our movies.type value: 'movie' or 'series' (TMDB calls series "tv")
    public function fetchDetails(?int $tmdbId, string $type, string $requestId = '-'): array
    {
        if ($tmdbId === null) {
            return $this->unavailable('no_tmdb_id', $requestId);
        }
        if ($tmdbId < 1 || $tmdbId > self::MAX_TMDB_ID || !in_array($type, self::TYPES, true)) {
            return $this->unavailable('invalid_input', $requestId, "tmdbId={$tmdbId} type={$type}");
        }

        $result = $this->getJson($this->kind($type) . '/' . $tmdbId, ['append_to_response' => 'credits'], $requestId);
        if ($result['status'] !== 'ok') {
            return $result;
        }

        $data = $this->toPublic($result['raw'], $type);
        if ($data === null) {
            $this->logger->warning($requestId, "TMDB {$this->kind($type)}/{$tmdbId}: unexpected data shape (no valid id or title)");
            return ['status' => 'unavailable', 'reason' => 'bad_response'];
        }
        return ['status' => 'ok', 'data' => $data];
    }

    // one page (20 titles) of a TMDB list, used by bin/tmdb-import.php
    // $list: 'popular' or 'top_rated'; $page: 1 to MAX_LIST_PAGE
    // data: ['items' => [...], 'totalPages' => int]; each item has tmdbId, title, overview,
    //       releaseDate, posterUrl and genre (first genre name, from $genreNames)
    public function fetchList(string $type, string $list, int $page, array $genreNames, string $requestId = '-'): array
    {
        if (!in_array($type, self::TYPES, true) || !in_array($list, self::LISTS, true) || $page < 1 || $page > self::MAX_LIST_PAGE) {
            return $this->unavailable('invalid_input', $requestId, "type={$type} list={$list} page={$page}");
        }

        $result = $this->getJson($this->kind($type) . '/' . $list, ['page' => $page], $requestId);
        if ($result['status'] !== 'ok') {
            return $result;
        }

        $rows = $result['raw']['results'] ?? null;
        if (!is_array($rows)) {
            return ['status' => 'unavailable', 'reason' => 'bad_response'];
        }

        $items = [];
        foreach (array_slice($rows, 0, self::MAX_LIST_ITEMS) as $raw) {
            $item = is_array($raw) ? $this->toListItem($raw, $genreNames) : null;
            if ($item !== null) {
                $items[] = $item;
            }
        }

        $totalPages = $result['raw']['total_pages'] ?? 1;
        return ['status' => 'ok', 'data' => [
            'items'      => $items,
            'totalPages' => is_int($totalPages) ? max(1, min($totalPages, self::MAX_LIST_PAGE)) : 1,
        ]];
    }

    // genre id -> name for movies or series, e.g. [28 => 'Action', 18 => 'Drama']
    public function fetchGenres(string $type, string $requestId = '-'): array
    {
        if (!in_array($type, self::TYPES, true)) {
            return $this->unavailable('invalid_input', $requestId, "type={$type}");
        }

        $result = $this->getJson('genre/' . $this->kind($type) . '/list', [], $requestId);
        if ($result['status'] !== 'ok') {
            return $result;
        }

        $names = [];
        foreach (is_array($result['raw']['genres'] ?? null) ? $result['raw']['genres'] : [] as $g) {
            if (is_array($g) && is_int($g['id'] ?? null) && is_string($g['name'] ?? null)) {
                $names[$g['id']] = $this->cut($g['name'], self::MAX_NAME);
            }
        }
        return ['status' => 'ok', 'data' => $names];
    }

    // shared by every call: key check, timeout, status mapping, JSON decoding and logging
    // returns ['status' => 'ok', 'raw' => array] or ['status' => 'unavailable', 'reason' => ...]
    private function getJson(string $path, array $query, string $requestId): array
    {
        if (trim($this->apiKey) === '') {
            return $this->unavailable('not_configured', $requestId, 'no TMDB key in config.local.php');
        }

        $url = $this->baseUrl . '/' . $path . '?' . http_build_query(
            ['api_key' => $this->apiKey, 'language' => 'en-US'] + $query
        );

        $start = hrtime(true);
        $result = $this->httpGet($url);
        $ms = (hrtime(true) - $start) / 1e6;

        // log the path only: the full URL contains the API key
        $logLine = sprintf('TMDB GET /%s -> %s %.0fms', $path, $result['error'] ?? (string) $result['status'], $ms);

        if ($result['error'] !== null) {
            $detail = $result['detail'] !== null ? ' (' . $this->redact($result['detail']) . ')' : '';
            $this->logger->warning($requestId, $logLine . $detail);
            return ['status' => 'unavailable', 'reason' => $result['error']];
        }

        $reason = match (true) {
            $result['status'] === 200 => null,
            $result['status'] === 401 => 'unauthorized',
            $result['status'] === 404 => 'not_found',
            $result['status'] === 429 => 'rate_limited',
            default                   => 'upstream_error',
        };
        if ($reason !== null) {
            $this->logger->warning($requestId, $logLine);
            return ['status' => 'unavailable', 'reason' => $reason];
        }

        $raw = json_decode($result['body'], true);
        if (!is_array($raw)) {
            $this->logger->warning($requestId, $logLine . ' (unusable body)');
            return ['status' => 'unavailable', 'reason' => 'bad_response'];
        }

        $this->logger->info($requestId, $logLine);
        return ['status' => 'ok', 'raw' => $raw];
    }

    // one entry of a popular/top_rated list (lists only have genre ids, not names)
    private function toListItem(array $raw, array $genreNames): ?array
    {
        $id = $raw['id'] ?? null;
        $title = $raw['title'] ?? $raw['name'] ?? null;
        if (!is_int($id) || $id < 1 || $id > self::MAX_TMDB_ID || !is_string($title) || trim($title) === '') {
            return null;
        }

        $genre = null;
        foreach (is_array($raw['genre_ids'] ?? null) ? $raw['genre_ids'] : [] as $gid) {
            if (is_int($gid) && isset($genreNames[$gid])) {
                $genre = $genreNames[$gid];
                break;
            }
        }

        $overview = $raw['overview'] ?? null;

        return [
            'tmdbId'      => $id,
            'title'       => $this->cut($title, self::MAX_NAME),
            'overview'    => is_string($overview) && trim($overview) !== '' ? $this->cut($overview, self::MAX_OVERVIEW) : null,
            'releaseDate' => $this->date($raw['release_date'] ?? $raw['first_air_date'] ?? null),
            'posterUrl'   => $this->posterUrl($raw['poster_path'] ?? null),
            'genre'       => $genre,
        ];
    }

    // movies: "runtime"; series: typical episode length ("episode_run_time" list, which TMDB often
    // leaves empty, so fall back to the last aired episode's runtime). null if unknown or out of range
    private function runtime(array $raw, string $type): ?int
    {
        $candidates = $type === 'series'
            ? [($raw['episode_run_time'] ?? [])[0] ?? null, $raw['last_episode_to_air']['runtime'] ?? null]
            : [$raw['runtime'] ?? null];

        foreach ($candidates as $minutes) {
            if (is_int($minutes) && $minutes >= 1 && $minutes <= self::MAX_RUNTIME) {
                return $minutes;
            }
        }
        return null;
    }

    private function kind(string $type): string
    {
        return $type === 'series' ? 'tv' : 'movie';
    }

    private function date(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? $value : null;
    }

    // poster_path looks like "/abc123.jpg"; anything else is ignored
    private function posterUrl(mixed $path): ?string
    {
        return is_string($path) && preg_match('#^/[A-Za-z0-9._-]+\.(jpg|jpeg|png)$#', $path)
            ? $this->imageBaseUrl . $path
            : null;
    }

    // keep only the fields we need, check their types and cap their sizes
    private function toPublic(array $raw, string $type): ?array
    {
        $id = $raw['id'] ?? null;
        $title = $raw['title'] ?? $raw['name'] ?? null;
        if (!is_int($id) || !is_string($title) || trim($title) === '') {
            return null;
        }

        $date = $this->date($raw['release_date'] ?? $raw['first_air_date'] ?? null);
        $posterUrl = $this->posterUrl($raw['poster_path'] ?? null);

        $vote = $raw['vote_average'] ?? null;
        $voteAverage = is_int($vote) || is_float($vote) ? round(max(0, min(10, (float) $vote)), 1) : null;
        $voteCount = is_int($raw['vote_count'] ?? null) && $raw['vote_count'] >= 0 ? $raw['vote_count'] : null;

        $genres = [];
        foreach (array_slice(is_array($raw['genres'] ?? null) ? $raw['genres'] : [], 0, self::MAX_GENRES) as $g) {
            if (is_array($g) && is_string($g['name'] ?? null)) {
                $genres[] = $this->cut($g['name'], self::MAX_NAME);
            }
        }

        $cast = [];
        $credits = is_array($raw['credits']['cast'] ?? null) ? $raw['credits']['cast'] : [];
        foreach ($credits as $person) {
            if (count($cast) >= self::MAX_CAST) {
                break;
            }
            if (is_array($person) && is_string($person['name'] ?? null) && trim($person['name']) !== '') {
                $cast[] = [
                    'name'      => $this->cut($person['name'], self::MAX_NAME),
                    'character' => is_string($person['character'] ?? null) && $person['character'] !== ''
                        ? $this->cut($person['character'], self::MAX_NAME)
                        : null,
                ];
            }
        }

        $overview = $raw['overview'] ?? null;

        return [
            'tmdbId'         => $id,
            'title'          => $this->cut($title, self::MAX_NAME),
            'overview'       => is_string($overview) && $overview !== '' ? $this->cut($overview, self::MAX_OVERVIEW) : null,
            'releaseDate'    => $date,
            'runtimeMinutes' => $this->runtime($raw, $type),
            'posterUrl'   => $posterUrl,
            'voteAverage' => $voteAverage,
            'voteCount'   => $voteCount,
            'genres'      => $genres,
            'cast'        => $cast,
            'tmdbUrl'     => 'https://www.themoviedb.org/' . $this->kind($type) . '/' . $id,
        ];
    }

    // GET with a hard timeout and a size cap. Uses cURL when available, otherwise PHP streams.
    // returns ['status' => int, 'body' => string, 'error' => ?reason, 'detail' => ?string]
    private function httpGet(string $url): array
    {
        if (!preg_match('#^https?://#i', $url)) {
            return ['status' => 0, 'body' => '', 'error' => 'unreachable', 'detail' => 'only http/https allowed'];
        }

        return function_exists('curl_init') ? $this->curlGet($url) : $this->streamGet($url);
    }

    private function curlGet(string $url): array
    {
        $body = '';
        $tooLarge = false;
        $ch = curl_init($url);

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER    => false,
            CURLOPT_FOLLOWLOCATION    => false,
            CURLOPT_PROTOCOLS         => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT_MS => (int) ($this->timeoutSeconds * 1000),
            CURLOPT_TIMEOUT_MS        => (int) ($this->timeoutSeconds * 1000),
            CURLOPT_HTTPHEADER        => ['Accept: application/json'],
            CURLOPT_SSL_VERIFYPEER    => true,
            CURLOPT_SSL_VERIFYHOST    => 2,
            CURLOPT_USERAGENT         => 'CineCritique/1.0',
            // stop reading once the response is bigger than MAX_BODY_BYTES
            CURLOPT_WRITEFUNCTION     => function ($ch, string $chunk) use (&$body, &$tooLarge): int {
                if (strlen($body) + strlen($chunk) > self::MAX_BODY_BYTES) {
                    $tooLarge = true;
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);

        // use our own certificate list, so HTTPS works even when php.ini's curl.cainfo is missing or wrong
        $caFile = $this->caFile();
        if ($caFile !== null) {
            curl_setopt($ch, CURLOPT_CAINFO, $caFile);
        }

        curl_exec($ch);
        $errno = curl_errno($ch);
        $detail = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        // no curl_close(): it does nothing since PHP 8.0 and is deprecated in PHP 8.5;
        // the handle is freed automatically when $ch goes out of scope
        unset($ch);

        if ($tooLarge) {
            return ['status' => $status, 'body' => '', 'error' => 'bad_response', 'detail' => 'response too large'];
        }
        if ($errno === CURLE_OPERATION_TIMEDOUT) {
            return ['status' => 0, 'body' => '', 'error' => 'timeout', 'detail' => null];
        }
        if ($errno !== 0) {
            return ['status' => 0, 'body' => '', 'error' => 'unreachable', 'detail' => $detail];
        }

        return ['status' => $status, 'body' => $body, 'error' => null, 'detail' => null];
    }

    private function streamGet(string $url): array
    {
        $ssl = ['verify_peer' => true, 'verify_peer_name' => true];
        if (($caFile = $this->caFile()) !== null) {
            $ssl['cafile'] = $caFile;
        }

        $context = stream_context_create([
            'http' => [
                'method'          => 'GET',
                'timeout'         => $this->timeoutSeconds,
                'follow_location' => 0,
                'ignore_errors'   => true, // still read the body of 4xx/5xx responses
                'header'          => "Accept: application/json\r\nUser-Agent: CineCritique/1.0\r\n",
            ],
            'ssl' => $ssl,
        ]);

        $start = microtime(true);
        $fp = @fopen($url, 'r', false, $context);
        if ($fp === false) {
            $err = error_get_last()['message'] ?? 'connection failed';
            // PHP's message doesn't always say "timed out", so also check how long we waited
            $isTimeout = stripos($err, 'timed out') !== false
                || microtime(true) - $start >= $this->timeoutSeconds * 0.95;
            return ['status' => 0, 'body' => '', 'error' => $isTimeout ? 'timeout' : 'unreachable', 'detail' => $err];
        }

        $body = (string) stream_get_contents($fp, self::MAX_BODY_BYTES + 1);
        $meta = stream_get_meta_data($fp);
        fclose($fp);

        if ($meta['timed_out'] ?? false) {
            return ['status' => 0, 'body' => '', 'error' => 'timeout', 'detail' => null];
        }
        if (strlen($body) > self::MAX_BODY_BYTES) {
            return ['status' => 0, 'body' => '', 'error' => 'bad_response', 'detail' => 'response too large'];
        }

        $status = 0;
        foreach ($meta['wrapper_data'] ?? [] as $header) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', (string) $header, $m)) {
                $status = (int) $m[1];
            }
        }

        return ['status' => $status, 'body' => $body, 'error' => null, 'detail' => null];
    }

    // HTTPS certificate list from the composer/ca-bundle package: the system's list if PHP can find
    // a working one, otherwise the Mozilla list shipped with the package. Certificates are still checked;
    // this only tells PHP where the list is. Returns null if the package isn't installed.
    private function caFile(): ?string
    {
        static $path = false;
        if ($path === false) {
            $path = class_exists(CaBundle::class) ? CaBundle::getSystemCaRootBundlePath() : null;
        }
        return $path;
    }

    private function unavailable(string $reason, string $requestId, ?string $detail = null): array
    {
        $this->logger->info($requestId, 'TMDB skipped: ' . $reason . ($detail ? " ({$detail})" : ''));
        return ['status' => 'unavailable', 'reason' => $reason];
    }

    // error messages from cURL/PHP can contain the full URL; never let the API key reach the log
    private function redact(string $text): string
    {
        $text = preg_replace('/api_key=[^&\s)\'"]*/i', 'api_key=***', $text);
        return $this->apiKey !== '' ? str_replace($this->apiKey, '***', $text) : $text;
    }

    private function cut(string $text, int $max): string
    {
        $text = trim($text);
        return mb_strlen($text) > $max ? mb_substr($text, 0, $max - 1) . '…' : $text;
    }
}
