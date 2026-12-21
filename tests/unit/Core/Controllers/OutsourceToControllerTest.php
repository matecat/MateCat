<?php

namespace Matecat\Core\Controllers;

use ArrayObject;
use Controller\API\App\OutsourceToController;
use InvalidArgumentException;
use Klein\Request;
use Klein\Response;
use Matecat\TestHelpers\AbstractTest;
use Model\FeaturesBase\FeatureSet;
use Model\FeaturesBase\Hook\Event\Filter\OutsourceProviderEvent;
use Model\Users\UserStruct;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;
use ReflectionException;
use Utils\Logger\MatecatLogger;
use Utils\OutsourceTo\Translated;
use Utils\Registry\AppConfig;
use Utils\Session\ArraySessionStore;

/**
 * Testable subclass: empty constructor bypasses Klein DI wiring so properties
 * can be injected via reflection, and the external quote-service seam
 * (getOutsourceService) is overridden to avoid any live outbound HTTP call.
 */
class TestableOutsourceToController extends OutsourceToController
{
    public ?Translated $outsourceServiceStub = null;

    public function __construct()
    {
    }

    protected function getOutsourceService(bool $orderPage): Translated
    {
        /** @var Translated $stub */
        $stub = $this->outsourceServiceStub;

        return $stub;
    }
}

/**
 * Keeps the real getOutsourceService(), to see which provider the features leave.
 */
class ProviderOutsourceToController extends OutsourceToController
{
    public function __construct()
    {
    }

    public function provider(bool $orderPage = true): Translated
    {
        return $this->getOutsourceService($orderPage);
    }
}

/**
 * OutsourceToControllerTest (Wave 2, Medium slot).
 *
 * No DAO usage in this controller: no DB seeding is performed (DB-ID block
 * 9_982_000..9_982_999 reserved but unused — "none" seeded).
 *
 * outsource() builds `new Translated()` (lib/Utils/OutsourceTo/Translated.php)
 * and calls performQuote(), which reaches an external quote vendor over HTTP
 * with no test-env guard. To avoid any live network call, the controller was
 * given a protected `getOutsourceService(): Translated` seam (mirroring the
 * campaign's sanctioned external-service seam pattern); the Testable subclass
 * overrides it to return a PHPUnit stub configured with canned quote data.
 */
class OutsourceToControllerTest extends AbstractTest
{
    private const int BASE = 9_982_000;

    private ReflectionClass $reflector;
    private TestableOutsourceToController $controller;

    /** @var array<string, mixed> */
    private array $cookieBackup = [];

    /**
     * @throws ReflectionException
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->cookieBackup = $_COOKIE;
        $_COOKIE = [];

        $this->controller = new TestableOutsourceToController();
        $this->reflector  = new ReflectionClass(OutsourceToController::class);

        $this->setProp('request', new Request());
        $this->setProp('response', new Response());

        $user             = new UserStruct();
        $user->uid        = self::BASE + 1;
        $user->email      = 'ctrltest_' . self::BASE . '@example.org';
        $user->first_name = 'Outsource';
        $user->last_name  = 'Tester';
        $this->setProp('user', $user);
        $this->setProp('userIsLogged', true);

        $dbStub = $this->createStub(\Model\DataAccess\IDatabase::class);
        $this->setProp('logger', $this->createStub(MatecatLogger::class));
        $this->setProp('featureSet', new FeatureSet($dbStub));
        $this->setProp('database', obtainTestDatabase());
    }

    protected function tearDown(): void
    {
        $_COOKIE = $this->cookieBackup;

        parent::tearDown();
    }

    private function setProp(string $name, mixed $value): void
    {
        $p = $this->reflector->getProperty($name);
        $p->setValue($this->controller, $value);
    }

    /**
     * @param array<string, mixed> $params
     */
    private function setRequestParams(array $params): void
    {
        $serverParams = ['REQUEST_URI' => '/api/app/outsource', 'REQUEST_METHOD' => 'POST'];
        $this->setProp('request', new Request($params, [], [], $serverParams));
    }

    /**
     * @return array<string, mixed>
     * @throws ReflectionException
     */
    private function callValidateTheRequest(): array
    {
        $m = $this->reflector->getMethod('validateTheRequest');
        $m->setAccessible(true);

        /** @var array<string, mixed> $result */
        $result = $m->invoke($this->controller);

        return $result;
    }

