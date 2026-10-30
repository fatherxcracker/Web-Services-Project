<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Repositories\ReviewRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

class ReviewController
{
    private const DEFAULT_LIMIT = 5;
    private const MAX_LIMIT = 50;
    private const MAX_BODY_LENGTH = 500; // matches reviews.body VARCHAR(500)

    public function __construct(private ReviewRepository $reviews)
    {
    }

    // GET /v1/movies/{id}/reviews?page=&limit=&minRating=&userId=
    public function list(Request $request, Response $response, array $args): Response
    {
        $movieId = (int) $args['id'];

        if (!$this->reviews->movieExists($movieId)) {
            return $this->error($response, 404, "Movie with id $movieId not found");
        }

        $query = $request->getQueryParams();

        // 1. Pagination: clamp to safe values (same rules as Lab 6)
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

        if (isset($query['minRating'])) {
            $min = filter_var($query['minRating'], FILTER_VALIDATE_INT);
            if ($min === false || $min < 1 || $min > 10) {
                $errors['minRating'] = 'must be a whole number from 1 to 10';
            } else {
                $filters['minRating'] = $min;
            }
        }

        if (isset($query['userId'])) {
            $uid = filter_var($query['userId'], FILTER_VALIDATE_INT);
            if ($uid === false || $uid < 1) {
                $errors['userId'] = 'must be a positive whole number';
            } else {
                $filters['userId'] = $uid;
            }
        }

        if ($errors) {
            return $this->error($response, 422, 'Validation failed', $errors);
        }

        // 3. Query: total first (for metadata), then the page itself
        $total = $this->reviews->countByMovieId($movieId, $filters);
        $data = $this->reviews->findByMovieId($movieId, $filters, $limit, $offset);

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

    // POST /v1/movies/{id}/reviews   body: {"userId":1,"rating":8,"body":"..."}
    public function create(Request $request, Response $response, array $args): Response
    {
        $movieId = (int) $args['id'];

        if (!$this->reviews->movieExists($movieId)) {
            return $this->error($response, 404, "Movie with id $movieId not found");
        }

        // 1. Malformed or non-object JSON -> 400
        $input = json_decode((string) $request->getBody(), true);
        if (!is_array($input)) {
            return $this->error($response, 400, 'Request body must be a valid JSON object');
        }

        // 2. Validate every field and collect ALL errors -> 422
        $errors = [];

        $userId = $input['userId'] ?? null;
        if (!is_int($userId) || $userId < 1) {
            $errors['userId'] = 'is required and must be a positive whole number';
        } elseif (!$this->reviews->userExists($userId)) {
            $errors['userId'] = "user $userId does not exist";
        }

        $rating = $input['rating'] ?? null;
        if (!is_int($rating) || $rating < 1 || $rating > 10) {
            $errors['rating'] = 'is required and must be a whole number from 1 to 10';
        }

        $body = $input['body'] ?? null;
        if (!is_string($body) || trim($body) === '') {
            $errors['body'] = 'is required and must be a non-empty string';
        } elseif (mb_strlen($body) > self::MAX_BODY_LENGTH) {
            $errors['body'] = 'must be at most ' . self::MAX_BODY_LENGTH . ' characters';
        }

        if ($errors) {
            return $this->error($response, 422, 'Validation failed', $errors);
        }

        // 3. Insert, then return the created review with 201 + Location
        $id = $this->reviews->create($movieId, $userId, $rating, trim($body));
        $review = $this->reviews->findById($id);

        return $this->json($response, $review, 201)
            ->withHeader('Location', "/v1/reviews/$id");
    }

    // PUT /v1/reviews/{id}   body: {"rating":9,"body":"..."}
    // Replaces the rating and body. The movie and the author cannot be changed.
    public function update(Request $request, Response $response, array $args): Response
    {
        $id = (int) $args['id'];

        // 1. 404 if the review does not exist
        if ($this->reviews->findById($id) === null) {
            return $this->error($response, 404, "Review with id $id not found");
        }

        // 2. Malformed or non-object JSON -> 400
        $input = json_decode((string) $request->getBody(), true);
        if (!is_array($input)) {
            return $this->error($response, 400, 'Request body must be a valid JSON object');
        }

        // 3. Validate every field and collect ALL errors -> 422
        $errors = [];

        $rating = $input['rating'] ?? null;
        if (!is_int($rating) || $rating < 1 || $rating > 10) {
            $errors['rating'] = 'is required and must be a whole number from 1 to 10';
        }

        $body = $input['body'] ?? null;
        if (!is_string($body) || trim($body) === '') {
            $errors['body'] = 'is required and must be a non-empty string';
        } elseif (mb_strlen($body) > self::MAX_BODY_LENGTH) {
            $errors['body'] = 'must be at most ' . self::MAX_BODY_LENGTH . ' characters';
        }

        if ($errors) {
            return $this->error($response, 422, 'Validation failed', $errors);
        }

        // 4. Update, then return the updated review
        $this->reviews->update($id, $rating, trim($body));

        return $this->json($response, $this->reviews->findById($id));
    }

    // GET /v1/reviews/{id}  (target of the Location header)
    public function show(Request $request, Response $response, array $args): Response
    {
        $id = (int) $args['id'];
        $review = $this->reviews->findById($id);

        if ($review === null) {
            return $this->error($response, 404, "Review with id $id not found");
        }

        return $this->json($response, $review);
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

    // Same shape as the existing error handler: {"error":{"status","message"[,"details"]}}
    private function error(Response $response, int $status, string $message, array $details = []): Response
    {
        $error = ['status' => $status, 'message' => $message];
        if ($details) {
            $error['details'] = $details;
        }
        return $this->json($response, ['error' => $error], $status);
    }
}