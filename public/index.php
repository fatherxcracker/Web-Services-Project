<?php
declare(strict_types=1);

use App\Controllers\MovieController;
use App\Repositories\MovieRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Exception\HttpException;
use Slim\Factory\AppFactory;

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../Database/db.php';

$app = AppFactory::create();
$app->addRoutingMiddleware();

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

// movie list page
$app->get('/', fn (Request $req, Response $res) =>
    $res->withHeader('Location', '/movies.html')->withStatus(302));

// get list, and movies
$app->get('/v1/movies', [$controller, 'list']);
$app->get('/v1/movies/{id:[0-9]+}', [$controller, 'show']);


$app->run();