    private function jobsParam(): array
    {
        return [
            0 => [
                'id'        => '5901',
                'jpassword' => '6decb661a182',
            ],
        ];
    }

    // ─── validateTheRequest: happy path ───

    /**
     * @throws ReflectionException
     */
    #[Test]
    public function validate_the_request_returns_expected_array_on_happy_path(): void
    {
        $this->setRequestParams([
            'pid'            => '5901',
            'ppassword'      => '6decb661a182',
            'currency'       => 'EUR',
            'timezone'       => 'Europe/Rome',
            'fixedDelivery'  => '1000',
            'typeOfService'  => 'premium',
            'jobs'           => $this->jobsParam(),
        ]);

        $result = $this->callValidateTheRequest();

        self::assertSame('5901', $result['pid']);
        self::assertSame('6decb661a182', $result['ppassword']);
        self::assertSame('EUR', $result['currency']);
        self::assertSame('Europe/Rome', $result['timezone']);
        self::assertSame('premium', $result['typeOfService']);
        self::assertIsArray($result['jobList']);
    }

    /**
     * @throws ReflectionException
     */
    #[Test]
    public function validate_the_request_defaults_type_of_service_to_professional_when_invalid(): void
    {
        $this->setRequestParams([
            'pid'           => '5901',
            'ppassword'     => '6decb661a182',
            'typeOfService' => 'bogus',
            'jobs'          => $this->jobsParam(),
        ]);

        $result = $this->callValidateTheRequest();

        self::assertSame('professional', $result['typeOfService']);
    }

    /**
     * @throws ReflectionException
     */
    #[Test]
    public function validate_the_request_falls_back_to_currency_cookie_when_param_empty(): void
    {
        $_COOKIE['matecat_currency'] = 'USD';

        $this->setRequestParams([
            'pid'       => '5901',
            'ppassword' => '6decb661a182',
            'jobs'      => $this->jobsParam(),
        ]);

        $result = $this->callValidateTheRequest();

        self::assertSame('USD', $result['currency']);
    }

    /**
     * @throws ReflectionException
     */
    #[Test]
    public function validate_the_request_falls_back_to_timezone_cookie_when_param_empty(): void
    {
        $_COOKIE['matecat_timezone'] = 'Europe/Rome';

        $this->setRequestParams([
            'pid'       => '5901',
            'ppassword' => '6decb661a182',
            'jobs'      => $this->jobsParam(),
        ]);

        $result = $this->callValidateTheRequest();

        self::assertSame('Europe/Rome', $result['timezone']);
    }

    // ─── validateTheRequest: throw branches ───

