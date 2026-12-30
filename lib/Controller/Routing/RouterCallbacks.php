<?php

namespace Controller\Routing;

use Controller\Abstracts\JaguaController;
use Controller\API\Commons\Exceptions\AuthenticationError;
use Controller\API\Commons\Exceptions\AuthorizationError;
use Controller\API\Commons\Exceptions\ConflictError;
use Controller\API\Commons\Exceptions\NotFoundException;
use Controller\API\Commons\Exceptions\UnprocessableException;
use Controller\API\Commons\Exceptions\ValidationError;
use Controller\Cors\CorsHandler;
use DomainException;
use InvalidArgumentException;
use Matecat\Jagua\Exceptions\InvalidCallableException;
use Matecat\Jagua\Exceptions\LockedResponseException;
use Matecat\Jagua\Request;
use Matecat\Jagua\Response;
use Matecat\Jagua\Router;
use Matecat\Locales\InvalidLanguageException;
use Model\Exceptions\AuthorizationError as ModelAuthorizationError;
use Model\Exceptions\NotFoundException as ModelNotFoundException;
use Model\Exceptions\ValidationError as ModelValidationError;
use PDOException;
use Swaggest\JsonSchema\Exception as JsonSchemaException;
use Swaggest\JsonSchema\InvalidValue;
use ReflectionClass;
use Throwable;
use UnexpectedValueException;
use Utils\Logger\LoggerFactory;
use Utils\Registry\AppConfig;
use Utils\Validator\JSONSchema\Errors\JSONValidatorException;
use Utils\Validator\JSONSchema\Errors\JsonValidatorGenericException;
use View\API\Commons\Error;

/**
 * Every callback that router.php hands to Jagua, as public static methods.
 *
 * Jagua can store a route in its route cache only when the callback names a class and a method, such as
 * [RouterCallbacks::class, 'applyCors']: a closure cannot be written to the cache file. So router.php
 * registers no closure, and the routes stay plain [Controller::class, 'method'] pairs.
 *
 * Example: route('/api/v2/ping', 'GET', [PingController::class, 'ping']) registers that pair as it is.
 * When a request hits the route, Jagua calls {@see buildControllerOrRunMiddleware()}, which builds the
 * PingController and runs its ping() action.
 */
final class RouterCallbacks
{
    /**
     * The HTTP code that onError() answers for each exception class.
     *
     * The match is on the exact class: a subclass is not listed, so it takes the fallback code.
     * Example: a ValidationError answers 400, while UnknownPropertyException, a DomainException subclass,
     * answers its own code or 500.
     */
    private const array API_ERROR_CODES = [
        JsonSchemaException::class           => 400,
        JSONValidatorException::class        => 400,
        JsonValidatorGenericException::class => 400,
        ValidationError::class               => 400,
        InvalidLanguageException::class      => 400,
        InvalidValue::class                  => 400,
        InvalidArgumentException::class      => 400,
        DomainException::class               => 400,
        UnexpectedValueException::class      => 400,
        ModelValidationError::class          => 400,
        AuthenticationError::class           => 401,
        AuthorizationError::class            => 403,
        ModelAuthorizationError::class       => 403,
        NotFoundException::class             => 404,
        ModelNotFoundException::class        => 404,
        ConflictError::class                 => 409,
        UnprocessableException::class        => 422,
    ];

    /**
     * The codes whose errors onError() also logs with the request path, and the text before the path.
     */
    private const array LOGGED_URI_ERRORS = [
        404 => 'Record Not found error for URI: ',
        409 => 'Conflict error for URI: ',
    ];

    /**
     * The route parameters whose value the log must not show, by name: a job password, an API key, a token.
     * Example: [:password], [:job_password], [:user_api_key], [:project_access_token].
     */
    private const string SECRET_PARAM_NAME = '/pass|key|token|secret/i';

    /**
     * Whether the controller that runs the request renders a page (true) or answers JSON (false).
     *
     * {@see buildControllerOrRunMiddleware()} sets it from the controller it builds; the error handlers read
     * it to choose between the HTML error page and a JSON error. It stays false when no controller ran,
     * such as a 404.
     */
    private static bool $isView = false;

    public static function isView(): bool
    {
        return self::$isView;
    }

