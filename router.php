<?php

use Controller\Abstracts\JaguaController;
use Controller\API\Commons\Exceptions\AuthenticationError;
use Controller\API\Commons\Exceptions\AuthorizationError;
use Controller\API\Commons\Exceptions\ConflictError;
use Controller\API\Commons\Exceptions\NotFoundException;
use Controller\API\Commons\Exceptions\UnprocessableException;
use Controller\API\Commons\Exceptions\ValidationError;
use Controller\Cors\CorsHandler;
use Matecat\Jagua\App;
use Matecat\Jagua\Request;
use Matecat\Jagua\Response;
use Matecat\Jagua\Router;
use Matecat\Jagua\ServiceProvider;
use Matecat\Locales\InvalidLanguageException;
use Model\Exceptions\ValidationError as Model_ValidationError;
use Model\FeaturesBase\PluginsLoader;
use Swaggest\JsonSchema\InvalidValue;
use Utils\Logger\LoggerFactory;
use Utils\Registry\AppConfig;
use Utils\Validator\JSONSchema\Errors\JSONValidatorException;
use Utils\Validator\JSONSchema\Errors\JsonValidatorGenericException;
use View\API\Commons\Error;

require_once './lib/Bootstrap.php';

/** @noinspection PhpUnhandledExceptionInspection */
Bootstrap::start();

$app = new App();
$app->register('getDatabase', fn() => Bootstrap::getDatabase());
$router = new Router(app: $app);
$isView = false;

// Handler #1 of 2: STAMP the CORS headers on EVERY response.
// `null` method + `'*'` path matches every request (GET/POST/OPTIONS, even a
// 404), because a normal GET/POST response also needs the headers or the
// browser won't let the shard page read it. The `'*'` path makes it middleware:
// Jagua runs it before the route that answers the request, wherever it is
// registered, and it never answers the request itself.
$router->respond(null, '*', function (Request $request, Response $response): void {
    // CORS for the AJAX domain-sharding feature. The page is served from
    // AppConfig::$HTTPHOST and its XHR calls target the shard hosts
    // ({i}.ajax.<host>), a different origin, so those requests carry
    // `Origin: <HTTPHOST>` and must be allowed. The handler reflects ONLY that one
    // origin — never a wildcard or sibling subdomain (CWE-942) — derived from
    // config so it is correct on any install domain.
    (new CorsHandler(
        AppConfig::$HTTPHOST,
        AppConfig::$ENABLE_MULTI_DOMAIN_API
    ))->apply($request, $response);
});

// Handler #2 of 2 — ANSWER the CORS preflight.
// A preflight is an OPTIONS request; no controller declares OPTIONS, so without
// this it would get an empty 200. Jagua answers no 405 to an OPTIONS request whose path
// a route matches: it sets the Allow header and leaves the response to this middleware,
// which sets the empty 204. Runs together with handler #1, so a preflight gets `204` +
// the Access-Control-Allow-* headers. A preflight for a path no route matches still
// gets the 404 of onHttpError(). Kept separate from #1 because the 204 must apply ONLY
// to OPTIONS, while the header stamping applies to every method.
$router->respond('OPTIONS', '*', function (Request $request, Response $response): void {
    $response->code(204);
});

/**
 * @param string $path
 * @param string $method
 * @param array{0: class-string<JaguaController>, 1: string} $callback
 *
 * @return void
 */
function route(string $path, string $method, array $callback): void
{
    global $router, $isView;
    // Jagua runs only the first route, in registration order, whose path and method match.
    $router->respond(
        $method,
        $path,
        function (Request $request, Response $response, ServiceProvider $service, App $app) use ($callback, &$isView): void {
            $instance = new $callback[0]($request, $response, $service, $app);
            $isView = $instance->isView();
            $instance->respond($callback[1]);
        }
    );
}

/**
 * Handles HTTP errors for the Jagua router.
 * Since the Jagua router now manages all requests (see .htaccess),
 * this function is triggered whenever an HTTP error occurs.
 *
 * Specifically, it handles 404 errors (when no routes match in Jagua)
 * by rendering a custom view for the 404 error page.
 *
 * @param int $code The HTTP error code.
 */
