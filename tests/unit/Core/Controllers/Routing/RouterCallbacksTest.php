<?php

declare(strict_types=1);

namespace Matecat\Core\Controllers\Routing;

use Bootstrap;
use Controller\Abstracts\JaguaController;
use Controller\API\Commons\Exceptions\AuthenticationError;
use Controller\API\Commons\Exceptions\AuthorizationError;
use Controller\API\Commons\Exceptions\ConflictError;
use Controller\API\Commons\Exceptions\NotFoundException;
use Controller\API\Commons\Exceptions\UnprocessableException;
use Controller\API\Commons\Exceptions\ValidationError;
use Controller\Routing\RouterCallbacks;
use DomainException;
use Exception;
use InvalidArgumentException;
use Matecat\Jagua\App;
use Matecat\Jagua\Exceptions\InvalidCallableException;
use Matecat\Jagua\Request;
use Matecat\Jagua\Response;
use Matecat\Jagua\Router;
use Matecat\Jagua\Routes\RouteCacheState;
use Matecat\TestHelpers\AbstractTest;
use Matecat\TestHelpers\CapturesNamedLogs;
use Monolog\LogRecord;
use Model\Exceptions\AuthorizationError as ModelAuthorizationError;
use Model\Exceptions\NotFoundException as ModelNotFoundException;
use Model\Exceptions\ValidationError as ModelValidationError;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use ReflectionProperty;
use RuntimeException;
use Throwable;
use UnexpectedValueException;
use Utils\Registry\AppConfig;

/**
 * Tests for {@see RouterCallbacks}: each case wires a real Jagua router as router.php does and runs one
 * request through Router::handle(), which returns the response without sending it.
 */
class RouterCallbacksTest extends AbstractTest
{
    use CapturesNamedLogs;

    private string $httpHost;
    private bool $multiDomain;
    private mixed $requestUri;

    protected function setUp(): void
    {
        parent::setUp();
        $this->httpHost    = AppConfig::$HTTPHOST;
        $this->multiDomain = AppConfig::$ENABLE_MULTI_DOMAIN_API;
        $this->requestUri  = $_SERVER['REQUEST_URI'] ?? null;
        $_SERVER['REQUEST_URI'] = '/api/v2/router-callbacks-test';
        $this->setIsView(false);
        RouterCallbacksTestThrower::$exception      = null;
        RouterCallbacksTestThrower::$onErrorResult  = null;
        RouterCallbacksTestThrower::$exceptionClass = RuntimeException::class;
        RouterCallbacksTestThrower::$thrown         = null;
    }

    protected function tearDown(): void
    {
        AppConfig::$HTTPHOST                = $this->httpHost;
        AppConfig::$ENABLE_MULTI_DOMAIN_API = $this->multiDomain;
        if ($this->requestUri === null) {
            unset($_SERVER['REQUEST_URI']);
        } else {
            $_SERVER['REQUEST_URI'] = $this->requestUri;
        }
        $this->setIsView(false);
        parent::tearDown();
    }

    // ── buildControllerOrRunMiddleware() ─────────────────────────────────────────────────────────

    #[Test]
    public function a_controller_route_builds_the_controller_and_runs_its_action(): void
    {
        $router = $this->router();
        $router->respond('GET', '/api/v2/ping', [RouterCallbacksTestApiController::class, 'ping']);

        $response = $router->handle($this->request('GET', '/api/v2/ping'));

        $this->assertSame(200, $response->code());
        $this->assertSame(['pong' => '/api/v2/ping'], json_decode($response->body(), true));
        $this->assertFalse(RouterCallbacks::isView(), 'an API controller is not a view');
    }

    #[Test]
    public function a_view_controller_route_marks_the_request_as_a_view(): void
    {
        $router = $this->router();
        $router->respond('GET', '/page', [RouterCallbacksTestViewController::class, 'show']);

        $response = $router->handle($this->request('GET', '/page'));

        $this->assertSame('page', $response->body());
        $this->assertTrue(RouterCallbacks::isView());
    }