    /**
     * @throws ReflectionException
     */
    #[Test]
    public function validate_the_request_throws_when_pid_is_empty(): void
    {
        $this->setRequestParams([
            'ppassword' => '6decb661a182',
            'jobs'      => $this->jobsParam(),
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('No id project provided');

        $this->callValidateTheRequest();
    }

    /**
     * @throws ReflectionException
     */
    #[Test]
    public function validate_the_request_throws_when_ppassword_is_empty(): void
    {
        $this->setRequestParams([
            'pid'  => '5901',
            'jobs' => $this->jobsParam(),
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('No project password provided');

        $this->callValidateTheRequest();
    }

    /**
     * @throws ReflectionException
     */
    #[Test]
    public function validate_the_request_throws_when_job_list_is_empty(): void
    {
        $this->setRequestParams([
            'pid'       => '5901',
            'ppassword' => '6decb661a182',
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('No job list provided');

        $this->callValidateTheRequest();
    }

    // ─── outsource(): happy path via stubbed external service ───

    /**
     * @throws ReflectionException
     */
    #[Test]
    public function outsource_returns_json_with_quotes_and_return_urls(): void
    {
        $this->setRequestParams([
            'pid'           => '5901',
            'ppassword'     => '6decb661a182',
            'currency'      => 'EUR',
            'timezone'      => 'Europe/Rome',
            'fixedDelivery' => '0',
            'typeOfService' => 'premium',
            'jobs'          => $this->jobsParam(),
        ]);

        $stub = $this->createStub(Translated::class);
        $stub->method('setPid')->willReturnSelf();
        $stub->method('setPpassword')->willReturnSelf();
        $stub->method('setCurrency')->willReturnSelf();
        $stub->method('setTimezone')->willReturnSelf();
        $stub->method('setJobList')->willReturnSelf();
        $stub->method('setFixedDelivery')->willReturnSelf();
        $stub->method('setTypeOfService')->willReturnSelf();
        $stub->method('setUser')->willReturnSelf();
        $stub->method('setFeatures')->willReturnSelf();
        $stub->method('getQuotesResult')->willReturn([
            '5901-6decb661a182' => [
                'id'    => '5901-6decb661a182',
                'price' => '12.00',
            ],
        ]);
        $stub->method('getOutsourceLoginUrlOk')->willReturn('https://example.org/success');
        $stub->method('getOutsourceLoginUrlKo')->willReturn('https://example.org/failure');
        $stub->method('getOutsourceConfirmUrl')->willReturn(['https://example.org/confirm/5901/6decb661a182']);

        $this->controller->outsourceServiceStub = $stub;

        // outsource() calls Response::json(), which send()s the body to stdout and pollutes
        // the test-runner output. Swallow that echo; the body is still recorded on the
        // Response object, so the assertions below are unaffected.
        ob_start();
        try {
            $this->controller->outsource();
        } finally {
            ob_end_clean();
        }

        $response = $this->reflector->getProperty('response')->getValue($this->controller);
        self::assertInstanceOf(Response::class, $response);

        $body = json_decode($response->body(), true);

        self::assertSame(1, $body['code']);
        self::assertSame([], $body['errors']);
        self::assertSame(
            [['id' => '5901-6decb661a182', 'price' => '12.00']],
            $body['data']
        );
        self::assertSame('https://example.org/success', $body['return_url']['url_ok']);
        self::assertSame('https://example.org/failure', $body['return_url']['url_ko']);
        self::assertSame(
            ['https://example.org/confirm/5901/6decb661a182'],
            $body['return_url']['confirm_urls']
        );
        self::assertSame(AppConfig::$TRANSLATED_ORDER_URL, $body['return_url']['order_url']);
    }

    /**
     * @throws ReflectionException
     */
    #[Test]
    public function outsource_propagates_validation_exception_before_touching_outsource_service(): void
    {
        $this->setRequestParams([
            'ppassword' => '6decb661a182',
            'jobs'      => $this->jobsParam(),
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('No id project provided');

        $this->controller->outsource();
    }

    /**
     * @return array{0: ProviderOutsourceToController, 1: ArraySessionStore}
     * @throws ReflectionException
     */
    private function providerController(FeatureSet $featureSet): array
    {
        $controller = new ProviderOutsourceToController();
        $session = new ArraySessionStore();
        $this->reflector->getProperty('featureSet')->setValue($controller, $featureSet);
        $this->reflector->getProperty('sessionStore')->setValue($controller, $session);

        return [$controller, $session];
    }

    /**
     * @throws ReflectionException
     */
    #[Test]
    public function outsource_service_is_the_translated_provider_when_no_feature_replaces_it(): void
    {
        $featureSet = $this->createMock(FeatureSet::class);
        $featureSet->expects($this->once())->method('dispatch')->willReturnArgument(0);
        [$controller] = $this->providerController($featureSet);

        self::assertSame(Translated::class, $controller->provider()::class);
    }

    /**
     * @throws ReflectionException
     */
    #[Test]
    public function outsource_service_of_an_older_panel_is_the_translated_provider_whatever_the_features(): void
    {
        $featureSet = $this->createMock(FeatureSet::class);
        $featureSet->expects($this->never())->method('dispatch');
        [$controller] = $this->providerController($featureSet);

        self::assertSame(Translated::class, $controller->provider(false)::class);
    }

    /**
     * @throws ReflectionException
     */
    #[Test]
    public function outsource_service_is_the_provider_a_feature_sets_on_the_same_session(): void
    {
        $replacement = new Translated(new ArraySessionStore());
        $featureSet = $this->createMock(FeatureSet::class);
        [$controller, $session] = $this->providerController($featureSet);

        $featureSet->expects($this->once())->method('dispatch')->willReturnCallback(
            function (OutsourceProviderEvent $event) use ($replacement, $session): OutsourceProviderEvent {
                self::assertSame($session, $event->getSession());
                $event->setFilterable($replacement);

                return $event;
            }
        );

        self::assertSame($replacement, $controller->provider());
    }

    /**
     * The answer of outsource() for a provider that gives these quotes
     *
     * @param array<string, mixed> $params
     * @param array<int|string, mixed> $quotes
     *
     * @return array<string, mixed>
     * @throws ReflectionException
     */
    private function outsourceAnswer(array $params, array $quotes): array
    {
        $this->setRequestParams($params + [
            'pid'           => '5901',
            'ppassword'     => '6decb661a182',
            'currency'      => 'EUR',
            'timezone'      => 'Europe/Rome',
            'fixedDelivery' => '0',
            'typeOfService' => 'premium',
            'jobs'          => $this->jobsParam(),
        ]);

        $stub = $this->createStub(Translated::class);
        foreach (['setPid', 'setPpassword', 'setCurrency', 'setTimezone', 'setJobList', 'setFixedDelivery', 'setTypeOfService', 'setUser', 'setFeatures'] as $setter) {
            $stub->method($setter)->willReturnSelf();
        }
        $stub->method('getQuotesResult')->willReturn($quotes);
        $stub->method('getOutsourceConfirmUrl')->willReturn([]);
        $this->controller->outsourceServiceStub = $stub;

        ob_start();
        try {
            $this->controller->outsource();
        } finally {
            ob_end_clean();
        }

        return json_decode($this->reflector->getProperty('response')->getValue($this->controller)->body(), true);
    }

    /**
     * A quote of a provider that gives keys, as a cart item: an ArrayObject
     *
     * @return ArrayObject<string, string>
     */
    private static function keyedQuote(): ArrayObject
    {
        return new ArrayObject([
            'id' => '5901-6decb661a182-0',
            'quote_pid' => '9001',
            'quote_k' => 'key-of-9001',
            'r_quote_pid' => '9002',
            'r_quote_k' => 'key-of-9002',
        ]);
    }

    /**
     * @throws ReflectionException
     */
    #[Test]
    public function validate_the_request_reads_whether_the_panel_opens_the_order_page(): void
    {
        $this->setRequestParams(['pid' => '5901', 'ppassword' => '6decb661a182', 'jobs' => $this->jobsParam()]);
        self::assertFalse($this->callValidateTheRequest()['orderPage']);

        $this->setRequestParams(['pid' => '5901', 'ppassword' => '6decb661a182', 'jobs' => $this->jobsParam(), 'orderPage' => '1']);
        self::assertTrue($this->callValidateTheRequest()['orderPage']);
    }

    /**
     * @throws ReflectionException
     */
    #[Test]
    public function outsource_gives_the_keys_of_the_quotes_to_a_panel_that_opens_the_order_page(): void
    {
        // the provider keys its quotes by chunk: the panel reads a list
        $quote = $this->outsourceAnswer(['orderPage' => '1'], ['5901-6decb661a182' => [self::keyedQuote()]])['data'][0][0];

        self::assertSame('9001', $quote['quote_pid']);
        self::assertSame('key-of-9001', $quote['quote_k']);
        self::assertSame('key-of-9002', $quote['r_quote_k']);
    }

    /**
     * An older panel, still open in a tab, would send the keys through the form of before and the analytics event
     *
     * @throws ReflectionException
     */
    #[Test]
    public function outsource_keeps_the_keys_of_the_quotes_from_an_older_panel(): void
    {
        $data = $this->outsourceAnswer([], [[self::keyedQuote()], ['id' => '5902-x', 'quote_k' => 'key-of-a-plain-quote']])['data'];

        self::assertSame('9001', $data[0][0]['quote_pid']);
        self::assertSame('9002', $data[0][0]['r_quote_pid']);
        self::assertArrayNotHasKey('quote_k', $data[0][0]);
        self::assertArrayNotHasKey('r_quote_k', $data[0][0]);
        self::assertSame(['id' => '5902-x'], $data[1]);
    }
}
