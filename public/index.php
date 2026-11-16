<?php
declare(strict_types=1);

use App\Controllers\AuthController;
use App\Controllers\MovieController;
use App\Controllers\MovieDetailsController;
use App\Controllers\ReviewController;
use App\Controllers\WatchlistController;
use App\Errors\ErrorHandler;
use App\External\TmdbClient;
use App\Logging\Logger;
use App\Middleware\AuthMiddleware;
use App\Middleware\ContentNegotiationMiddleware;
use App\Middleware\CorsMiddleware;
use App\Middleware\RequestIdMiddleware;
use App\Middleware\RequestLoggingMiddleware;
use App\Repositories\LoginAttemptRepository;
use App\Repositories\MovieRepository;
use App\Repositories\ReviewRepository;
use App\Repositories\TokenRepository;
use App\Repositories\UserRepository;
use App\Repositories\WatchlistRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\StreamFactory;

// never print PHP errors into responses; they go to the log instead
ini_set('display_errors', '0');
ini_set('log_errors', '1');
// stack traces in logs/app.log must not show function arguments (a password passed to password_verify, a token...)
ini_set('zend.exception_ignore_args', '1');
error_reporting(E_ALL);

// turn PHP warnings/notices into exceptions so the ErrorHandler returns a clean JSON 500
// deprecation notices are only logged, so a newer PHP version doesn't break the API
set_error_handler(function (int $severity, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $severity)) {
        return false;
    }
    if ($severity === E_DEPRECATED || $severity === E_USER_DEPRECATED) {
        error_log("Deprecated: {$message} in {$file}:{$line}");
        return true;
    }
    throw new ErrorException($message, 0, $severity, $file, $line);
});

// last line of defence: fatal errors (e.g. missing vendor folder) can't be caught,
// so send a plain JSON 500 instead of a blank page
register_shutdown_function(function (): void {
    $err = error_get_last();
    if ($err === null || !in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        return;
    }
    // our error handler would turn any warning raised here into a second fatal error
    restore_error_handler();
    if (!headers_sent()) {
        // header() with a status code works even when PHP already set one (http_response_code() warns in PHP 8.5)
        header('Content-Type: application/json', true, 500);
        echo json_encode(['error' => ['status' => 500, 'code' => 'INTERNAL_ERROR', 'message' => 'Internal server error']]);
    }
});

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../Database/db.php';

$app = AppFactory::create();
$logger = new Logger();   // writes to logs/app.log

// middleware runs from the LAST added (outermost) to the FIRST added (innermost):
//   RequestId -> RequestLogging -> CORS -> Error handler -> Auth -> ContentNegotiation -> Routing -> controller
// so every request gets an ID first, the logger sees the final status even for errors,
// and CORS headers are added to every answer, including errors
$app->addRoutingMiddleware();

// Content negotiation (JSON/XML output, 406 / 415). Added BEFORE the error middleware so the
// error middleware stays outside it and catches everything.
$app->add(new ContentNegotiationMiddleware(new StreamFactory()));

// Auth: who is calling? Sets the 'user' request attribute from "Authorization: Bearer <token>",
// or null for a guest. It never blocks a request; protected routes check it (src/Auth/Auth.php).
// It also logs every 401/403/429 as an "AUTH ..." line with the user id (never the token).
$app->add(new AuthMiddleware(new TokenRepository(db_connect(...)), $logger));

// global exception handler: every error becomes the same JSON shape (see src/Errors/ErrorHandler.php)
$errorMiddleware = $app->addErrorMiddleware(false, false, false);
$errorMiddleware->setDefaultErrorHandler(new ErrorHandler($app->getResponseFactory(), $logger));

// CORS: lets the browser client in client/ (another origin, e.g. port 5500) call the API.
// Answers OPTIONS preflight itself; allowed origins come from CORS_ALLOWED_ORIGINS (config.local.php)
$app->add(CorsMiddleware::fromConfig($app->getResponseFactory()));

// one log line per request (method, path, status, duration)
$app->add(new RequestLoggingMiddleware($logger));