    #[Test]
    public function a_static_method_route_gets_the_callback_args_and_returns_its_value(): void
    {
        $request = $this->request('GET', '/static');

        $result = RouterCallbacks::buildControllerOrRunMiddleware(RouterCallbacksTestStatic::class, 'echoPath', [$request, new Response()]);

        $this->assertSame('/static', $result);
        $this->assertFalse(RouterCallbacks::isView(), 'a static method sets no view state');
    }

    #[Test]
    public function a_static_method_route_runs_through_the_router(): void
    {
        $router = $this->router();
        $router->respond('GET', '/static', [RouterCallbacksTestStatic::class, 'answer']);

        $response = $router->handle($this->request('GET', '/static'));

        $this->assertSame('static /static', $response->body());
    }

    #[Test]
    public function a_class_that_is_not_a_controller_must_name_a_public_static_method(): void
    {
        $this->expectException(InvalidCallableException::class);
        $this->expectExceptionMessage(RouterCallbacksTestStatic::class . '::instanceMethod (not a public static method)');

        RouterCallbacks::buildControllerOrRunMiddleware(RouterCallbacksTestStatic::class, 'instanceMethod', []);
    }

    #[Test]
    public function every_callback_is_cacheable_so_the_route_cache_skips_the_route_file(): void
    {
        $file = sys_get_temp_dir() . '/matecat-router-callbacks-' . bin2hex(random_bytes(6)) . '.php';
        try {
            // First request: no cache file yet, the routes are registered and the first match() writes it.
            $first = $this->router();
            $this->assertFalse($first->useRouteCache($file));
            $this->registerRoutes($first);
            $this->assertSame(200, $first->handle($this->request('GET', '/api/v2/ping'))->code());
            $this->assertFileExists($file);

            // Second request: every route is cacheable, so the route file is skipped (Warm, no replay).
            $second = $this->router();
            $this->assertTrue($second->useRouteCache($file), 'a closure route or a setup call forces a replay');
            $this->assertSame(RouteCacheState::Warm, $second->routeCacheState());
            $response = $second->handle($this->request('GET', '/api/v2/ping'));
            $this->assertSame(['pong' => '/api/v2/ping'], json_decode($response->body(), true));
        } finally {
            Router::clearRouteCache($file);
        }
    }

    // ── applyCors() and answerPreflight() ──────────────────────────────────

    #[Test]
    public function the_cors_middleware_allows_the_app_origin_on_every_response(): void
    {
        AppConfig::$HTTPHOST                = 'https://www.matecat.com';
        AppConfig::$ENABLE_MULTI_DOMAIN_API = true;
        $router                             = $this->router();
        $this->registerRoutes($router);

        $response = $router->handle($this->request('GET', '/api/v2/ping', ['HTTP_ORIGIN' => 'https://www.matecat.com']));

        $this->assertSame(200, $response->code());
        $this->assertSame('https://www.matecat.com', $response->headers()->get('Access-Control-Allow-Origin'));
    }

    #[Test]
    public function an_options_preflight_on_a_known_path_answers_204(): void
    {
        $router = $this->router();
        $this->registerRoutes($router);

        $response = $router->handle($this->request('OPTIONS', '/api/v2/ping'));

        $this->assertSame(204, $response->code());
        $this->assertSame('', $response->body());
    }

    // ── onHttpError() ──────────────────────────────────────────────────────

    #[Test]
    public function an_unknown_api_path_answers_a_json_404(): void
    {
        $router = $this->router();
        $this->registerRoutes($router);

        $response = $router->handle($this->request('GET', '/api/v2/missing'));

        $this->assertSame(404, $response->code());
        $body = json_decode($response->body(), true);
        $this->assertSame('Not found.', $body['errors'][0]['message']);
        $this->assertFalse(RouterCallbacks::isView());
    }

