<?php

namespace Matecat\Core\Routes;

use Controller\Abstracts\JaguaController;
use Matecat\Jagua\Router;
use Matecat\Jagua\Routes\Route;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Every request must match at most one route: then the route registration order decides nothing,
 * and the router may reorder the routes (for example to serve them from a cache).
 *
 * For each route the test builds sample URIs (each parameter filled with values of its type, each
 * optional part present and absent) and checks that no other route with the same method matches
 * them. A shared URI is found when one route's sample falls in the other route's pattern.
 */
class RouteOverlapTest extends TestCase
{
    /**
     * Values tried for each parameter type that lib/Routes uses (see RouteRegexCompiler::MATCH_TYPES):
     * '7' is valid for both types, 'b' and 'x-y' only for the untyped parameter. A route with another
     * type fails the test until its values are added here.
     */
    private const array SAMPLES = [
        'i' => ['7'],
        '' => ['7', 'b', 'x-y'],
    ];

    #[Test]
    public function no_request_matches_two_routes(): void
    {
        $routes = $this->loadRoutes();
        $this->assertGreaterThan(300, count($routes), 'the route files were not loaded');

        $overlaps = [];
        foreach ($routes as $a => $route) {
            foreach ($this->sampleUris($route->namespace . $route->originalPath) as $uri) {
                foreach ($routes as $b => $other) {
                    if ($b === $a || $other->method !== $route->method || preg_match($other->getCompiledRegex(), $uri) !== 1) {
                        continue;
                    }
                    [$first, $second] = $a < $b ? [$route, $other] : [$other, $route];
                    $overlaps[min($a, $b) . '-' . max($a, $b)] = sprintf(
                        "%s %s\n    %s -> %s\n    %s -> %s",
                        $route->method,
                        $uri,
                        $first->namespace . $first->originalPath,
                        $first->getName(),
                        $second->namespace . $second->originalPath,
                        $second->getName()
                    );
                }
            }
        }

        $this->assertSame(
            [],
            array_values($overlaps),
            "Requests matched by two routes (the first registered wins):\n" . implode("\n", $overlaps)
        );
    }

    /**
     * Every route must name a controller and one of its public methods. The lazy callback factory
     * (RouterCallbacks::buildControllerOrRunMiddleware()) refuses any other class, and a missing method fails only when a
     * request hits the route, as a 500.
     *
     * Example: route('/_status', 'POST', [GlossaryController::class, 'status']) fails here, because
     * GlossaryController has no status() method.
     */
    #[Test]
    public function every_route_names_a_public_method_of_a_controller(): void
    {
        $routes = $this->loadRoutes();

        $broken = [];
        foreach ($routes as $route) {
            // The test route() helper names each route "Class::method #n"
            $this->assertNotNull($route->getName(), 'a route was registered without the route() helper');
            [$class, $method] = explode('::', explode(' #', $route->getName())[0]);
            $target = "{$route->method} {$route->namespace}{$route->originalPath} -> $class::$method";
            if (!is_subclass_of($class, JaguaController::class)) {
                $broken[] = "$target: not a " . JaguaController::class;
            } elseif (!method_exists($class, $method) || !(new ReflectionMethod($class, $method))->isPublic()) {
                $broken[] = "$target: no public method $method()";
            }
        }

        $this->assertSame([], $broken, "Routes that answer 500 when a request hits them:\n" . implode("\n", $broken));
    }

    /**
     * Registers lib/Routes/*.php on a real Jagua, through the test route() helper.
     *
     * @return list<Route>
     */
    private function loadRoutes(): array
    {
        $previous = $GLOBALS['router'] ?? null;
        $GLOBALS['router'] = $router = new Router();

        try {
            foreach (glob(__DIR__ . '/../../../../lib/Routes/*.php') ?: [] as $file) {
                (static function (string $file): void {
                    $router = $GLOBALS['router'];
                    require $file;
                })($file);
            }
        } finally {
            $GLOBALS['router'] = $previous;
        }

        return array_values($router->routes()->all());
    }

    /**
     * The URIs a route path can match: every combination of parameter samples, with each optional
     * parameter present and absent.
     *
     * @return list<string>
     */
    private function sampleUris(string $path): array
    {
        if (preg_match('`\[([^:\]]*)(?::([^\]]*))?](\?)?`', $path, $m, PREG_OFFSET_CAPTURE) !== 1) {
            return [str_replace('?', '', $path)];
        }

        [$block, $offset] = $m[0];
        $type = $m[1][0];
        $head = substr($path, 0, $offset);
        $rests = $this->sampleUris(substr($path, $offset + strlen($block)));

        $this->assertArrayHasKey($type, self::SAMPLES, "no sample values for the parameter type '$type' of $path");
        $values = self::SAMPLES[$type];
        if (isset($m[3])) {
            $values[] = '';
        }

        $uris = [];
        foreach ($values as $value) {
            // An absent optional parameter takes its leading '/' or '.' with it
            $start = ($value === '' && in_array(substr($head, -1), ['/', '.'], true)) ? substr($head, 0, -1) : $head;
            foreach ($rests as $rest) {
                $uris[] = str_replace('?', '', $start) . $value . $rest;
            }
        }

        return $uris;
    }
}