// X-Request-Id on every response
$app->add(new RequestIdMiddleware());

$controller = new MovieController(new MovieRepository(db_connect(...)));
$reviews = new ReviewController(new ReviewRepository(db_connect(...)));
$watchlist = new WatchlistController(new WatchlistRepository(db_connect(...)));
$auth = new AuthController(
    new UserRepository(db_connect(...)),
    new TokenRepository(db_connect(...)),
    new LoginAttemptRepository(db_connect(...)),
    $logger
);
$details = new MovieDetailsController(
    new MovieRepository(db_connect(...)),
    new ReviewRepository(db_connect(...)),
    TmdbClient::fromConfig($logger)
);

// movie list page
$app->get('/', fn (Request $req, Response $res) =>
    $res->withHeader('Location', '/movies.html')->withStatus(302));

// Access per route (SECURITY_PLAN.md section 3): Public, User, Owner, Curator, Admin.
// Without access: 401 when not logged in, 403 when logged in but not allowed.

// accounts and login (Build 3, SECURITY_PLAN.md section 4)
$app->post('/v1/auth/register', [$auth, 'register']);    // Public
$app->post('/v1/auth/login', [$auth, 'login']);          // Public (rate-limited: 429)
$app->post('/v1/auth/logout', [$auth, 'logout']);        // User
$app->get('/v1/auth/me', [$auth, 'me']);                 // User

// get list, and movies
$app->get('/v1/movies', [$controller, 'list']);                       // Public
$app->get('/v1/movies/{id:[0-9]+}', [$controller, 'show']);           // Public
$app->post('/v1/movies', [$controller, 'create']);                    // Curator
$app->put('/v1/movies/{id:[0-9]+}', [$controller, 'update']);         // Curator
$app->delete('/v1/movies/{id:[0-9]+}', [$controller, 'delete']);      // Admin

// composite: our movie + latest reviews + live TMDB data in one response
$app->get('/v1/movies/{id:[0-9]+}/details', [$details, 'show']);      // Public

// reviews (Lab 6 Part 4)
$app->get('/v1/movies/{id:[0-9]+}/reviews', [$reviews, 'list']);      // Public
$app->post('/v1/movies/{id:[0-9]+}/reviews', [$reviews, 'create']);   // User (author = token)
$app->get('/v1/reviews/{id:[0-9]+}', [$reviews, 'show']);             // Public
$app->put('/v1/reviews/{id:[0-9]+}', [$reviews, 'update']);           // Owner
$app->delete('/v1/reviews/{id:[0-9]+}', [$reviews, 'delete']);        // Owner or Admin

// watchlist (Lab 6 Part 4)
$app->get('/v1/users/{userId:[0-9]+}/watchlist', [$watchlist, 'list']);                          // Owner or Admin
$app->post('/v1/users/{userId:[0-9]+}/watchlist', [$watchlist, 'add']);                          // Owner
$app->get('/v1/users/{userId:[0-9]+}/watchlist/{movieId:[0-9]+}', [$watchlist, 'show']);         // Owner or Admin
$app->put('/v1/users/{userId:[0-9]+}/watchlist/{movieId:[0-9]+}', [$watchlist, 'update']);       // Owner
$app->delete('/v1/users/{userId:[0-9]+}/watchlist/{movieId:[0-9]+}', [$watchlist, 'remove']);    // Owner

// the same watchlist routes for the logged-in user, so pages don't need to know their own id
$app->get('/v1/me/watchlist', [$watchlist, 'list']);                                             // User
$app->post('/v1/me/watchlist', [$watchlist, 'add']);                                             // User
$app->get('/v1/me/watchlist/{movieId:[0-9]+}', [$watchlist, 'show']);                           // User
$app->put('/v1/me/watchlist/{movieId:[0-9]+}', [$watchlist, 'update']);                         // User
$app->delete('/v1/me/watchlist/{movieId:[0-9]+}', [$watchlist, 'remove']);                      // User

$app->run();