    /**
     * Clears what the previous request left, so that each request starts as an API request with no view.
     *
     * router.php calls it before dispatch(). Under mod_php and PHP-FPM every request already starts with fresh
     * static properties; a server that keeps the app in memory between requests (a worker mode) does not.
     * Example: without it, a 404 page leaves the flag true there, and the next unknown API path gets the HTML
     * 404 page in place of the JSON error.
     */
    public static function resetRequestState(): void
    {
        self::$isView = false;
    }

    /**
     * The lazy callback factory: Jagua calls it when a route with a [class, method] callback runs.
     *
     * A controller is built with the request, the response, the service provider and the app, then runs
     * the action through JaguaController::respond(), which validates the request first. Any other class
     * must name a public static method, which gets the callback args as they are and runs with no
     * controller and no validation. That branch exists for the middleware: router.php registers
     * [RouterCallbacks::class, 'applyCors'] (CORS headers on every response) and
     * [RouterCallbacks::class, 'answerPreflight'] (the 204 answer to an OPTIONS preflight) on the "*" path.
     * Once a factory is set, Jagua sends every [class, method] callback here, middleware included, so
     * without that branch the middleware would never run.
     *
     * @param string       $class  The class of the route callback, e.g. "Controller\API\V2\PingController"
     * @param string       $method The method of the route callback, e.g. "ping"
     * @param array<mixed> $args   The callback args: $request, $response, $service, $app, $router
     *
     * @return mixed What a static method returns; null for a controller
     * @throws InvalidCallableException When a class that is not a controller has no such public static method
     * @throws Throwable What the controller or the method throws
     */
    public static function buildControllerOrRunMiddleware(string $class, string $method, array $args): mixed
    {
        if (is_subclass_of($class, JaguaController::class)) {
            // The error handlers read it to answer an HTML page or a JSON error. Set from the class default
            // first, so that a page whose constructor throws still gets the HTML error page
            self::$isView = (new ReflectionClass($class))->getDefaultProperties()['isView'] === true;
            // The fifth arg, the router, is one more than the constructor takes: PHP drops it
            // args: [$request, $response, $service, $app, $router]
            $controller = new $class(...$args);
            self::$isView = $controller->isView();
            $controller->respond($method);

            return null;
        }

        // Not a controller: the middleware of router.php, such as applyCors() for the CORS headers and
        // answerPreflight() for the OPTIONS preflight. Jagua sends them here because they are
        // [class, method] arrays, and a factory, once set, receives every array callback. They are
        // plain public static methods with no validation, so call them with the callback args as they are.
        // An instance method, or a class that forgot to extend JaguaController, has no such static
        // method and is refused here, before it can run without validation.
        $callback = [$class, $method];
        if (!is_callable($callback)) {
            throw new InvalidCallableException("lazy callback $class::$method (not a public static method)");
        }

        return $callback(...$args);
    }

    /**
     * Middleware for every request, registered on the "*" path: it sets the CORS headers.
     *
     * A normal GET or POST response needs them too, or the browser does not let the shard page read it.
     * CORS serves the AJAX domain sharding: the page comes from AppConfig::$HTTPHOST and its XHR calls go to
     * the shard hosts ({i}.ajax.<host>), another origin. The handler allows only that one origin, never a
     * wildcard or a sibling subdomain (CWE-942), and reads it from the config so it fits any install domain.
     */
    public static function applyCors(Request $request, Response $response): void
    {
        (new CorsHandler(
            AppConfig::$HTTPHOST,
            AppConfig::$ENABLE_MULTI_DOMAIN_API
        ))->apply($request, $response);
    }

    /**
     * Middleware for OPTIONS requests, registered on the "*" path: it answers the CORS preflight with 204.
     *
     * No controller declares OPTIONS. Jagua sends no 405 to an OPTIONS request whose path a route matches: it
     * sets the Allow header and leaves the response to this middleware. Together with {@see applyCors()} a
     * preflight gets the 204 and the Access-Control-Allow-* headers. A preflight for a path that no route
     * matches still gets the 404 of {@see onHttpError()}.
     *
     * @throws LockedResponseException When the response is already locked; not thrown, nothing locks it before
     */
    public static function answerPreflight(Request $request, Response $response): void
    {
        $response->code(204);
    }

