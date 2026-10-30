<?php
declare(strict_types=1);

use App\Controllers\MovieController;
use App\Controllers\ReviewController;
use App\Controllers\WatchlistController;
use App\Middleware\ContentNegotiationMiddleware;
use App\Repositories\MovieRepository;
use App\Repositories\ReviewRepository;
use App\Repositories\WatchlistRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Exception\HttpException;
use Slim\Factory\AppFactory;

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../Database/db.php';

$app = AppFactory::create();
$app->addRoutingMiddleware();

// Content negotiation (406 / 415). Added BEFORE the error middleware so the
// error middleware stays the outermost layer and catches everything.
$app->add(new ContentNegotiationMiddleware($app->getResponseFactory()));

// error middleware
$errorMiddleware = $app->addErrorMiddleware(true, true, true);
$errorMiddleware->setDefaultErrorHandler(
    function (Request $request, Throwable $e) use ($app): Response {
        $status = $e instanceof HttpException ? $e->getCode() : 500;
        $message = $e instanceof HttpException ? $e->getMessage() : 'Internal server error';
        error_log((string) $e);

        $response = $app->getResponseFactory()->createResponse($status);
        $response->getBody()->write(json_encode(
            ['error' => ['status' => $status, 'message' => $message]]
        ));
        return $response->withHeader('Content-Type', 'application/json');
    }
);

$controller = new MovieController(new MovieRepository(db_connect(...)));
$reviews = new ReviewController(new ReviewRepository(db_connect(...)));
$watchlist = new WatchlistController(new WatchlistRepository(db_connect(...)));

// movie list page
$app->get('/', fn (Request $req, Response $res) =>
    $res->withHeader('Location', '/movies.html')->withStatus(302));

// get list, and movies
$app->get('/v1/movies', [$controller, 'list']);
$app->get('/v1/movies/{id:[0-9]+}', [$controller, 'show']);

// reviews (Lab 6 Part 4)
$app->get('/v1/movies/{id:[0-9]+}/reviews', [$reviews, 'list']);
$app->post('/v1/movies/{id:[0-9]+}/reviews', [$reviews, 'create']);
$app->get('/v1/reviews/{id:[0-9]+}', [$reviews, 'show']);
$app->put('/v1/reviews/{id:[0-9]+}', [$reviews, 'update']);

// watchlist (Lab 6 Part 4)
$app->get('/v1/users/{userId:[0-9]+}/watchlist', [$watchlist, 'list']);
$app->post('/v1/users/{userId:[0-9]+}/watchlist', [$watchlist, 'add']);
$app->get('/v1/users/{userId:[0-9]+}/watchlist/{movieId:[0-9]+}', [$watchlist, 'show']);
$app->put('/v1/users/{userId:[0-9]+}/watchlist/{movieId:[0-9]+}', [$watchlist, 'update']);

$app->run();