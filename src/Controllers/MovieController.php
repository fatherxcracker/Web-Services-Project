<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Repositories\MovieRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

class MovieController
{   
    // constructor property promotion (passed through index.php)
    public function __construct(private MovieRepository $movies)
    {
    }

    // GET /v1/movies 200 ok and even if empty its still 200 just returns empty list
    public function list(Request $request, Response $response): Response
    {
        $items = $this->movies->findAll();
        return $this->json($response, ['data' => $items, 'count' => count($items)]);
    }

    // GET /v1/movies/{id} 200 if sucess but 404 if no id found
    public function show(Request $request, Response $response, array $args): Response
    {
        $id = (int) $args['id'];
        $movie = $this->movies->findById($id);

        if ($movie === null) {
            return $this->json($response, [
                'error' => ['status' => 404, 'message' => "Movie with id {$id} not found"],
            ], 404);
        }
        return $this->json($response, $movie);
    }

    private function json(Response $response, array $payload, int $status = 200): Response
    {
        $response->getBody()->write(json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        return $response->withHeader('Content-Type', 'application/json')->withStatus($status);
    }
}