    #[Test]
    public function after_a_reset_an_unknown_api_path_gets_the_json_404_even_after_a_page(): void
    {
        $router = $this->router();
        $this->registerRoutes($router);
        try {
            $router->handle($this->request('GET', '/missing-page'));
            $this->fail('the page 404 must leave handle()');
        } catch (NotFoundException) {
        }
        $this->assertTrue(RouterCallbacks::isView(), 'the page leaves the flag set');

        // The next request of a server that keeps the app in memory
        RouterCallbacks::resetRequestState();
        $router = $this->router();
        $this->registerRoutes($router);
        $response = $router->handle($this->request('GET', '/api/v2/missing'));

        $this->assertFalse(RouterCallbacks::isView());
        $this->assertSame(404, $response->code());
        $this->assertSame('Not found.', json_decode($response->body(), true)['errors'][0]['message']);
    }

    #[Test]
    public function an_unknown_page_throws_to_the_bootstrap_exception_handler(): void
    {
        $router = $this->router();
        $this->registerRoutes($router);

        try {
            $router->handle($this->request('GET', '/missing-page'));
            $this->fail('the page 404 must leave handle()');
        } catch (NotFoundException $e) {
            $this->assertSame('Not found.', $e->getMessage());
        }
        $this->assertTrue(RouterCallbacks::isView(), 'onError() must see the request as a view and rethrow');
    }

    #[Test]
    public function a_page_whose_constructor_throws_still_goes_to_the_bootstrap_exception_handler(): void
    {
        $router = $this->router();
        $router->respond('GET', '/api/v2/broken-page', [RouterCallbacksTestBrokenViewController::class, 'show']);

        try {
            $router->handle($this->request('GET', '/api/v2/broken-page'));
            $this->fail('the page error must leave handle(), not answer JSON');
        } catch (RuntimeException $e) {
            $this->assertSame('constructor failed', $e->getMessage());
        }
        $this->assertTrue(RouterCallbacks::isView());
    }

    #[Test]
    public function a_404_after_a_view_controller_ran_throws_even_on_an_api_path(): void
    {
        $this->setIsView(true);

        $this->expectException(NotFoundException::class);
        RouterCallbacks::onHttpError(404, $this->router());
    }

    #[Test]
    public function an_http_error_other_than_404_is_left_to_jagua(): void
    {
        $router = $this->router();
        $this->registerRoutes($router);

        $response = $router->handle($this->request('POST', '/api/v2/ping'));

        $this->assertSame(405, $response->code());
        $this->assertSame('', $response->body());
        $this->assertSame('GET', $response->headers()->get('Allow'));
    }

    // ── onError() ──────────────────────────────────────────────────────────

    /**
     * @return array<string, array{Throwable, int}>
     */
    public static function apiErrors(): array
    {
        return [
            'json schema'           => [new \Swaggest\JsonSchema\Exception('bad schema'), 400],
            'validation'            => [new ValidationError('bad input'), 400],
            'invalid argument'      => [new InvalidArgumentException('bad argument'), 400],
            'domain'                => [new DomainException('bad domain'), 400],
            'unexpected value'      => [new UnexpectedValueException('bad value'), 400],
            'model validation'      => [new ModelValidationError('bad model'), 400],
            'authentication'        => [new AuthenticationError('log in'), 401],
            'authorization'         => [new AuthorizationError('forbidden'), 403],
            'model authorization'   => [new ModelAuthorizationError('forbidden model'), 403],
            'not found'             => [new NotFoundException('no record'), 404],
            'model not found'       => [new ModelNotFoundException('no model'), 404],
            'conflict'              => [new ConflictError('conflict'), 409],
            'unprocessable'         => [new UnprocessableException('unprocessable'), 422],
            'other, code in range'  => [new RuntimeException('teapot', 418), 418],
            'other, lowest code'    => [new RuntimeException('lowest', 400), 400],
            'other, highest code'   => [new RuntimeException('highest', 511), 511],
            'other, code too low'   => [new RuntimeException('low', 399), 500],
            'other, code too high'  => [new RuntimeException('high', 512), 500],
            'other, no code'        => [new Exception('plain'), 500],
            // The match is on the exact class: a subclass of a listed class takes the fallback code
            'subclass of a listed'  => [new class ('sub domain') extends DomainException {}, 500],
        ];
    }

