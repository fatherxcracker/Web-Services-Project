<?php
declare(strict_types=1);

// CineCritique API consumer: a separate PHP program that uses our API over HTTP,
// the same way any other client would (it does not touch the database or our classes).
//
//   composer start                          (in one terminal)
//   php bin/consumer.php                    (in another)
//   php bin/consumer.php --base=http://localhost:8081
//
// It walks through the main features and checks every answer:
//   1. list movies (filter, sort, pagination, following the "next" link)
//   2. the composite details endpoint (our data + reviews + TMDB)
//   3. create -> read -> update -> delete a movie as the right roles (cleans up after itself),
//      after checking that a guest gets 401 and a normal user gets 403
//   4. error handling: 404, 422, 400, 406
//   5. XML and YAML output carry the same data as JSON
//   6. XML request bodies are read like JSON ones
//   7. security: guest, bad token, wrong role, other user's data, owner, admin, duplicate
//      register (409), login rate limit (429), a token after logout, and no changed data after a denial
//   8. workflow (issue #83): one user logs in, reviews, adds to the watchlist, reads the composite and
//      logs out (allowed); then another user tries that review and gets 403. The run ends by checking
//      that this client met, and handled, 401, 403, 409, 429 and a TMDB answer (ok or unavailable)
// Exit code 0 = every check passed, 1 = something failed, 2 = the API is not running
// or can't reach its database.

const TIMEOUT_SECONDS = 10;

$opts = getopt('', ['base:', 'help']);
if (isset($opts['help'])) {
    echo "Usage: php bin/consumer.php [--base=http://localhost:8080]\n";
    exit(0);
}

$base = rtrim($opts['base'] ?? 'http://localhost:8080', '/');
if (!preg_match('#^https?://[^/\s]+$#', $base)) {
    fwrite(STDERR, "--base must look like http://localhost:8080\n");
    exit(1);
}

// ---------------------------------------------------------------------------------------
// tiny HTTP client: returns ['status' => int, 'headers' => [lowercase name => value], 'body' => string, 'json' => ?array]
// ---------------------------------------------------------------------------------------

function api(string $method, string $path, ?array $json = null, array $headers = []): array
{
    global $base;

    $headers += ['Accept' => 'application/json'];
    $body = null;
    if ($json !== null) {
        $body = json_encode($json, JSON_THROW_ON_ERROR);
        $headers += ['Content-Type' => 'application/json'];
    }
    return request($method, $base . $path, $headers, $body);
}

// logs in with a demo account (README) and returns the header to send on protected requests
function login(string $email, string $password): array
{
    $res = api('POST', '/v1/auth/login', ['email' => $email, 'password' => $password]);
    check($res['status'] === 200 && isset($res['json']['token']), "login as {$email} -> {$res['status']}");
    return ['Authorization' => 'Bearer ' . ($res['json']['token'] ?? 'none')];
}

function request(string $method, string $url, array $headers, ?string $body): array
{
    $lines = [];
    foreach ($headers as $name => $value) {
        $lines[] = "{$name}: {$value}";
    }

    $context = stream_context_create(['http' => [
        'method'          => $method,
        'header'          => implode("\r\n", $lines),
        'content'         => $body ?? '',
        'timeout'         => TIMEOUT_SECONDS,
        'ignore_errors'   => true,  // give us the body of 4xx/5xx answers too
        'follow_location' => 0,
    ]]);

    $responseBody = @file_get_contents($url, false, $context);
    if ($responseBody === false) {
        throw new RuntimeException("Could not reach {$url}");
    }

    // $http_response_header is filled in by file_get_contents (PHP 8.4+ also offers http_get_last_response_headers)
    $raw = function_exists('http_get_last_response_headers') ? http_get_last_response_headers() : ($http_response_header ?? []);
    $status = 0;
    $parsed = [];
    foreach ($raw as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
            $status = (int) $m[1];
            $parsed = [];            // only keep the headers of the final response
        } elseif (str_contains($line, ':')) {
            [$name, $value] = explode(':', $line, 2);
            $parsed[strtolower(trim($name))] = trim($value);
        }
    }

    $decoded = json_decode($responseBody, true);
    $GLOBALS['observed'][$status] = ($GLOBALS['observed'][$status] ?? 0) + 1;

    return [
        'status'  => $status,
        'headers' => $parsed,
        'body'    => $responseBody,
        'json'    => is_array($decoded) ? $decoded : null,
    ];
}

// ---------------------------------------------------------------------------------------
// output + checks
// ---------------------------------------------------------------------------------------

$passed = 0;
$failed = 0;
$observed = [];   // HTTP status => how many times the API answered with it (section 8 reports it)

function section(string $title): void
{
    echo "\n== {$title} ==\n";
}