$router->onHttpError(function (int $code, Router $router) use (&$isView) {
    /** @var bool $isView */
    // Check if the error code is 404 (page not found)
    if ($code == 404) {
        // A true 404 means no route matched at all, so no controller ever ran to set $isView —
        // it is still sitting at its initial false. Fall back to the path shape.
        if ($isView || !JaguaController::isApiPath($router->request()->pathname())) {
            // Jagua hands what an HTTP error handler throws to onError(). Mark the request as a
            // view so that onError() rethrows it to the Bootstrap exception handler, which
            // renders the 404 page, instead of answering with JSON.
            $isView = true;
            throw new NotFoundException('Not found.');
        } else {
            // If not a view, return a JSON response with the error
            $router->response()->code(404);
            $router->response()->json((new Error(new NotFoundException('Not found.')))->render());
        }
    }
});

$router->onError(function (Router $router, string $err_msg, string $err_type, Throwable $exception) use (&$isView) {
    if (!$isView) {
        $router->response()->noCache();
        $logger = LoggerFactory::getLogger('exception_handler', 'fatal_errors.txt');

        switch (get_class($exception)) {
            case \Swaggest\JsonSchema\Exception::class:
            case JSONValidatorException::class:
            case JsonValidatorGenericException::class:
            case ValidationError::class:
            case InvalidLanguageException::class:
            case InvalidValue::class:
            case InvalidArgumentException::class:
            case DomainException::class:
            case UnexpectedValueException::class:
            case Model_ValidationError::class:
                $router->response()->code(400);
                $router->response()->json((new Error($exception))->render());
                break;
            case AuthenticationError::class: // authentication requested
                $router->response()->code(401);
                $router->response()->json((new Error($exception))->render());
                break;
            case AuthorizationError::class: // invalid permissions to access the resource
            case \Model\Exceptions\AuthorizationError::class:
                $router->response()->code(403);
                $router->response()->json((new Error($exception))->render());
                break;
            case NotFoundException::class:
            case Model\Exceptions\NotFoundException::class:
            $logger->debug('Record Not found error for URI: ' . $_SERVER['REQUEST_URI']);
                $logger->debug((new Error($exception))->render(true));
                $router->response()->code(404);
                $router->response()->json((new Error($exception))->render());
                break;
            case ConflictError::class:
                $logger->debug('Conflict error for URI: ' . $_SERVER['REQUEST_URI']);
                $logger->debug((new Error($exception))->render(true));
                $router->response()->code(409);
                $router->response()->json((new Error($exception))->render());
                break;
            case UnprocessableException::class:
                $router->response()->code(422);
                $router->response()->json((new Error($exception))->render());
                break;
            case PDOException::class:
                $router->response()->code(503);
                $logger->debug((new Error($exception))->render(true));
                break;
            default:
                $httpCode = $exception->getCode() >= 400 && $exception->getCode() <= 511 ? $exception->getCode() : 500;
                $router->response()->code($httpCode);
                $logger->debug((new Error($exception))->render(true));
                $router->response()->json(new Error($exception));
                break;
        }

        // Jagua treats the exception as handled only when the handler returns true. Any other value lets it
        // leave dispatch() after the JSON error above was sent, and the Bootstrap exception handler would
        // answer a second time.
        return true;
    } else {
        // if the error is in a view, we must render the exception through the Bootstrap exception handler
        throw $exception;
    }
});

require './lib/Routes/view_routes.php';
require './lib/Routes/api_v1_routes.php';
require './lib/Routes/api_v2_routes.php';
require './lib/Routes/api_v3_routes.php';
require './lib/Routes/gdrive_routes.php';
require './lib/Routes/oauth_routes.php';
require './lib/Routes/app_routes.php';
PluginsLoader::loadRoutes($router);

/** @noinspection PhpUnhandledExceptionInspection */
$router->dispatch();