    /**
     * @return array<string, array{Throwable, string}>
     */
    public static function errorsLoggedWithTheUri(): array
    {
        return [
            'not found'       => [new NotFoundException('no record'), 'Record Not found error for URI: /api/v2/fail'],
            'model not found' => [new ModelNotFoundException('no model'), 'Record Not found error for URI: /api/v2/fail'],
            'conflict'        => [new ConflictError('conflict'), 'Conflict error for URI: /api/v2/fail'],
        ];
    }

    #[Test]
    #[DataProvider('errorsLoggedWithTheUri')]
    public function a_not_found_or_conflict_error_logs_the_request_uri_and_the_error(Throwable $exception, string $uriLine): void
    {
        $log                                   = $this->captureLog('exception_handler');
        RouterCallbacksTestThrower::$exception = $exception;
        $router                                = $this->router();
        $router->respond('GET', '/api/v2/fail', [RouterCallbacksTestThrower::class, 'fail']);

        $router->handle($this->request('GET', '/api/v2/fail'));

        $messages = array_map(fn(LogRecord $record): string => $record->message, $log->getRecords());
        $this->assertSame($uriLine, $messages[0] ?? null);
        $this->assertCount(2, $messages, 'the URI line, then the error with its trace');
        $this->assertStringContainsString($exception->getMessage(), (string)json_encode($log->getRecords()[1]->context));
    }

    #[Test]
    public function the_logged_path_hides_secret_route_params_and_the_query_string(): void
    {
        $log                                   = $this->captureLog('exception_handler');
        RouterCallbacksTestThrower::$exception = new NotFoundException('no record');
        $router                                = $this->router();
        $router->respond('GET', '/api/v2/jobs/[:id_job]/[:password]/[:user_api_key]/[:project_access_token]', [RouterCallbacksTestThrower::class, 'fail']);

        $router->handle($this->request('GET', '/api/v2/jobs/12/s3cr3tpw/ab%2Bkey/t0ken?password=s3cr3tpw'));

        $this->assertSame('Record Not found error for URI: /api/v2/jobs/12/***/***/***', $log->getRecords()[0]->message);
        $logged = (string)json_encode(array_map(fn(LogRecord $record): array => $record->toArray(), $log->getRecords()));
        $this->assertStringNotContainsString('s3cr3tpw', $logged);
        $this->assertStringNotContainsString('t0ken', $logged);
        $this->assertStringNotContainsString('ab+key', $logged);
        $this->assertStringNotContainsString('ab%2Bkey', $logged);
    }

    #[Test]
    public function the_logged_path_hides_secret_route_params_inside_a_segment(): void
    {
        $log                                   = $this->captureLog('exception_handler');
        RouterCallbacksTestThrower::$exception = new NotFoundException('no record');
        $router                                = $this->router();
        $router->respond('GET', '/api/v2/[:name]/user/[a:user_api_key]-[a:user_api_secret]', [RouterCallbacksTestThrower::class, 'fail']);

        // The key is the start of the secret: the secret is masked whole, not left as "***cr3t".
        // A segment with no secret stays as it was sent.
        $router->handle($this->request('GET', '/api/v2/my%20team/user/s3-s3cr3t'));

        $this->assertSame('Record Not found error for URI: /api/v2/my%20team/user/***-***', $log->getRecords()[0]->message);
    }

