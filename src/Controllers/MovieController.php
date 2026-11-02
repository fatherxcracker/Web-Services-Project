<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Errors\ApiException;
use App\Repositories\MovieRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

class MovieController
{
    // same paging rules as reviews and watchlist
    private const DEFAULT_LIMIT = 5;
    private const MAX_LIMIT = 50;
    private const TYPES = ['movie', 'series'];
    private const MIN_YEAR = 1870;
    private const MAX_YEAR = 2100;
    private const ORDERS = ['asc', 'desc'];

    // constructor property promotion (passed through index.php)
    public function __construct(private MovieRepository $movies)
    {
    }

    // GET /v1/movies?page=&limit=&type=&genre=&q=&yearFrom=&yearTo=&sort=&order=
    // 200 even when nothing matches (empty data), 422 when a filter value is invalid
    public function list(Request $request, Response $response): Response
    {
        $query = $request->getQueryParams();

        // 1. Pagination: clamp to safe values (same rules as reviews)
        $page = max(1, (int) ($query['page'] ?? 1));
        $limit = (int) ($query['limit'] ?? self::DEFAULT_LIMIT);
        if ($limit < 1) {
            $limit = self::DEFAULT_LIMIT;
        }
        $limit = min($limit, self::MAX_LIMIT);
        $offset = ($page - 1) * $limit;

        // 2. Filters: validate everything and report ALL problems at once (422, together with sort errors)
        [$filters, $errors] = $this->readFilters($query);

        // 3. Sorting: only values from the allowlist are accepted
        [$sort, $order, $sortErrors] = $this->readSort($query);
        $errors = array_merge($errors, $sortErrors);

        if ($errors) {
            throw ApiException::validation($errors);
        }

        // 4. Query: total first (for metadata), then the page itself
        $total = $this->movies->count($filters);
        $data = $this->movies->findPage($filters, $sort, $order, $limit, $offset);
        $totalPages = (int) ceil($total / $limit);

        return $this->json($response, [
            'metadata' => [
                'page'       => $page,
                'limit'      => $limit,
                'totalItems' => $total,
                'totalPages' => $totalPages,
            ],
            'data'  => $data,
            'links' => $this->links($request, $page, $limit, $totalPages),
        ]);
    }

    // returns [validFilters, errors]
    private function readFilters(array $query): array
    {
        $filters = [];
        $errors = [];

        if (isset($query['type'])) {
            if (!is_string($query['type']) || !in_array($query['type'], self::TYPES, true)) {
                $errors[] = ['field' => 'type', 'message' => 'must be one of: ' . implode(', ', self::TYPES)];
            } else {
                $filters['type'] = $query['type'];
            }
        }

        if (isset($query['genre'])) {
            if (!is_string($query['genre']) || trim($query['genre']) === '' || mb_strlen($query['genre']) > 100) {
                $errors[] = ['field' => 'genre', 'message' => 'must be a non-empty text of at most 100 characters'];
            } else {
                $filters['genre'] = trim($query['genre']);
            }
        }

        if (isset($query['q'])) {
            if (!is_string($query['q']) || trim($query['q']) === '' || mb_strlen($query['q']) > 100) {
                $errors[] = ['field' => 'q', 'message' => 'must be a non-empty text of at most 100 characters'];
            } else {
                $filters['q'] = trim($query['q']);
            }
        }

        foreach (['yearFrom', 'yearTo'] as $field) {
            if (isset($query[$field])) {
                $year = is_string($query[$field]) ? filter_var($query[$field], FILTER_VALIDATE_INT) : false;
                if ($year === false || $year < self::MIN_YEAR || $year > self::MAX_YEAR) {
                    $errors[] = ['field' => $field, 'message' => 'must be a year from ' . self::MIN_YEAR . ' to ' . self::MAX_YEAR];
                } else {
                    $filters[$field] = $year;
                }
            }
        }

        if (isset($filters['yearFrom'], $filters['yearTo']) && $filters['yearFrom'] > $filters['yearTo']) {
            $errors[] = ['field' => 'yearFrom', 'message' => 'must not be after yearTo'];
        }

        return [$filters, $errors];
    }

    // returns [sort, order, errors]; defaults: sort=id, order=asc
    private function readSort(array $query): array
    {
        $errors = [];
        $allowed = array_keys(MovieRepository::SORT_COLUMNS);

        $sort = $query['sort'] ?? 'id';
        if (!is_string($sort) || !in_array($sort, $allowed, true)) {
            $errors[] = ['field' => 'sort', 'message' => 'must be one of: ' . implode(', ', $allowed)];
            $sort = 'id';
        }

        $order = $query['order'] ?? 'asc';
        if (!is_string($order) || !in_array($order, self::ORDERS, true)) {
            $errors[] = ['field' => 'order', 'message' => 'must be one of: ' . implode(', ', self::ORDERS)];
            $order = 'asc';
        }

        return [$sort, $order, $errors];
    }

    // first/prev/next/last links that keep every other query parameter (filters and sort stay applied)
    private function links(Request $request, int $page, int $limit, int $totalPages): array
    {
        $path = $request->getUri()->getPath();
        $query = $request->getQueryParams();
        $lastPage = max(1, $totalPages);

        $url = function (int $p) use ($path, $query, $limit): string {
            return $path . '?' . http_build_query(array_merge($query, ['page' => $p, 'limit' => $limit]));
        };

        return [
            'self'  => $url($page),
            'first' => $url(1),
            'prev'  => $page > 1 ? $url(min($page - 1, $lastPage)) : null,
            'next'  => $page < $totalPages ? $url($page + 1) : null,
            'last'  => $url($lastPage),
        ];
    }

    // GET /v1/movies/{id} 200 if sucess but 404 if no id found
    public function show(Request $request, Response $response, array $args): Response
    {
        $id = (int) $args['id'];
        $movie = $this->movies->findById($id);

        if ($movie === null) {
            // the ErrorHandler turns this into the standard JSON 404
            throw ApiException::notFound("Movie with id {$id} not found");
        }
        return $this->json($response, $movie);
    }

    private function json(Response $response, array $payload, int $status = 200): Response
    {
        $response->getBody()->write(json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        return $response->withHeader('Content-Type', 'application/json')->withStatus($status);
    }
}