    /**
     * The HTTP error handler: it answers a 404, when no route matched the request.
     *
     * A page gets the HTML 404: the handler throws, Jagua hands what it throws to {@see onError()}, and that
     * rethrows it to the Bootstrap exception handler, which renders the page. An API path gets a JSON 404.
     * No controller ran, so the path decides: anything outside /api/ is a page.
     *
     * Example: GET /missing-page renders the 404 page; GET /api/v2/missing answers {"errors": [...]} with 404.
     *
     * @throws NotFoundException For a page, so that the Bootstrap exception handler renders the 404 page
     * @throws InvalidArgumentException From Response::json(); not thrown, no JSON-P prefix is given
     * @throws LockedResponseException When the response is already locked; not thrown, no route ran before
     */
    public static function onHttpError(int $code, Router $router): void
    {
        if ($code !== 404) {
            return;
        }

        if (self::$isView || !JaguaController::isApiPath($router->request()->pathname())) {
            self::$isView = true;
            throw new NotFoundException('Not found.');
        }

        $router->response()->code(404);
        $router->response()->json((new Error(new NotFoundException('Not found.')))->render());
    }

    /**
     * The error handler: it turns an exception into a JSON error with its HTTP code.
     *
     * For a page it rethrows the exception, so that the Bootstrap exception handler renders the error page.
     * For an API request it answers and returns true: Jagua counts the exception as handled only then.
     * With any other value the exception would leave dispatch() after the JSON was sent, and the Bootstrap
     * exception handler would answer a second time.
     *
     * Example: a ValidationError answers 400, an AuthenticationError 401, a PDOException 503 with no body.
     *
     * @return true The exception is handled
     * @throws Throwable The exception itself, for a page
     */
    public static function onError(Router $router, string $err_msg, string $err_type, Throwable $exception): bool
    {
        if (self::$isView) {
            throw $exception;
        }

        $router->response()->noCache();
        $logger = LoggerFactory::getLogger('exception_handler', 'fatal_errors.txt');

        if ($exception::class === PDOException::class) {
            $router->response()->code(503);
            $logger->debug((new Error($exception))->render(true));

            return true;
        }

        $code = self::API_ERROR_CODES[$exception::class] ?? null;

        if ($code === null) {
            $router->response()->code(self::fallbackCode($exception));
            $logger->debug((new Error($exception))->render(true));
            $router->response()->json(new Error($exception));

            return true;
        }

        if (isset(self::LOGGED_URI_ERRORS[$code])) {
            $logger->debug(self::LOGGED_URI_ERRORS[$code] . self::pathForLog($router));
            $logger->debug((new Error($exception))->render(true));
        }

        $router->response()->code($code);
        $router->response()->json((new Error($exception))->render());

        return true;
    }

    /**
     * The request path for the log: the query string is left out, and the value of each secret route parameter
     * becomes "***", also when it is only part of a segment.
     *
     * Example: GET /api/v2/jobs/12/a1b2c3d4?x=1, matched on /api/v2/jobs/[:id_job]/[:password], gives
     * "/api/v2/jobs/12/***"; GET /api/v2/user/k3y-s3cret, matched on
     * /api/v2/user/[a:user_api_key]-[a:user_api_secret], gives "/api/v2/user/***-***".
     */
    private static function pathForLog(Router $router): string
    {
        $request = $router->request();
        $masks   = [];
        foreach ($request->paramsNamed()->all() as $name => $value) {
            // The router sets every named param as a string, URL-decoded
            if (is_string($value) && preg_match(self::SECRET_PARAM_NAME, (string)$name)) {
                $masks[$value] = '***';
            }
        }

        $segments = explode('/', $request->pathname());
        foreach ($segments as $i => $segment) {
            // strtr() replaces the longest value first, so a secret that starts with another one is masked whole
            $decoded = rawurldecode($segment);
            $masked  = strtr($decoded, $masks);
            if ($masked !== $decoded) {
                $segments[$i] = $masked;
            }
        }

        return implode('/', $segments);
    }

    /**
     * The HTTP code of an exception that API_ERROR_CODES does not list: its own code when it is an HTTP
     * error code, else 500.
     *
     * Example: an exception with code 429 answers 429; one with code 0 or 23000 answers 500.
     */
    private static function fallbackCode(Throwable $exception): int
    {
        $code = $exception->getCode();

        return $code >= 400 && $code <= 511 ? $code : 500;
    }
}
