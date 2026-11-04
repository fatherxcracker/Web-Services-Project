<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Errors\ApiException;
use App\External\TmdbClient;
use App\Repositories\MovieRepository;
use App\Repositories\ReviewRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

// GET /v1/movies/{id}/details  (composite endpoint)
//
// One response with everything the movie page needs:
//   movie   - our own movie row (same shape as GET /v1/movies/{id})
//   reviews - how many reviews it has + the latest few
//   tmdb    - live data from TMDB (cast, TMDB rating, poster...) or why it's unavailable
//   links   - where to get each part on its own
//
// Our own data always comes back: if TMDB is slow, down, not configured or doesn't know the
// title, the response is still 200 and only the tmdb part says
// {"status":"unavailable","reason":"timeout"}. An unknown movie id is a 404, and TMDB is
// not called at all in that case.
class MovieDetailsController
{
    private const LATEST_REVIEWS = 3;

    public function __construct(
        private MovieRepository $movies,
        private ReviewRepository $reviews,
        private TmdbClient $tmdb
    ) {
    }

    public function show(Request $request, Response $response, array $args): Response
    {
        $id = (int) $args['id'];

        // 1. our own data first: no movie, no TMDB call
        $movie = $this->movies->findById($id);
        if ($movie === null) {
            throw ApiException::notFound("Movie with id {$id} not found");
        }

        // 2. reviews: total + the most recent ones (the full list is paginated at /reviews)
        $reviews = [
            'totalItems' => $this->reviews->countByMovieId($id, []),
            'latest'     => $this->reviews->findLatestByMovieId($id, self::LATEST_REVIEWS),
        ];

        // 3. TMDB: never throws. Only the validated numeric tmdb_id from our database is sent
        $requestId = (string) ($request->getAttribute('requestId') ?? '-');
        $tmdb = $this->tmdb->fetchDetails($this->movies->findTmdbId($id), $movie['type'], $requestId);

        return $this->json($response, [
            'movie'   => $movie,
            'reviews' => $reviews,
            'tmdb'    => $tmdb,
            'links'   => [
                'self'    => "/v1/movies/{$id}/details",
                'movie'   => "/v1/movies/{$id}",
                'reviews' => "/v1/movies/{$id}/reviews",
            ],
        ]);
    }

    private function json(Response $response, array $payload): Response
    {
        $response->getBody()->write(json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        return $response->withHeader('Content-Type', 'application/json');
    }
}
