<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Repositories\WatchlistRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

class WatchlistController
{
    private const DEFAULT_LIMIT = 5;
    private const MAX_LIMIT = 50;
    private const STATUSES = ['planned', 'watching', 'watched'];
    private const TYPES = ['movie', 'series'];

    public function __construct(private WatchlistRepository $watchlist)
    {
    }

    // GET /v1/users/{userId}/watchlist?page=&limit=&status=&genre=&type=
    public function list(Request $request, Response $response, array $args): Response
    {
        $userId = (int) $args['userId'];

        if (!$this->watchlist->userExists($userId)) {
            return $this->error($response, 404, "User with id $userId not found");
        }

        $query = $request->getQueryParams();

        // 1. Pagination: clamp to safe values (same rules as reviews)
        $page = max(1, (int) ($query['page'] ?? 1));
        $limit = (int) ($query['limit'] ?? self::DEFAULT_LIMIT);
        if ($limit < 1) {
            $limit = self::DEFAULT_LIMIT;
        }
        $limit = min($limit, self::MAX_LIMIT);
        $offset = ($page - 1) * $limit;

        // 2. Filters: validate before they reach the repository
        $filters = [];
        $errors = [];

        if (isset($query['status'])) {
            if (!is_string($query['status']) || !in_array($query['status'], self::STATUSES, true)) {
                $errors['status'] = 'must be one of: ' . implode(', ', self::STATUSES);
            } else {
                $filters['status'] = $query['status'];
            }
        }

        if (isset($query['type'])) {
            if (!is_string($query['type']) || !in_array($query['type'], self::TYPES, true)) {
                $errors['type'] = 'must be one of: ' . implode(', ', self::TYPES);
            } else {
                $filters['type'] = $query['type'];
            }
        }

        if (isset($query['genre'])) {
            if (!is_string($query['genre']) || trim($query['genre']) === '' || mb_strlen($query['genre']) > 100) {
                $errors['genre'] = 'must be a non-empty text of at most 100 characters';
            } else {
                $filters['genre'] = trim($query['genre']);
            }
        }

        if ($errors) {
            return $this->error($response, 422, 'Validation failed', $errors);
        }

        // 3. Query: total first (for metadata), then the page itself
        $total = $this->watchlist->countByUserId($userId, $filters);
        $data = $this->watchlist->findByUserId($userId, $filters, $limit, $offset);

        return $this->json($response, [
            'metadata' => [
                'page'       => $page,
                'limit'      => $limit,
                'totalItems' => $total,
                'totalPages' => (int) ceil($total / $limit),
            ],
            'data' => $data,
        ]);
    }

    // POST /v1/users/{userId}/watchlist   body: {"movieId":3,"status":"planned"}
    public function add(Request $request, Response $response, array $args): Response
    {
        $userId = (int) $args['userId'];

        if (!$this->watchlist->userExists($userId)) {
            return $this->error($response, 404, "User with id $userId not found");
        }

        // 1. Malformed or non-object JSON -> 400
        $input = json_decode((string) $request->getBody(), true);
        if (!is_array($input)) {
            return $this->error($response, 400, 'Request body must be a valid JSON object');
        }

        // 2. Validate every field and collect ALL errors -> 422
        $errors = [];

        $movieId = $input['movieId'] ?? null;
        if (!is_int($movieId) || $movieId < 1) {
            $errors['movieId'] = 'is required and must be a positive whole number';
        } elseif (!$this->watchlist->movieExists($movieId)) {
            $errors['movieId'] = "movie $movieId does not exist";
        }

        // status is optional on POST and defaults to "planned"
        $status = $input['status'] ?? 'planned';
        if (!is_string($status) || !in_array($status, self::STATUSES, true)) {
            $errors['status'] = 'must be one of: ' . implode(', ', self::STATUSES);
        }

        if ($errors) {
            return $this->error($response, 422, 'Validation failed', $errors);
        }

        // 3. Already on the list -> 409 Conflict
        if ($this->watchlist->findItem($userId, $movieId) !== null) {
            return $this->error($response, 409, "Movie $movieId is already on the watchlist of user $userId");
        }

        // 4. Insert, then return the new item with 201 + Location
        $this->watchlist->add($userId, $movieId, $status);

        return $this->json($response, $this->watchlist->findItem($userId, $movieId), 201)
            ->withHeader('Location', "/v1/users/$userId/watchlist/$movieId");
    }

    // GET /v1/users/{userId}/watchlist/{movieId}  (target of the Location header)
    public function show(Request $request, Response $response, array $args): Response
    {
        $userId = (int) $args['userId'];
        $movieId = (int) $args['movieId'];

        $item = $this->watchlist->findItem($userId, $movieId);
        if ($item === null) {
            return $this->error($response, 404, "Movie $movieId is not on the watchlist of user $userId");
        }

        return $this->json($response, $item);
    }

    // PUT /v1/users/{userId}/watchlist/{movieId}   body: {"status":"watched"}
    public function update(Request $request, Response $response, array $args): Response
    {
        $userId = (int) $args['userId'];
        $movieId = (int) $args['movieId'];

        // 1. 404 if the item does not exist
        if ($this->watchlist->findItem($userId, $movieId) === null) {
            return $this->error($response, 404, "Movie $movieId is not on the watchlist of user $userId");
        }

        // 2. Malformed or non-object JSON -> 400
        $input = json_decode((string) $request->getBody(), true);
        if (!is_array($input)) {
            return $this->error($response, 400, 'Request body must be a valid JSON object');
        }

        // 3. status is required on PUT -> 422 if missing or invalid
        $status = $input['status'] ?? null;
        if (!is_string($status) || !in_array($status, self::STATUSES, true)) {
            return $this->error($response, 422, 'Validation failed', [
                'status' => 'is required and must be one of: ' . implode(', ', self::STATUSES),
            ]);
        }

        // 4. Update, then return the updated item
        $this->watchlist->updateStatus($userId, $movieId, $status);

        return $this->json($response, $this->watchlist->findItem($userId, $movieId));
    }

    private function json(Response $response, array $payload, int $status = 200): Response
    {
        $response->getBody()->write(
            json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
        );
        return $response
            ->withHeader('Content-Type', 'application/json')
            ->withStatus($status);
    }

    // Same shape as the rest of the API: {"error":{"status","message"[,"details"]}}
    private function error(Response $response, int $status, string $message, array $details = []): Response
    {
        $error = ['status' => $status, 'message' => $message];
        if ($details) {
            $error['details'] = $details;
        }
        return $this->json($response, ['error' => $error], $status);
    }
}