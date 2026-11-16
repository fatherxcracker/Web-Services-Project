<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Auth\Auth;
use App\Errors\ApiException;
use App\Repositories\ReviewRepository;
use PDOException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

class ReviewController
{
    private const DEFAULT_LIMIT = 5;
    private const MAX_LIMIT = 50;
    // highest page number accepted; bigger values are clamped so the OFFSET can't overflow (500)
    private const MAX_PAGE = 10000;
    private const MAX_BODY_LENGTH = 500; // matches reviews.body VARCHAR(500)

    public function __construct(private ReviewRepository $reviews)
    {
    }

    // GET /v1/movies/{id}/reviews?page=&limit=&minRating=&userId=
    public function list(Request $request, Response $response, array $args): Response
    {
        $movieId = (int) $args['id'];

        if (!$this->reviews->movieExists($movieId)) {
            throw ApiException::notFound("Movie with id $movieId not found");
        }

        $query = $request->getQueryParams();

        // 1. Pagination: clamp to safe values (same rules as Lab 6)
        $page = min(max(1, (int) ($query['page'] ?? 1)), self::MAX_PAGE);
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
                $errors[] = ['field' => 'minRating', 'message' => 'must be a whole number from 1 to 10'];
            } else {
                $filters['minRating'] = $min;
            }
        }

        if (isset($query['userId'])) {
            $uid = filter_var($query['userId'], FILTER_VALIDATE_INT);
            if ($uid === false || $uid < 1) {
                $errors[] = ['field' => 'userId', 'message' => 'must be a positive whole number'];
            } else {
                $filters['userId'] = $uid;
            }
        }

        if ($errors) {
            throw ApiException::validation($errors);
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

    // POST /v1/movies/{id}/reviews   body: {"rating":8,"body":"..."}
    // Logged-in users only (401). The author is ALWAYS the logged-in user:
    // a "userId" in the body is ignored, so nobody can post a review as someone else.
    public function create(Request $request, Response $response, array $args): Response
    {
        $userId = Auth::requireUser($request)['id'];
        $movieId = (int) $args['id'];

        if (!$this->reviews->movieExists($movieId)) {
            throw ApiException::notFound("Movie with id $movieId not found");
        }

        // 1. Broken JSON -> 400 (JsonException is turned into a 400 by the ErrorHandler)
        $input = $this->readJsonObject($request);

        // 2. Validate every field and collect ALL errors -> 422
        $errors = [];

        $rating = $input['rating'] ?? null;
        if (!is_int($rating) || $rating < 1 || $rating > 10) {
            $errors[] = ['field' => 'rating', 'message' => 'is required and must be a whole number from 1 to 10'];
        }

        $body = $input['body'] ?? null;
        if (!is_string($body) || trim($body) === '') {
            $errors[] = ['field' => 'body', 'message' => 'is required and must be a non-empty string'];
        } elseif (mb_strlen($body) > self::MAX_BODY_LENGTH) {
            $errors[] = ['field' => 'body', 'message' => 'must be at most ' . self::MAX_BODY_LENGTH . ' characters'];
        }

        if ($errors) {
            throw ApiException::validation($errors);
        }

        // 3. One review per user per movie -> 409 Conflict
        $alreadyReviewed = "User $userId has already reviewed movie $movieId";
        if ($this->reviews->userHasReviewed($userId, $movieId)) {
            throw new ApiException(409, $alreadyReviewed);
        }

        // 4. Insert, then return the created review with 201 + Location
        try {
            $id = $this->reviews->create($movieId, $userId, $rating, trim($body));
        } catch (PDOException $e) {
            // Two identical requests at the same moment can both pass the check above.
            // The UNIQUE key in the database stops the second one (MySQL/MariaDB error 1062): also a 409.
            if ((int) ($e->errorInfo[1] ?? 0) === 1062) {
                throw new ApiException(409, $alreadyReviewed);
            }
            throw $e;
        }
        $review = $this->reviews->findById($id);

        return $this->json($response, $review, 201)
            ->withHeader('Location', "/v1/reviews/$id");
    }

    // PUT /v1/reviews/{id}   body: {"rating":9,"body":"..."}
    // Replaces the rating and body. The movie and the author cannot be changed.
    // Only the author can edit it: 401 not logged in, 403 someone else's review.
    public function update(Request $request, Response $response, array $args): Response
    {
        Auth::requireUser($request);
        $id = (int) $args['id'];

        // 1. 404 if the review does not exist
        $review = $this->reviews->findById($id);
        if ($review === null) {
            throw ApiException::notFound("Review with id $id not found");
        }
        Auth::requireOwner($request, $review['userId'], false, 'reviews');

        // 2. Broken JSON -> 400
        $input = $this->readJsonObject($request);

        // 3. Validate every field and collect ALL errors -> 422
        $errors = [];

        $rating = $input['rating'] ?? null;
        if (!is_int($rating) || $rating < 1 || $rating > 10) {
            $errors[] = ['field' => 'rating', 'message' => 'is required and must be a whole number from 1 to 10'];
        }

        $body = $input['body'] ?? null;
        if (!is_string($body) || trim($body) === '') {
            $errors[] = ['field' => 'body', 'message' => 'is required and must be a non-empty string'];
        } elseif (mb_strlen($body) > self::MAX_BODY_LENGTH) {
            $errors[] = ['field' => 'body', 'message' => 'must be at most ' . self::MAX_BODY_LENGTH . ' characters'];
        }

        if ($errors) {
            throw ApiException::validation($errors);
        }

        // 4. Update, then return the updated review
        $this->reviews->update($id, $rating, trim($body));

        return $this->json($response, $this->reviews->findById($id));
    }

    // DELETE /v1/reviews/{id}  -> 204 No Content (404 if it does not exist)
    // The author or an admin (moderation): 401 not logged in, 403 someone else's review.
    public function delete(Request $request, Response $response, array $args): Response
    {
        Auth::requireUser($request);
        $id = (int) $args['id'];

        $review = $this->reviews->findById($id);
        if ($review === null) {
            throw ApiException::notFound("Review with id $id not found");
        }
        Auth::requireOwner($request, $review['userId'], true, 'reviews');

        $this->reviews->delete($id);

        return $response->withStatus(204);
    }

    // GET /v1/reviews/{id}  (target of the Location header)
    public function show(Request $request, Response $response, array $args): Response
    {
        $id = (int) $args['id'];
        $review = $this->reviews->findById($id);

        if ($review === null) {
            throw ApiException::notFound("Review with id $id not found");
        }

        return $this->json($response, $review);
    }

    // Decode the request body. Broken JSON throws JsonException (-> 400 in the ErrorHandler).
    // Valid JSON that is not an object (e.g. 5 or "text") is rejected here with a 400.
    private function readJsonObject(Request $request): array
    {
        $input = json_decode((string) $request->getBody(), true, 512, JSON_THROW_ON_ERROR);

        if (!is_array($input) || array_is_list($input) && $input !== []) {
            throw ApiException::badRequest('Request body must be a JSON object');
        }

        return $input;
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
}