function check(bool $ok, string $what): void
{
    global $passed, $failed;
    $ok ? $passed++ : $failed++;
    echo ($ok ? '  [PASS] ' : '  [FAIL] ') . $what . "\n";
}

function info(string $text): void
{
    echo "         {$text}\n";
}

function errorCode(array $res): string
{
    return (string) ($res['json']['error']['code'] ?? '-');
}

// one security check: the status (and the error code, when given) must match
function expectDenied(array $res, int $status, string $code, string $what): void
{
    check($res['status'] === $status && errorCode($res) === $code, "{$what} -> {$res['status']} " . errorCode($res));
}

// ---------------------------------------------------------------------------------------
// 0. is the API running?
// ---------------------------------------------------------------------------------------

echo "CineCritique consumer -> {$base}\n";

try {
    $ping = api('GET', '/v1/movies?limit=1');
} catch (RuntimeException $e) {
    fwrite(STDERR, "\nThe API is not running at {$base}. Start it with: composer start\n");
    exit(2);
}

// the server answers but can't serve movies (usually: MariaDB is not running).
// stop here instead of reporting a page of failures that all have the same cause
if ($ping['status'] !== 200) {
    $requestId = $ping['json']['error']['requestId'] ?? $ping['headers']['x-request-id'] ?? '?';
    fwrite(STDERR, "\nThe API answered GET /v1/movies with {$ping['status']} " . errorCode($ping) . ".\n"
        . "Is MariaDB running in WAMPoon? Details: search logs/app.log for {$requestId}\n");
    exit(2);
}