    /**
     * A 404 or 409 thrown inside the route, after a call that got the secret route param: the trace of that
     * exception carries the secret as a call argument, and neither the URI line nor the logged error shows it.
     *
     * @param class-string<Exception> $exceptionClass
     */
    #[Test]
    #[DataProvider('loggedUriErrors')]
    public function an_error_thrown_inside_the_route_does_not_log_the_secret_it_was_called_with(string $exceptionClass, string $uriLine): void
    {
        $log                                        = $this->captureLog('exception_handler');
        RouterCallbacksTestThrower::$exceptionClass = $exceptionClass;
        $router                                     = $this->router();
        $router->respond('GET', '/api/v2/jobs/[:id_job]/[:password]', [RouterCallbacksTestThrower::class, 'failInsideTheRoute']);

        $ignoreArgs = (string)ini_get('zend.exception_ignore_args');
        ini_set('zend.exception_ignore_args', '0');
        try {
            $router->handle($this->request('GET', '/api/v2/jobs/12/s3cr3tpw'));
        } finally {
            ini_set('zend.exception_ignore_args', $ignoreArgs);
        }

        // The exception itself still has the secret in its trace: the log is what leaves it out
        $this->assertSame('s3cr3tpw', RouterCallbacksTestThrower::$thrown?->getTrace()[0]['args'][0] ?? null);
        $this->assertSame($uriLine . '/api/v2/jobs/12/***', $log->getRecords()[0]->message);
        $this->assertCount(2, $log->getRecords(), 'the URI line, then the error with its trace');
        $this->assertStringNotContainsString(
            's3cr3tpw',
            (string)json_encode(array_map(fn(LogRecord $record): array => $record->toArray(), $log->getRecords()))
        );
    }

    /**
     * @return array<string, array{class-string<Exception>, string}>
     */
    public static function loggedUriErrors(): array
    {
        return [
            '404' => [NotFoundException::class, 'Record Not found error for URI: '],
            '409' => [ConflictError::class, 'Conflict error for URI: '],
        ];
    }

    #[Test]
    public function a_validation_error_logs_nothing(): void
    {
        $log                                   = $this->captureLog('exception_handler');
        RouterCallbacksTestThrower::$exception = new ValidationError('bad input');
        $router                                = $this->router();
        $router->respond('GET', '/api/v2/fail', [RouterCallbacksTestThrower::class, 'fail']);

        $router->handle($this->request('GET', '/api/v2/fail'));

        $this->assertSame([], $log->getRecords());
    }

    #[Test]
    #[DataProvider('apiErrors')]
    public function an_api_error_answers_json_with_its_http_code_and_counts_as_handled(Throwable $exception, int $code): void
    {
        RouterCallbacksTestThrower::$exception = $exception;
        $router                                = $this->router();
        $router->respond('GET', '/api/v2/fail', [RouterCallbacksTestThrower::class, 'fail']);

        // handle() returns: had onError() not returned true, the exception would leave it.
        $response = $router->handle($this->request('GET', '/api/v2/fail'));

        $this->assertSame($code, $response->code());
        $this->assertStringContainsString('no-cache', (string)$response->headers()->get('Cache-Control'));
        $body = json_decode($response->body(), true);
        $this->assertSame($exception->getMessage(), $body['errors'][0]['message']);
    }

    #[Test]
    public function a_pdo_error_answers_503_with_no_body(): void
    {
        RouterCallbacksTestThrower::$exception = new PDOException('connection lost');
        $router                                = $this->router();
        $router->respond('GET', '/api/v2/fail', [RouterCallbacksTestThrower::class, 'fail']);

        $response = $router->handle($this->request('GET', '/api/v2/fail'));

        $this->assertSame(503, $response->code());
        $this->assertSame('', $response->body());
    }

    #[Test]
    public function a_pdo_error_subclass_takes_the_fallback_code_and_a_body(): void
    {
        RouterCallbacksTestThrower::$exception = new class ('lost') extends PDOException {};
        $router                                = $this->router();
        $router->respond('GET', '/api/v2/fail', [RouterCallbacksTestThrower::class, 'fail']);

        $response = $router->handle($this->request('GET', '/api/v2/fail'));

        $this->assertSame(500, $response->code());
        $this->assertNotSame('', $response->body());
    }

    #[Test]
    public function an_error_in_a_view_is_rethrown_to_the_bootstrap_exception_handler(): void
    {
        $this->setIsView(true);
        $exception = new RuntimeException('page failed');

        try {
            RouterCallbacks::onError($this->router(), 'page failed', RuntimeException::class, $exception);
            $this->fail('a view error must be rethrown');
        } catch (RuntimeException $e) {
            $this->assertSame($exception, $e);
        }
    }

