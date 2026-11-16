<?php
declare(strict_types=1);

// ============================================================================================
//  TEST DOUBLE - this is NOT TMDB.
//  A fake TMDB server used only by tests/composite_check.php to show how the composite
//  endpoint GET /v1/movies/{id}/details behaves when TMDB succeeds, is slow, breaks or refuses.
//
//  Run:   php -S 127.0.0.1:8765 tests/fake-tmdb/router.php
//  Use:   TMDB_BASE_URL=http://127.0.0.1:8765/<mode>   (set for the API process)
//
//  The first part of the path picks the behaviour, e.g. /slow/movie/11 waits 6 seconds.
//  Modes: ok, slow, malformed, wrongshape, oversized, quota, unauthorized, notfound, servererror, redirect
//  Every answer is labelled with the header "X-Test-Double: fake-tmdb".
// ============================================================================================

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/';
$parts = explode('/', trim($path, '/'));
$mode = array_shift($parts) ?: 'ok';
$tmdbPath = implode('/', $parts);                   // e.g. "movie/11"

header('X-Test-Double: fake-tmdb');
header('X-Fake-Mode: ' . preg_replace('/[^a-z]/', '', $mode));

// a believable TMDB answer for GET /movie/{id}?append_to_response=credits (fixture data, not real)
function fixture(string $tmdbPath): array
{
    $id = (int) (explode('/', $tmdbPath)[1] ?? 0);
    return [
        'id'           => $id,
        'title'        => 'Fixture Movie ' . $id,
        'overview'     => 'Fixture data served by the fake TMDB test double.',
        'release_date' => '1977-05-25',
        'runtime'      => 121,
        'poster_path'  => '/fixture-poster.jpg',
        'vote_average' => 8.2,
        'vote_count'   => 21000,
        'genres'       => [['id' => 12, 'name' => 'Adventure'], ['id' => 878, 'name' => 'Science Fiction']],
        'credits'      => ['cast' => [
            ['name' => 'Fixture Actor One', 'character' => 'Hero'],
            ['name' => 'Fixture Actor Two', 'character' => 'Sidekick'],
        ]],
    ];
}

function send(int $status, string $body, string $type = 'application/json'): void
{
    http_response_code($status);
    header('Content-Type: ' . $type);
    echo $body;
}

switch ($mode) {
    case 'ok':                       // normal success
        send(200, json_encode(fixture($tmdbPath)));
        break;

    case 'slow':                     // slower than the API's 3-second timeout
        sleep(6);
        send(200, json_encode(fixture($tmdbPath)));
        break;

    case 'malformed':                // not valid JSON at all
        send(200, '{"id": 11, "title": "Broken', 'application/json');
        break;

    case 'wrongshape':               // valid JSON, but not a movie (no title)
        send(200, json_encode(['id' => 'eleven', 'unexpected' => true]));
        break;

    case 'oversized':                // over the API's 1 MB limit
        $big = fixture($tmdbPath);
        $big['overview'] = str_repeat('x', 1_200_000);
        send(200, json_encode($big));
        break;

    case 'quota':                    // TMDB rate limit
        header('Retry-After: 10');
        send(429, json_encode(['status_code' => 25, 'status_message' => 'Your request count is over the allowed limit.']));
        break;

    case 'unauthorized':             // bad or revoked API key
        send(401, json_encode(['status_code' => 7, 'status_message' => 'Invalid API key.']));
        break;

    case 'notfound':                 // TMDB doesn't know this id
        send(404, json_encode(['status_code' => 34, 'status_message' => 'The resource could not be found.']));
        break;

    case 'servererror':              // TMDB itself is broken
        send(500, json_encode(['status_code' => 11, 'status_message' => 'Internal error.']));
        break;

    case 'redirect':                 // a redirect elsewhere: the client must NOT follow it
        header('Location: http://169.254.169.254/latest/meta-data/');
        send(302, '');
        break;

    default:
        send(400, json_encode(['error' => "unknown fake-tmdb mode: $mode"]));
}