try {
    // -----------------------------------------------------------------------------------
    // 1. list: filter + sort + pagination
    // -----------------------------------------------------------------------------------
    section('1. List movies (top rated first, 3 per page)');

    $res = api('GET', '/v1/movies?sort=rating&order=desc&limit=3');
    check($res['status'] === 200, "GET /v1/movies?sort=rating&order=desc&limit=3 -> {$res['status']}");

    $list = $res['json'] ?? [];
    $meta = $list['metadata'] ?? [];
    check(isset($meta['totalItems'], $list['data'], $list['links']), 'response has metadata, data and links');
    check(count($list['data'] ?? []) <= 3, 'at most 3 movies on the page');
    info(($meta['totalItems'] ?? '?') . ' titles in ' . ($meta['totalPages'] ?? '?') . ' pages');

    foreach ($list['data'] ?? [] as $m) {
        info(sprintf('#%-4d %-35s %-6s %s', $m['id'], mb_strimwidth($m['title'], 0, 35, '…'),
            $m['type'], $m['averageRating'] === null ? 'no ratings' : "{$m['averageRating']}/10"));
    }

    $next = $list['links']['next'] ?? null;
    if ($next !== null) {
        $res2 = api('GET', $next);
        check($res2['status'] === 200 && ($res2['json']['metadata']['page'] ?? 0) === 2,
            "followed links.next -> page " . ($res2['json']['metadata']['page'] ?? '?'));
        check(str_contains($next, 'sort=rating'), 'links.next keeps the sort');
    }

    $res = api('GET', '/v1/movies?type=series&limit=50');
    $types = array_unique(array_column($res['json']['data'] ?? [], 'type'));
    check($res['status'] === 200 && ($types === [] || $types === ['series']), 'filter type=series only returns series');

    // -----------------------------------------------------------------------------------
    // 2. composite details
    // -----------------------------------------------------------------------------------
    $firstId = $list['data'][0]['id'] ?? 1;
    section("2. Movie details (composite) for movie #{$firstId}");

    $res = api('GET', "/v1/movies/{$firstId}/details");
    check($res['status'] === 200, "GET /v1/movies/{$firstId}/details -> {$res['status']}");

    $d = $res['json'] ?? [];
    check(isset($d['movie'], $d['reviews'], $d['tmdb'], $d['links']), 'response has movie, reviews, tmdb and links');
    check(($d['movie']['id'] ?? null) === $firstId, 'movie part is the movie we asked for');
    check(count($d['reviews']['latest'] ?? []) <= 3, 'at most 3 latest reviews');
    check(in_array($d['tmdb']['status'] ?? null, ['ok', 'unavailable'], true), 'tmdb status is ok or unavailable');

    info(($d['movie']['title'] ?? '?') . ' - ' . ($d['reviews']['totalItems'] ?? 0) . ' review(s)');
    if (($d['tmdb']['status'] ?? '') === 'ok') {
        $t = $d['tmdb']['data'];
        info("TMDB rating {$t['voteAverage']}/10, starring " . (implode(', ', array_column($t['cast'], 'name')) ?: 'n/a'));
    } elseif (isset($d['tmdb']['reason'])) {
        info("TMDB unavailable ({$d['tmdb']['reason']}) - our own data still came back");
    }

    // -----------------------------------------------------------------------------------
    // 3. create -> read -> update -> delete
    // -----------------------------------------------------------------------------------
    section('3. Create, read, update and delete a movie');

    $new = ['title' => 'Consumer Test Movie', 'type' => 'movie', 'releaseYear' => 2024, 'genre' => 'Drama'];

    // Build 3: adding a movie needs a curator (401 for a guest, 403 for a normal user)
    $res = api('POST', '/v1/movies', $new);
    check($res['status'] === 401 && errorCode($res) === 'UNAUTHORIZED', "POST /v1/movies without login -> {$res['status']}");
    $pat = login('pat@example.com', 'pat-demo-2026');       // level 1: a normal user
    $res = api('POST', '/v1/movies', $new, $pat);
    check($res['status'] === 403 && errorCode($res) === 'FORBIDDEN', "POST /v1/movies as a normal user -> {$res['status']}");

    $curator = login('rita@example.com', 'rita-demo-2026'); // level 3: may add and edit movies
    $admin = login('admin@example.com', 'admin-demo-2026'); // only admins may delete movies
    $res = api('POST', '/v1/movies', $new, $curator);
    check($res['status'] === 201, "POST /v1/movies as a curator -> {$res['status']}");

    $id = $res['json']['id'] ?? null;
    $location = $res['headers']['location'] ?? '';
    check(is_int($id) && $location === "/v1/movies/{$id}", "Location header points to the new movie ({$location})");

    if (is_int($id)) {
        try {
            $res = api('GET', $location);
            check($res['status'] === 200 && ($res['json']['title'] ?? '') === $new['title'], "GET {$location} returns what we created");

            $updated = $new + ['runtimeMinutes' => 101];
            $updated['title'] = 'Consumer Test Movie (edited)';
            $res = api('PUT', $location, $updated, $curator);
            check($res['status'] === 200 && ($res['json']['runtimeMinutes'] ?? null) === 101, "PUT {$location} -> {$res['status']}, runtime now 101");
        } finally {
            // always clean up, even if a check above threw
            $res = api('DELETE', $location, null, $curator);
            check($res['status'] === 403, "DELETE {$location} as a curator -> {$res['status']} (admins only)");
            $res = api('DELETE', $location, null, $admin);
            check($res['status'] === 204 && $res['body'] === '', "DELETE {$location} -> {$res['status']} with an empty body");
        }

        $res = api('GET', $location);
        check($res['status'] === 404, "GET {$location} after delete -> {$res['status']}");
    }

    // -----------------------------------------------------------------------------------
    // 4. errors: every one has the same shape and a request id
    // -----------------------------------------------------------------------------------
    section('4. Error handling');

    $res = api('GET', '/v1/movies/999999');
    check($res['status'] === 404 && errorCode($res) === 'NOT_FOUND', "unknown movie -> {$res['status']} " . errorCode($res));
    check(($res['json']['error']['requestId'] ?? '') === ($res['headers']['x-request-id'] ?? 'x'),
        'error requestId matches the X-Request-Id header');

    $res = api('POST', '/v1/movies', ['title' => '', 'type' => 'film'], $curator ?? []);
    $fields = array_column($res['json']['error']['details'] ?? [], 'field');
    check($res['status'] === 422 && errorCode($res) === 'VALIDATION_FAILED', "invalid movie -> {$res['status']} " . errorCode($res));
    check(in_array('title', $fields, true) && in_array('type', $fields, true), 'both bad fields are listed: ' . implode(', ', $fields));

    $res = request('POST', $base . '/v1/movies', ['Content-Type' => 'application/json', 'Accept' => 'application/json'] + ($curator ?? []), '{broken');
    check($res['status'] === 400 && errorCode($res) === 'BAD_REQUEST', "broken JSON -> {$res['status']} " . errorCode($res));

    $res = api('GET', '/v1/movies?sort=director');
    check($res['status'] === 422, "unknown sort -> {$res['status']} " . errorCode($res));

    // QA plan REG-06: every bad list parameter is listed in one 422
    $res = api('GET', '/v1/movies?type=cartoon&sort=director&yearFrom=2020&yearTo=1990');
    $fields = array_column($res['json']['error']['details'] ?? [], 'field');
    check($res['status'] === 422 && count(array_intersect($fields, ['type', 'sort', 'yearFrom'])) === 3,
        "type=cartoon, sort=director and yearFrom after yearTo -> {$res['status']}, fields: " . implode(', ', $fields));

    // QA plan REG-07: an absurd page number is an empty page, never a 500
    $res = api('GET', '/v1/movies?page=1e30');
    check($res['status'] === 200 && ($res['json']['data'] ?? null) === [], "page=1e30 -> {$res['status']} with an empty page");

    $res = api('GET', '/v1/movies/1', null, ['Accept' => 'text/csv']);
    check($res['status'] === 406 && errorCode($res) === 'NOT_ACCEPTABLE', "Accept: text/csv -> {$res['status']} " . errorCode($res));

    // -----------------------------------------------------------------------------------
    // 5. XML carries the same data as JSON
    // -----------------------------------------------------------------------------------
    section('5. XML and YAML output');

    $json = api('GET', "/v1/movies/{$firstId}");
    $xmlRes = api('GET', "/v1/movies/{$firstId}", null, ['Accept' => 'application/xml']);
    check($xmlRes['status'] === 200 && str_starts_with($xmlRes['headers']['content-type'] ?? '', 'application/xml'),
        'Accept: application/xml -> ' . ($xmlRes['headers']['content-type'] ?? '?'));

    // LIBXML_NONET: never fetch anything from the network while parsing
    $xml = @simplexml_load_string($xmlRes['body'], 'SimpleXMLElement', LIBXML_NONET);
    check($xml !== false, 'the XML parses');
    if ($xml !== false) {
        check((string) $xml->title === ($json['json']['title'] ?? null) && (int) $xml->id === $firstId,
            "same title in XML and JSON: \"{$xml->title}\"");
    }

    // YAML: every string is double-quoted, so the title line is exactly title: "<json-encoded title>"
    $yamlRes = api('GET', "/v1/movies/{$firstId}", null, ['Accept' => 'application/yaml']);
    check($yamlRes['status'] === 200 && str_starts_with($yamlRes['headers']['content-type'] ?? '', 'application/yaml'),
        'Accept: application/yaml -> ' . ($yamlRes['headers']['content-type'] ?? '?'));
    $titleLine = 'title: ' . json_encode($json['json']['title'] ?? '', JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    check(str_starts_with($yamlRes['body'], "---\n") && str_contains($yamlRes['body'], "\nid: {$firstId}\n")
        && str_contains($yamlRes['body'], "\n{$titleLine}\n"), "same id and title in YAML and JSON ({$titleLine})");

    $res = api('GET', '/v1/movies/999999', null, ['Accept' => 'application/yaml']);
    check($res['status'] === 404 && str_contains($res['body'], 'code: "NOT_FOUND"'), "errors in YAML too -> {$res['status']}");

    // -----------------------------------------------------------------------------------
    // 6. XML request bodies are read exactly like JSON ones
    // -----------------------------------------------------------------------------------
    section('6. XML input');

    $xmlBody = '<request><title>1984</title><type>movie</type><releaseYear>1984</releaseYear>'
        . '<genre>Drama &amp; Sci-Fi</genre><posterUrl nil="true"/></request>';
    $res = request('POST', $base . '/v1/movies', ['Content-Type' => 'application/xml', 'Accept' => 'application/json'] + $curator, $xmlBody);
    $xmlId = $res['json']['id'] ?? null;
    check($res['status'] === 201 && is_int($xmlId), "POST /v1/movies with an XML body -> {$res['status']}");

    if (is_int($xmlId)) {
        try {
            $got = api('GET', "/v1/movies/{$xmlId}")['json'] ?? [];
            // the title "1984" must stay text, the year must become a number
            check(($got['title'] ?? null) === '1984' && ($got['releaseYear'] ?? null) === 1984
                && ($got['genre'] ?? null) === 'Drama & Sci-Fi' && array_key_exists('posterUrl', $got) && $got['posterUrl'] === null,
                'saved the same as JSON: title "1984" (text), releaseYear 1984 (number), posterUrl null');
        } finally {
            api('DELETE', "/v1/movies/{$xmlId}", null, $admin);
        }
    }

    $res = request('POST', $base . '/v1/movies', ['Content-Type' => 'application/xml', 'Accept' => 'application/json'] + $curator, '<request><title>x</title');
    check($res['status'] === 400 && errorCode($res) === 'BAD_REQUEST', "broken XML -> {$res['status']} " . errorCode($res));

    $xxe = '<!DOCTYPE r [<!ENTITY x SYSTEM "file:///etc/passwd">]><request><title>&x;</title><type>movie</type></request>';
    $res = request('POST', $base . '/v1/movies', ['Content-Type' => 'application/xml', 'Accept' => 'application/json'] + $curator, $xxe);
    check($res['status'] === 400, "XML with a DOCTYPE/entity (XXE) -> {$res['status']}");

    $res = request('POST', $base . '/v1/movies', ['Content-Type' => 'application/yaml', 'Accept' => 'application/json'] + $curator, "title: x\n");
    check($res['status'] === 415 && errorCode($res) === 'UNSUPPORTED_MEDIA_TYPE', "YAML body -> {$res['status']} (not supported)");

    // -----------------------------------------------------------------------------------
    // 7. security: who may do what (docs/SECURITY_PLAN.md). Every denial is followed by a read
    //    that proves nothing changed. The API is the only way in, so "nothing changed" is checked
    //    with GET requests (the SQL version of these checks is in docs/SECURITY_TESTS.md).
    // -----------------------------------------------------------------------------------
    section('7. Security: guest, bad token, wrong user, owner and admin');

    $sam = login('sam@example.com', 'sam-demo-2026');       // level 2: another normal user
    $patId = (int) (api('GET', '/v1/auth/me', null, $pat)['json']['id'] ?? 0);
    $samId = (int) (api('GET', '/v1/auth/me', null, $sam)['json']['id'] ?? 0);
    check($patId > 0 && $samId > 0 && $patId !== $samId, "pat is user #{$patId}, sam is user #{$samId}");

    $moviesBefore = api('GET', '/v1/movies?limit=1')['json']['metadata']['totalItems'] ?? null;
    $secMovie = ['title' => 'Security Test Movie', 'type' => 'movie', 'releaseYear' => 2024];
    $res = api('POST', '/v1/movies', $secMovie, $curator);
    $secId = $res['json']['id'] ?? null;
    check($res['status'] === 201 && is_int($secId), "a test movie to attack: POST /v1/movies as a curator -> {$res['status']}");

    if (is_int($secId)) {
        try {
            $review = ['rating' => 6, 'body' => 'Security test review'];
            $item = ['movieId' => $secId, 'status' => 'planned'];

            // --- a guest (no Authorization header): every protected route says 401 ---
            echo "  -- guest --\n";
            $guestCalls = [
                ['POST',   '/v1/movies', $secMovie],
                ['PUT',    "/v1/movies/{$secId}", $secMovie],
                ['DELETE', "/v1/movies/{$secId}", null],
                ['POST',   "/v1/movies/{$secId}/reviews", $review],
                ['PUT',    '/v1/reviews/1', $review],
                ['DELETE', '/v1/reviews/1', null],
                ['GET',    '/v1/me/watchlist', null],
                ['GET',    "/v1/users/{$patId}/watchlist", null],
                ['POST',   "/v1/users/{$patId}/watchlist", $item],
                ['PUT',    "/v1/users/{$patId}/watchlist/{$secId}", ['status' => 'watched']],
                ['DELETE', "/v1/users/{$patId}/watchlist/{$secId}", null],
                ['GET',    '/v1/auth/me', null],
                ['POST',   '/v1/auth/logout', null],
            ];
            foreach ($guestCalls as [$method, $path, $body]) {
                expectDenied(api($method, $path, $body), 401, 'UNAUTHORIZED', "guest {$method} {$path}");
            }
            $res = api('GET', '/v1/auth/me');
            check(isset($res['headers']['www-authenticate']), 'a 401 carries a WWW-Authenticate header');

            // --- bad tokens ---
            echo "  -- bad token --\n";
            $bad = ['Authorization' => 'Bearer not-a-real-token'];
            expectDenied(api('GET', '/v1/auth/me', null, $bad), 401, 'UNAUTHORIZED', 'GET /v1/auth/me with an unknown token');
            expectDenied(api('POST', '/v1/movies', $secMovie, $bad), 401, 'UNAUTHORIZED', 'POST /v1/movies with an unknown token');
            expectDenied(api('GET', '/v1/auth/me', null, ['Authorization' => 'Basic cGF0OnBhdA==']), 401, 'UNAUTHORIZED', 'GET /v1/auth/me with a Basic header');
            $res = api('GET', "/v1/movies/{$secId}", null, $bad);
            check($res['status'] === 200, "a bad token on a PUBLIC route is just a guest -> {$res['status']}");

            // --- right account, wrong role: 403 ---
            echo "  -- wrong role --\n";
            expectDenied(api('POST', '/v1/movies', $secMovie, $pat), 403, 'FORBIDDEN', 'normal user (level 1) POST /v1/movies');
            expectDenied(api('POST', '/v1/movies', $secMovie, $sam), 403, 'FORBIDDEN', 'normal user (level 2) POST /v1/movies');
            expectDenied(api('PUT', "/v1/movies/{$secId}", $secMovie + ['genre' => 'Hacked'], $pat), 403, 'FORBIDDEN', "normal user PUT /v1/movies/{$secId}");
            expectDenied(api('DELETE', "/v1/movies/{$secId}", null, $pat), 403, 'FORBIDDEN', "normal user DELETE /v1/movies/{$secId}");
            expectDenied(api('DELETE', "/v1/movies/{$secId}", null, $curator), 403, 'FORBIDDEN', "curator DELETE /v1/movies/{$secId} (admins only)");
            $got = api('GET', "/v1/movies/{$secId}");
            check($got['status'] === 200 && ($got['json']['genre'] ?? null) === null && ($got['json']['title'] ?? '') === $secMovie['title'],
                'after the denied writes the movie still exists and is unchanged');

            // --- a review belongs to its author ---
            echo "  -- reviews: owner, other user, admin --\n";
            $res = api('POST', "/v1/movies/{$secId}/reviews", $review + ['userId' => $samId], $pat);   // userId in the body must be ignored
            $revId = $res['json']['id'] ?? null;
            check($res['status'] === 201 && is_int($revId), "pat POST review -> {$res['status']}");
            check(($res['json']['userId'] ?? null) === $patId, "the author comes from the token (user #{$patId}), not from the userId in the body (#{$samId})");

            if (is_int($revId)) {
                $edit = ['rating' => 3, 'body' => 'Hijacked'];
                expectDenied(api('PUT', "/v1/reviews/{$revId}", $edit, $sam), 403, 'FORBIDDEN', "other user PUT /v1/reviews/{$revId}");
                expectDenied(api('PUT', "/v1/reviews/{$revId}", $edit, $curator), 403, 'FORBIDDEN', "curator (not the author) PUT /v1/reviews/{$revId}");
                expectDenied(api('PUT', "/v1/reviews/{$revId}", $edit, $admin), 403, 'FORBIDDEN', "admin PUT /v1/reviews/{$revId} (admins moderate, they don't edit)");
                expectDenied(api('DELETE', "/v1/reviews/{$revId}", null, $sam), 403, 'FORBIDDEN', "other user DELETE /v1/reviews/{$revId}");
                expectDenied(api('PUT', "/v1/reviews/{$revId}", $edit), 401, 'UNAUTHORIZED', "guest PUT /v1/reviews/{$revId}");

                $got = api('GET', "/v1/reviews/{$revId}");
                check($got['status'] === 200 && ($got['json']['body'] ?? '') === $review['body'] && ($got['json']['rating'] ?? 0) === 6,
                    'after the denied PUT/DELETE the review is unchanged');
                $count = api('GET', "/v1/movies/{$secId}/reviews")['json']['metadata']['totalItems'] ?? null;
                check($count === 1, "the movie still has exactly 1 review ({$count})");

                $res = api('PUT', "/v1/reviews/{$revId}", ['rating' => 9, 'body' => 'Edited by the author'], $pat);
                check($res['status'] === 200 && ($res['json']['rating'] ?? null) === 9, "owner PUT /v1/reviews/{$revId} -> {$res['status']}");
            }

            // --- a watchlist is private ---
            echo "  -- watchlist: owner, other user, admin --\n";
            expectDenied(api('GET', "/v1/users/{$samId}/watchlist", null, $pat), 403, 'FORBIDDEN', "pat GET sam's watchlist");
            expectDenied(api('POST', "/v1/users/{$samId}/watchlist", $item, $pat), 403, 'FORBIDDEN', "pat POST to sam's watchlist");
            expectDenied(api('PUT', "/v1/users/{$samId}/watchlist/{$secId}", ['status' => 'watched'], $pat), 403, 'FORBIDDEN', "pat PUT in sam's watchlist");
            expectDenied(api('DELETE', "/v1/users/{$samId}/watchlist/{$secId}", null, $pat), 403, 'FORBIDDEN', "pat DELETE in sam's watchlist");
            $mine = api('GET', '/v1/me/watchlist?limit=50', null, $sam)['json']['data'] ?? [];
            check(!in_array($secId, array_column($mine, 'movieId'), true), "sam's watchlist has no new entry after pat's denied POST");

            $res = api('POST', '/v1/me/watchlist', $item, $pat);
            check($res['status'] === 201, "owner POST /v1/me/watchlist -> {$res['status']}");
            $res = api('PUT', "/v1/users/{$patId}/watchlist/{$secId}", ['status' => 'watching'], $pat);
            check($res['status'] === 200 && ($res['json']['status'] ?? '') === 'watching', "owner PUT /v1/users/{$patId}/watchlist/{$secId} -> {$res['status']}");
            $res = api('GET', "/v1/users/{$patId}/watchlist?limit=50", null, $admin);
            check($res['status'] === 200 && in_array($secId, array_column($res['json']['data'] ?? [], 'movieId'), true), "admin may READ pat's watchlist -> {$res['status']}");
            expectDenied(api('PUT', "/v1/users/{$patId}/watchlist/{$secId}", ['status' => 'watched'], $admin), 403, 'FORBIDDEN', "admin may not PUT in pat's watchlist");
            expectDenied(api('DELETE', "/v1/users/{$patId}/watchlist/{$secId}", null, $admin), 403, 'FORBIDDEN', "admin may not DELETE in pat's watchlist");
            $res = api('GET', "/v1/users/{$patId}/watchlist/{$secId}", null, $pat);
            check($res['status'] === 200 && ($res['json']['status'] ?? '') === 'watching', 'after the denied admin writes the entry is still "watching"');
            $res = api('DELETE', "/v1/me/watchlist/{$secId}", null, $pat);
            check($res['status'] === 204, "owner DELETE /v1/me/watchlist/{$secId} -> {$res['status']}");

            // --- admin moderation: an admin may delete anyone's review ---
            if (is_int($revId)) {
                $res = api('DELETE', "/v1/reviews/{$revId}", null, $admin);
                check($res['status'] === 204, "admin DELETE pat's review -> {$res['status']}");
                $res = api('GET', "/v1/reviews/{$revId}");
                check($res['status'] === 404, "the deleted review is gone -> {$res['status']}");
            }

            // --- accounts ---
            echo "  -- register, logout, rate limit --\n";
            $res = api('POST', '/v1/auth/register', ['username' => 'new_secure_user', 'email' => 'rita@example.com', 'password' => 'long-enough-1']);
            expectDenied($res, 409, 'CONFLICT', 'register with an email that exists');
            $res = api('POST', '/v1/auth/register', ['username' => 'reelrita', 'email' => 'brand-new@example.com', 'password' => 'long-enough-1']);
            expectDenied($res, 409, 'CONFLICT', 'register with a username that exists');
            $res = api('POST', '/v1/auth/register', ['username' => 'x', 'email' => 'nope', 'password' => 'short']);
            check($res['status'] === 422 && errorCode($res) === 'VALIDATION_FAILED', "register with invalid fields -> {$res['status']} " . errorCode($res));

            $old = login('sam@example.com', 'sam-demo-2026');
            check(api('GET', '/v1/auth/me', null, $old)['status'] === 200, 'a fresh token works on /v1/auth/me');
            $res = api('POST', '/v1/auth/logout', null, $old);
            check($res['status'] === 204, "POST /v1/auth/logout -> {$res['status']}");
            expectDenied(api('GET', '/v1/auth/me', null, $old), 401, 'UNAUTHORIZED', 'the same token after logout');
            expectDenied(api('POST', '/v1/auth/logout', null, $old), 401, 'UNAUTHORIZED', 'logout again with the dead token');
            check(api('GET', '/v1/auth/me', null, $sam)['status'] === 200, "sam's other token is not affected by that logout");

            // an address nobody owns: the limit is counted per email, so no demo account gets locked
            $ghost = 'ghost-' . bin2hex(random_bytes(4)) . '@example.com';
            $codes = [];
            for ($i = 0; $i < 5; $i++) {
                $codes[] = api('POST', '/v1/auth/login', ['email' => $ghost, 'password' => 'wrong-password'])['status'];
            }
            check($codes === [401, 401, 401, 401, 401], 'five wrong logins -> ' . implode(' ', $codes));
            $res = api('POST', '/v1/auth/login', ['email' => $ghost, 'password' => 'wrong-password']);
            expectDenied($res, 429, 'RATE_LIMITED', 'the sixth login attempt');
            check(ctype_digit($res['headers']['retry-after'] ?? '') && (int) $res['headers']['retry-after'] > 0,
                'the 429 has a Retry-After header: ' . ($res['headers']['retry-after'] ?? 'missing') . ' seconds');
        } finally {
            // always remove the test movie (its reviews and watchlist entries go with it)
            $res = api('DELETE', "/v1/movies/{$secId}", null, $admin);
            check($res['status'] === 204, "cleanup: admin DELETE /v1/movies/{$secId} -> {$res['status']}");
        }
        $moviesAfter = api('GET', '/v1/movies?limit=1')['json']['metadata']['totalItems'] ?? null;
        check($moviesBefore !== null && $moviesAfter === $moviesBefore, "the movie count is back to {$moviesBefore} ({$moviesAfter})");
    }

    // -----------------------------------------------------------------------------------
    // 8. workflow (issue #83): the allowed path, then the denied one. Written as a story a
    //    client would tell: pat logs in, reviews, adds to the watchlist, reads the details,
    //    logs out. Then sam tries pat's review and is refused.
    // -----------------------------------------------------------------------------------
    section('8. Workflow: an allowed path, then a denied one');

    $wf = api('POST', '/v1/movies', ['title' => 'Workflow Test Movie', 'type' => 'movie', 'releaseYear' => 2024], $curator);
    $wfId = $wf['json']['id'] ?? null;
    check($wf['status'] === 201 && is_int($wfId), "a movie to work on: POST /v1/movies as a curator -> {$wf['status']}");

    if (is_int($wfId)) {
        $tmdbSeen = null;
        try {
            echo "  -- allowed: pat logs in, reviews, adds to the watchlist, reads the details, logs out --\n";
            $tok = login('pat@example.com', 'pat-demo-2026');
            $me = api('GET', '/v1/auth/me', null, $tok);
            $wfPat = (int) ($me['json']['id'] ?? 0);
            check($me['status'] === 200 && $wfPat > 0, "who am I: GET /v1/auth/me -> {$me['status']} ({$me['json']['username']})" );

            $res = api('POST', "/v1/movies/{$wfId}/reviews", ['rating' => 8, 'body' => 'Workflow review'], $tok);
            $wfReview = $res['json']['id'] ?? null;
            check($res['status'] === 201 && is_int($wfReview) && ($res['json']['userId'] ?? null) === $wfPat, "write a review -> {$res['status']} (author #{$wfPat} from the token)");

            $res = api('POST', '/v1/me/watchlist', ['movieId' => $wfId, 'status' => 'planned'], $tok);
            check($res['status'] === 201, "add the movie to my watchlist -> {$res['status']}");

            $res = api('GET', "/v1/movies/{$wfId}/details", null, $tok);
            $d = $res['json'] ?? [];
            check($res['status'] === 200 && ($d['movie']['id'] ?? null) === $wfId, "read the composite details -> {$res['status']}");
            check(($d['reviews']['totalItems'] ?? 0) === 1 && ($d['reviews']['latest'][0]['id'] ?? null) === $wfReview, 'the details already show my review');
            $tmdbSeen = $d['tmdb']['status'] ?? null;
            if ($tmdbSeen === 'ok') {
                check(isset($d['tmdb']['data']), 'TMDB answered: its data is in the response');
            } else {
                $why = $d['tmdb']['reason'] ?? null;
                check($tmdbSeen === 'unavailable' && is_string($why) && isset($d['movie'], $d['reviews']), "TMDB unavailable ({$why}) is handled: our movie and reviews still came back");
            }

            // the same actions again: the API must answer 409, not 500, and keep one row
            $res = api('POST', "/v1/movies/{$wfId}/reviews", ['rating' => 9, 'body' => 'Again'], $tok);
            expectDenied($res, 409, 'CONFLICT', 'a second review of the same movie');
            $res = api('POST', '/v1/me/watchlist', ['movieId' => $wfId, 'status' => 'watched'], $tok);
            expectDenied($res, 409, 'CONFLICT', 'the same movie on the watchlist again');
            $count = api('GET', "/v1/movies/{$wfId}/reviews")['json']['metadata']['totalItems'] ?? null;
            check($count === 1, "still exactly 1 review ({$count})");

            $res = api('POST', '/v1/auth/logout', null, $tok);
            check($res['status'] === 204, "log out -> {$res['status']}");
            expectDenied(api('GET', '/v1/auth/me', null, $tok), 401, 'UNAUTHORIZED', 'the same token after logout');

            echo "  -- denied: sam tries pat's review --\n";
            $samTok = login('sam@example.com', 'sam-demo-2026');
            if (is_int($wfReview)) {
                expectDenied(api('PUT', "/v1/reviews/{$wfReview}", ['rating' => 1, 'body' => 'Hijacked'], $samTok), 403, 'FORBIDDEN', "sam PUT pat's review #{$wfReview}");
                expectDenied(api('DELETE', "/v1/reviews/{$wfReview}", null, $samTok), 403, 'FORBIDDEN', "sam DELETE pat's review #{$wfReview}");
                expectDenied(api('PUT', "/v1/reviews/{$wfReview}", ['rating' => 1, 'body' => 'Hijacked']), 401, 'UNAUTHORIZED', 'a guest PUT pat\'s review');
                $got = api('GET', "/v1/reviews/{$wfReview}");
                check($got['status'] === 200 && ($got['json']['body'] ?? '') === 'Workflow review' && ($got['json']['rating'] ?? 0) === 8, "pat's review is unchanged after the denials");
            }
            api('POST', '/v1/auth/logout', null, $samTok);
        } finally {
            $res = api('DELETE', "/v1/movies/{$wfId}", null, $admin);
            check($res['status'] === 204, "cleanup: admin DELETE /v1/movies/{$wfId} -> {$res['status']}");
        }
    }

    // by now the sections above have also met 401 and 429. One line says what this client handled.
    ksort($observed);
    info('statuses this client received: ' . implode(' ', array_map(fn ($s, $n) => "{$s}x{$n}", array_keys($observed), $observed)));
    $needed = [401 => 'UNAUTHORIZED (not logged in)', 403 => 'FORBIDDEN (not yours)', 409 => 'CONFLICT (already exists)', 429 => 'RATE_LIMITED (Retry-After)'];
    foreach ($needed as $status => $meaning) {
        check(isset($observed[$status]), "the client met {$status} {$meaning} and checked the answer");
    }
} catch (Throwable $e) {
    $failed++;
    echo "\n  [FAIL] stopped early: {$e->getMessage()}\n";
}

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