    #[Test]
    public function on_error_returns_true_for_an_api_error(): void
    {
        $router = $this->router();
        $router->respond('GET', '/api/v2/on-error', [RouterCallbacksTestThrower::class, 'callOnError']);

        $router->handle($this->request('GET', '/api/v2/on-error'));

        $this->assertTrue(RouterCallbacksTestThrower::$onErrorResult);
    }

    // ── helpers ────────────────────────────────────────────────────────────

    /**
     * A router with the app service and the setup calls of router.php.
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
     * The middleware of router.php plus one API route.
     */
    private function registerRoutes(Router $router): void
    {
        $router->respond(null, '*', [RouterCallbacks::class, 'applyCors']);
        $router->respond('OPTIONS', '*', [RouterCallbacks::class, 'answerPreflight']);
        $router->respond('GET', '/api/v2/ping', [RouterCallbacksTestApiController::class, 'ping']);
    }

    /**
     * @param array<string, string> $server
     */
    private function request(string $method, string $uri, array $server = []): Request
    {
        return new Request([], [], [], ['REQUEST_METHOD' => $method, 'REQUEST_URI' => $uri] + $server);
    }

    private function setIsView(bool $isView): void
    {
        (new ReflectionProperty(RouterCallbacks::class, 'isView'))->setValue(null, $isView);
    }
}

/**
 * An API controller: its action answers JSON with the request path.
 */
class RouterCallbacksTestApiController extends JaguaController
{
    public function ping(): void
    {
        $this->response->json(['pong' => $this->request->pathname()]);
    }
}

/**
 * A page controller: isView() is true.
 */
class RouterCallbacksTestViewController extends JaguaController
{
    protected bool $isView = true;

    public function show(): void
    {
        $this->response->body('page');
    }
}

/**
 * A page controller whose constructor fails, as one does when a validator or the database breaks.
 */
class RouterCallbacksTestBrokenViewController extends JaguaController
{
    protected bool $isView = true;

    /** @noinspection PhpMissingParentConstructorInspection */
    public function __construct()
    {
        throw new RuntimeException('constructor failed');
    }

    public function show(): void
    {
    }
}

/**
 * A class that is not a controller, with the static methods a route can name.
 */
class RouterCallbacksTestStatic
{
    public static function echoPath(Request $request, Response $response): string
    {
        return $request->pathname();
    }

    public static function answer(Request $request, Response $response): void
    {
        $response->body('static ' . $request->pathname());
    }

    public function instanceMethod(): void
    {
    }
}

/**
 * A route callback that throws the exception the test sets.
 */
class RouterCallbacksTestThrower
{
    public static ?Throwable $exception = null;

    public static mixed $onErrorResult = null;

    /**
     * @var class-string<Exception>
     */
    public static string $exceptionClass = RuntimeException::class;

    public static ?Throwable $thrown = null;

    /**
     * Calls onError() from inside a route, while the response is still open, and keeps what it returns.
     */
    public static function callOnError(Request $request, Response $response, mixed $service, mixed $app, Router $router): void
    {
        self::$onErrorResult = RouterCallbacks::onError($router, 'bad', ValidationError::class, new ValidationError('bad'));
    }

    /**
     * @throws Throwable
     */
    public static function fail(): void
    {
        throw self::$exception ?? new RuntimeException('no exception set');
    }

    /**
     * Passes the password route param to a lookup that throws, as a controller would.
     *
     * @throws Throwable
     */
    public static function failInsideTheRoute(Request $request): void
    {
        self::lookUp((string)$request->paramsNamed()->get('password'));
    }

    /**
     * @throws Throwable
     */
    private static function lookUp(string $password): void
    {
        self::$thrown = new (self::$exceptionClass)('no record for ' . strlen($password) . ' characters');

        throw self::$thrown;
    }
}
