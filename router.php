<?php /** @noinspection PhpUnhandledExceptionInspection */

use Controller\Abstracts\JaguaController;
use Controller\Routing\RouteCacheFile;
use Controller\Routing\RouterCallbacks;
use Matecat\Jagua\App;
use Matecat\Jagua\Router;
use Model\FeaturesBase\PluginsLoader;
use Utils\Logger\LoggerFactory;
use Utils\Registry\AppConfig;

require_once './lib/Bootstrap.php';

Bootstrap::start();

$app = new App();
$app->register('getDatabase', [Bootstrap::class, 'getDatabase']);
$router = new Router(app: $app);
// The same logger as JaguaController: without one, Jagua writes its route cache lines (a file it cannot write
// or ignores) with error_log(), into the Apache error log, outside the application logs
$routerLogger = LoggerFactory::getLogger();
$router->setLogger($routerLogger);

// Every callback below names a class and a method, never a closure, so that Jagua can keep the
// routes in its route cache. RouterCallbacks::buildControllerOrRunMiddleware() builds the controller
// of each route.
$router->setLazyCallbackFactory([RouterCallbacks::class, 'buildControllerOrRunMiddleware']);
$router->onHttpError([RouterCallbacks::class, 'onHttpError']);
$router->onError([RouterCallbacks::class, 'onError']);

/**
 * Registers a route on the global router: a passthrough to Router::respond(), kept so that the route
 * files and the plugins need no change.
 *
 * Example: route('/api/v2/ping', 'GET', [PingController::class, 'ping']). Jagua runs only the first
 * route, in registration order, whose path and method match.
 *
 * @param string $path
 * @param string $method
 * @param array{0: class-string<JaguaController>, 1: string} $callback
 *
 * @return void
 * @throws Throwable
 */
function route(string $path, string $method, array $callback): void
{
    global $router;
    $router->respond($method, $path, $callback);
}

// The route cache: with a warm cache file Jagua loads the routes from it and the route files do not run.
// The setup calls above stay before useRouteCache(), so that the cache can skip the route files.
// RouteCacheFile picks the file, or returns null to keep the cache off (in the tests). Without OPcache the
// cache stays off: parsing the cache file on every request costs more than registering the routes.
$routeCacheFile = RouteCacheFile::opcacheIsActive()
    ? RouteCacheFile::path(
        AppConfig::$ENV,
        AppConfig::$BUILD_NUMBER,
        AppConfig::$ROOT,
        sys_get_temp_dir(),
        $routerLogger
    )
    : null;

if ($routeCacheFile === null || !$router->useRouteCache($routeCacheFile)) {
    // Everything in this block runs only with a cold cache, so it must register the same routes on every
    // request, whatever the URI, and do nothing else.

    // Middleware: a "*" path runs before the route that answers the request, wherever it is registered,
    // and never answers the request itself. The CORS headers go on every response, a 404 included;
    // only an OPTIONS preflight gets the empty 204.
    // They are [class, method] arrays like the routes, so Jagua sends them to
    // RouterCallbacks::buildControllerOrRunMiddleware() too: it runs them as public static methods, since
    // they are not controllers.
    $router->respond(null, '*', [RouterCallbacks::class, 'applyCors']);
    $router->respond('OPTIONS', '*', [RouterCallbacks::class, 'answerPreflight']);

    require './lib/Routes/view_routes.php';
    require './lib/Routes/api_v1_routes.php';
    require './lib/Routes/api_v2_routes.php';
    require './lib/Routes/api_v3_routes.php';
    require './lib/Routes/gdrive_routes.php';
    require './lib/Routes/oauth_routes.php';
    require './lib/Routes/app_routes.php';
    PluginsLoader::loadRoutes($router);
}

RouterCallbacks::resetRequestState();
$router->dispatch();
