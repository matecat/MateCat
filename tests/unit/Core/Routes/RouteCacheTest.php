<?php

declare(strict_types=1);

namespace Matecat\Core\Routes;

use Bootstrap;
use Controller\Routing\RouterCallbacks;
use Matecat\Jagua\App;
use Matecat\Jagua\Router;
use Matecat\Jagua\Routes\Route;
use Matecat\Jagua\Routes\RouteCacheState;
use Matecat\TestHelpers\AbstractTest;
use Model\FeaturesBase\FeatureCodes;
use Model\FeaturesBase\PluginsLoader;
use PHPUnit\Framework\Attributes\Test;

/**
 * The route set that router.php registers (middleware, lib/Routes and the plugins) must be served whole from
 * the Jagua route cache: one closure or setup call in it would make every request run the route files again.
 */
class RouteCacheTest extends AbstractTest
{
    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        $this->file = sys_get_temp_dir() . '/matecat-route-cache-test-' . bin2hex(random_bytes(6)) . '.php';
    }

    protected function tearDown(): void
    {
        Router::clearRouteCache($this->file);
        parent::tearDown();
    }

    #[Test]
    public function the_real_route_set_is_served_from_a_warm_cache(): void
    {
        // First request: no cache file, the route files run and the first match() writes the file
        $cold = $this->router();
        $this->assertFalse($cold->useRouteCache($this->file));
        $this->registerRoutes($cold);
        $cold->match('/api/v2/ping', 'HEAD');
        $this->assertFileExists($this->file);

        // Second request: the cache holds every route, so router.php skips the route files
        $warm = $this->router();
        $this->assertTrue($warm->useRouteCache($this->file), 'a closure route or a setup call forces a replay');
        $this->assertSame(RouteCacheState::Warm, $warm->routeCacheState());

        $routes = array_values($cold->routes()->all());
        $this->assertGreaterThan(300, count($routes), 'the route files were not loaded');
        $differences = [];
        foreach ($routes as $route) {
            if ($route->originalPath === '*') {
                continue;
            }
            $uri = $this->sampleUri($route);
            $method = $route->method ?? 'GET';
            if ($this->matchedSources($cold, $uri, $method) !== $this->matchedSources($warm, $uri, $method)) {
                $differences[] = "$method $uri";
            }
        }

        $this->assertSame([], $differences, 'the warm cache resolves these requests to other callbacks');
    }

    #[Test]
    public function the_plugin_routes_are_in_the_cache(): void
    {
        $cold = $this->router();
        $cold->useRouteCache($this->file);
        $this->registerRoutes($cold);
        $cold->match('/', 'GET');

        $warm = $this->router();
        $warm->useRouteCache($this->file);
        $result = $warm->match('/plugins/' . FeatureCodes::SECOND_PASS_REVIEW . '/project/7/abc/reviews', 'POST');

        $this->assertNotEmpty($result->routes, 'the revision feature route is missing from the cache');
    }

    /**
     * A router wired as router.php wires it, before useRouteCache().
     */
    private function router(): Router
    {
        $app = new App();
        $app->register('getDatabase', [Bootstrap::class, 'getDatabase']);
        $router = new Router(app: $app);
        $router->setLazyCallbackFactory([RouterCallbacks::class, 'buildControllerOrRunMiddleware']);
        $router->onHttpError([RouterCallbacks::class, 'onHttpError']);
        $router->onError([RouterCallbacks::class, 'onError']);

        return $router;
    }

    /**
     * The registration block of router.php, through the test route() helper.
     */
    private function registerRoutes(Router $router): void
    {
        $previous = $GLOBALS['router'] ?? null;
        $GLOBALS['router'] = $router;
        try {
            $router->respond(null, '*', [RouterCallbacks::class, 'applyCors']);
            $router->respond('OPTIONS', '*', [RouterCallbacks::class, 'answerPreflight']);
            foreach (glob(__DIR__ . '/../../../../lib/Routes/*.php') ?: [] as $file) {
                (static function (string $file): void {
                    $router = $GLOBALS['router'];
                    require $file;
                })($file);
            }
            PluginsLoader::loadRoutes($router);
        } finally {
            $GLOBALS['router'] = $previous;
        }
    }

    /**
     * A URI the route matches: each parameter filled with "7", each optional mark dropped.
     */
    private function sampleUri(Route $route): string
    {
        $path = preg_replace('`\[[^\]]*]`', '7', $route->namespace . $route->originalPath);

        return str_replace('?', '', (string)$path);
    }

    /**
     * The callbacks of the routes and middleware that a request matches, as the route cache stores them.
     *
     * @return list<mixed>
     */
    private function matchedSources(Router $router, string $uri, string $method): array
    {
        $result = $router->match($uri, $method);
        $sources = [];
        foreach ([...array_keys($result->middleware), ...array_keys($result->routes)] as $ordinal) {
            $sources[] = $router->routeSource($ordinal);
        }

        return $sources;
    }
}
