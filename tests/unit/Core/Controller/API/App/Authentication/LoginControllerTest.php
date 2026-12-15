<?php

declare(strict_types=1);

namespace Matecat\Core\Controller\API\App\Authentication;

use Controller\Abstracts\KleinController;
use Controller\API\App\Authentication\LoginController;
use Controller\Exceptions\MissingDatabaseException;
use Controller\Services\RateLimiterService;
use Klein\Request;
use Klein\Response;
use Matecat\TestHelpers\AbstractTest;
use Matecat\TestHelpers\ControllerSeedFragments;
use Model\DataAccess\IDatabase;
use Model\Users\UserDao;
use Model\Users\UserStruct;
use Monolog\Level;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use ReflectionClass;
use Utils\ActiveMQ\SocketRooms;
use Utils\Logger\MatecatLogger;
use Utils\Registry\AppConfig;
use Utils\Session\ArraySessionStore;
use Utils\Tools\SimpleJWT;
use Utils\Tools\Utils;

class TestableLoginController extends LoginController
{
    public ?UserDao $mockUserDao = null;
    private ?RateLimiterService $injectedRateLimiter = null;
    public bool $logoutCalled = false;
    /** @var list<array{0: mixed, 1: mixed}> the level and message of every log call */
    public array $logged = [];

    public function __construct()
    {
    }

    public function initWith(
        Request             $request,
        Response            $response,
        ?RateLimiterService $rateLimiter = null,
    ): void {
        $ref = new ReflectionClass(KleinController::class);
        $ref->getProperty('request')->setValue($this, $request);
        $ref->getProperty('response')->setValue($this, $response);
        $ref->getProperty('logger')->setValue($this, $this->createRecordingLogger());

        $this->injectedRateLimiter = $rateLimiter;
        $this->socketJobMatchLimiter = $rateLimiter;
    }

    public function checkAndIncrementRateLimit(Response $response, string $identifier, string $route, int $maxRetries = 10, ?RateLimiterService $limiterService = null, int $weight = 1): ?Response
    {
        return parent::checkAndIncrementRateLimit($response, $identifier, $route, $maxRetries, $limiterService ?? $this->injectedRateLimiter);
    }

    protected function createUserDao(): UserDao
    {
        return $this->mockUserDao ?? parent::createUserDao();
    }

    public function logout(): void
    {
        $this->logoutCalled = true;
    }

    /**
     * Stand in for identifyUser(), which the double's empty constructor skips. Both properties are
     * set on every call, including the not-authenticated one: they are declared without defaults, so
     * reading either before identifyUser() has run is an Error rather than a falsy value. Production
     * cannot reach that state — KleinController's constructor always runs identifyUser() — so the
     * harness has to supply what production guarantees instead of leaving it to a lucky short-circuit.
     */
    public function markAuthenticated(bool $logged, ?int $uid = null): void
    {
        $user      = new UserStruct();
        $user->uid = $uid;

        $ref = new ReflectionClass(KleinController::class);
        $ref->getProperty('user')->setValue($this, $user);
        $ref->getProperty('userIsLogged')->setValue($this, $logged);
    }

    public function getResponse(): Response
    {
        return (new ReflectionClass(KleinController::class))->getProperty('response')->getValue($this);
    }

    private function createRecordingLogger(): MatecatLogger
    {
        $logged = &$this->logged;

        return (new class ($logged) extends MatecatLogger {
            /** @param list<array{0: mixed, 1: mixed}> $logged */
            public function __construct(private array &$logged)
            {
            }

            public function log(mixed $level, mixed $message, array $context = []): void
            {
                $this->logged[] = [$level, $message];
            }
        });
    }
}

class LoginControllerTest extends AbstractTest
{
    use ControllerSeedFragments;

    /** Reserved ID block for the socket-room tests (Playbook §4). */
    private const int BASE = 9_075_000;
    private TestableLoginController $controller;
    private Request|MockObject $request;
    private Response $response;
    private RateLimiterService $rateLimiter;
    private ArraySessionStore $sessionStore;

    protected function setUp(): void
    {
        parent::setUp();

        $this->request = $this->createStub(Request::class);
        $this->response = new Response();
        $this->rateLimiter = $this->createStub(RateLimiterService::class);

        $this->controller = new TestableLoginController();
        $this->controller->initWith($this->request, $this->response, $this->rateLimiter);

        // The double skips the constructor that builds the store. Per test case, so the login_csrf a
        // test issues cannot be seen by the next one — which is the whole point of the 403 test below.
        $this->sessionStore = $this->injectSessionStore($this->controller);
    }

    // ─── directLogout ────────────────────────────────────────────────

    #[Test]
    public function directLogout_calls_logout_and_returns_200(): void
    {
        $this->controller->directLogout();

        $this->assertTrue($this->controller->logoutCalled);
        $this->assertSame(200, $this->controller->getResponse()->code());
    }

    // ─── login (rate limiting) ───────────────────────────────────────

    #[Test]
    public function login_returns_rate_limit_on_email(): void
    {
        $rateLimitedResponse = new Response();
        $rateLimitedResponse->code(429);

        $this->rateLimiter->method('checkAndIncrement')
            ->willReturn($rateLimitedResponse);

        $this->request->method('params')->willReturn(['email' => 'test@example.com', 'password' => 'pass']);

        $this->controller->login();

        $this->assertSame(429, $this->controller->getResponse()->code());
    }

    #[Test]
    public function login_returns_rate_limit_on_ip(): void
    {
        $rateLimitedResponse = new Response();
        $rateLimitedResponse->code(429);

        $this->rateLimiter->method('checkAndIncrement')
            ->willReturnOnConsecutiveCalls(null, $rateLimitedResponse);

        $this->request->method('params')->willReturn(['email' => 'test@example.com', 'password' => 'pass']);

        $this->controller->login();

        $this->assertSame(429, $this->controller->getResponse()->code());
    }

    // ─── login (XSRF token) ─────────────────────────────────────────

    #[Test]
    public function login_returns_403_when_xsrf_token_missing(): void
    {
        $this->rateLimiter->method('checkAndIncrement')->willReturn(null);

        $headers = $this->createStub(\Klein\DataCollection\HeaderDataCollection::class);
        $headers->method('get')->willReturn(null);

        $this->request->method('params')->willReturn(['email' => 'test@example.com', 'password' => 'pass']);
        $this->request->method('headers')->willReturn($headers);

        $this->controller->login();

        $this->assertSame(403, $this->controller->getResponse()->code());
    }

    #[Test]
    public function login_returns_403_when_xsrf_token_invalid(): void
    {
        $this->rateLimiter->method('checkAndIncrement')->willReturn(null);

        $headers = $this->createStub(\Klein\DataCollection\HeaderDataCollection::class);
        $headers->method('get')->willReturn('invalid-jwt-token');

        $this->request->method('params')->willReturn(['email' => 'test@example.com', 'password' => 'pass']);
        $this->request->method('headers')->willReturn($headers);

        $this->controller->login();

        $this->assertSame(403, $this->controller->getResponse()->code());
    }

    #[Test]
    public function login_returns_403_when_xsrf_token_not_bound_to_session(): void
    {
        $this->rateLimiter->method('checkAndIncrement')->willReturn(null);

        // validly-signed token that was never issued to THIS session (attacker-supplied)
        $jwt = new SimpleJWT(
            ['csrf' => Utils::uuid4()],
            AppConfig::MATECAT_USER_AGENT . AppConfig::$BUILD_NUMBER,
            AppConfig::$AUTHSECRET,
            60
        );

        $headers = $this->createStub(\Klein\DataCollection\HeaderDataCollection::class);
        $headers->method('get')->willReturn($jwt->jsonSerialize());

        $this->request->method('params')->willReturn(['email' => 'test@example.com', 'password' => 'pass']);
        $this->request->method('headers')->willReturn($headers);

        // The store starts empty, so no login_csrf was ever issued to this session.

        $this->controller->login();

        $this->assertSame(403, $this->controller->getResponse()->code());
    }

    // ─── login (user lookup) ─────────────────────────────────────────

    #[Test]
    public function login_returns_404_when_user_not_found(): void
    {
        $this->rateLimiter->method('checkAndIncrement')->willReturn(null);

        $csrf = Utils::uuid4();
        $jwt = new SimpleJWT(
            ['csrf' => $csrf],
            AppConfig::MATECAT_USER_AGENT . AppConfig::$BUILD_NUMBER,
            AppConfig::$AUTHSECRET,
            60
        );
        $this->sessionStore->set('login_csrf', $csrf);

        $headers = $this->createStub(\Klein\DataCollection\HeaderDataCollection::class);
        $headers->method('get')->willReturn($jwt->jsonSerialize());

        $this->request->method('params')->willReturn(['email' => 'nonexistent@example.com', 'password' => 'pass']);
        $this->request->method('headers')->willReturn($headers);

        $dao = $this->createStub(UserDao::class);
        $dao->method('getByEmail')->willReturn(null);
        $this->controller->mockUserDao = $dao;

        $this->controller->login();

        $this->assertSame(404, $this->controller->getResponse()->code());
    }

    #[Test]
    public function login_accepts_a_password_containing_html_special_characters(): void
    {
        $this->rateLimiter->method('checkAndIncrement')->willReturn(null);

        $csrf = Utils::uuid4();
        $jwt = new SimpleJWT(
            ['csrf' => $csrf],
            AppConfig::MATECAT_USER_AGENT . AppConfig::$BUILD_NUMBER,
            AppConfig::$AUTHSECRET,
            60
        );
        $this->sessionStore->set('login_csrf', $csrf);

        $headers = $this->createStub(\Klein\DataCollection\HeaderDataCollection::class);
        $headers->method('get')->willReturn($jwt->jsonSerialize());

        $this->request->method('params')->willReturn([
            'email' => 'test@example.com',
            'password' => 'Valid&Pass<word>1',
        ]);
        $this->request->method('headers')->willReturn($headers);

        $user = new UserStruct();
        $user->uid = 1;
        $user->email = 'test@example.com';
        $user->salt = 'test-salt';
        // Hashed from the raw password, which is what the signup and reset paths now store.
        $user->pass = Utils::encryptPass('Valid&Pass<word>1', 'test-salt');
        $user->email_confirmed_at = date('Y-m-d H:i:s');

        $dao = $this->createStub(UserDao::class);
        $dao->method('getByEmail')->willReturn($user);
        $this->controller->mockUserDao = $dao;

        try {
            $this->controller->login();
        } catch (MissingDatabaseException) {
            // The rejection branch sets 404 and returns without ever touching the database, so
            // reaching the database dependency is itself proof that the password matched. Driving the
            // rest of the authenticated branch would need cookie emission and a live schema, which is
            // not what this test is about.
            $this->addToAssertionCount(1);
        }

        // This is the pairing that has to hold: whatever the write paths hash, this path must compare
        // byte for byte. A 404 here means login altered the submitted password and no longer agrees
        // with how it was stored.
        $this->assertNotSame(404, $this->controller->getResponse()->code());
    }

    #[Test]
    public function login_returns_404_when_password_wrong(): void
    {
        $this->rateLimiter->method('checkAndIncrement')->willReturn(null);

        $csrf = Utils::uuid4();
        $jwt = new SimpleJWT(
            ['csrf' => $csrf],
            AppConfig::MATECAT_USER_AGENT . AppConfig::$BUILD_NUMBER,
            AppConfig::$AUTHSECRET,
            60
        );
        $this->sessionStore->set('login_csrf', $csrf);

        $headers = $this->createStub(\Klein\DataCollection\HeaderDataCollection::class);
        $headers->method('get')->willReturn($jwt->jsonSerialize());

        $this->request->method('params')->willReturn(['email' => 'test@example.com', 'password' => 'wrong']);
        $this->request->method('headers')->willReturn($headers);

        $user = new UserStruct();
        $user->uid = 1;
        $user->email = 'test@example.com';
        $user->salt = 'test-salt';
        $user->pass = Utils::encryptPass('correct-password', 'test-salt');
        $user->email_confirmed_at = date('Y-m-d H:i:s');

        $dao = $this->createStub(UserDao::class);
        $dao->method('getByEmail')->willReturn($user);
        $this->controller->mockUserDao = $dao;

        $this->controller->login();

        $this->assertSame(404, $this->controller->getResponse()->code());
    }

    // ─── token ───────────────────────────────────────────────────────

    #[Test]
    public function token_returns_200_with_xsrf_header(): void
    {
        $this->controller->token();

        $this->assertSame(200, $this->controller->getResponse()->code());
        $this->assertNotNull($this->controller->getResponse()->headers()->get(AppConfig::$XSRF_TOKEN));
        $this->assertArrayHasKey('login_csrf', $this->sessionStore->all());
    }

    // ─── socketToken ─────────────────────────────────────────────────

    #[Test]
    public function socketToken_returns_406_when_the_request_is_not_authenticated(): void
    {
        $this->controller->markAuthenticated(false);

        $this->controller->socketToken();

        $this->assertSame(406, $this->controller->getResponse()->code());
    }

    /**
     * The revocation case, and the reason this route gained a login gate. The session still carries
     * the uid setUserSession() stamped, because authenticate() never removes it when the ring
     * refuses the cookie — so on the session alone this request is indistinguishable from a live
     * one, and used to be answered with a signed token naming the revoked account.
     */
    #[Test]
    public function socketToken_refuses_a_session_whose_login_token_is_no_longer_in_the_ring(): void
    {
        $this->sessionStore->set('uid', 42);
        $this->controller->markAuthenticated(false);

        $this->controller->socketToken();

        $this->assertSame(406, $this->controller->getResponse()->code());
        $this->assertNull($this->controller->getResponse()->headers()->get(AppConfig::$XSRF_TOKEN));
    }

    /**
     * An api-key caller is authenticated but has no session: authenticate() answers it before
     * setUserSession() is reached. It was refused before this gate existed and must still be — this
     * route belongs to the session-backed UI, not to the stateless API.
     */
    #[Test]
    public function socketToken_refuses_an_authenticated_caller_that_has_no_session_uid(): void
    {
        $this->controller->markAuthenticated(true, 42);

        $this->controller->socketToken();

        $this->assertSame(406, $this->controller->getResponse()->code());
    }

    #[Test]
    public function socketToken_returns_200_with_a_token_naming_the_ring_authenticated_uid(): void
    {
        // `uid` is what setUserSession() writes to mark a session authenticated; the UserStruct this
        // used to seed was deleted from the session for carrying the password hash.
        $this->sessionStore->set('uid', 42);
        $this->controller->markAuthenticated(true, 42);

        $this->controller->socketToken();

        $this->assertSame(200, $this->controller->getResponse()->code());

        $token = $this->controller->getResponse()->headers()->get(AppConfig::$XSRF_TOKEN);
        $this->assertIsString($token);

        // The identity actually shipped, not merely that something was shipped: the uid is read from
        // the ring-proven user, so a token can never name an account this request did not prove.
        $jwt = SimpleJWT::getValidatedInstanceFromString($token, AppConfig::$AUTHSECRET);
        $this->assertSame(42, $jwt['uid']);
    }

    // ─── socketToken: job rooms ──────────────────────────────────────

    /**
     * Seeds a job with a translate password and a review password, and points the controller at the
     * test database with the given handshake headers.
     *
     * @return array{0: int, 1: int} the job id and the project id
     */
    private function seedJobAndSendHeaders(?string $idJob, ?string $password): array
    {
        $owner = $this->ownerEmail(self::BASE);
        $this->cleanFragments(self::BASE);
        $this->seedProject(self::BASE, $owner);
        $this->seedJob(self::BASE, $owner, 'jobpw');
        $this->seedQaModel(self::BASE);
        $this->seedChunkReview(self::BASE, 'jobpw', 'revpw');

        $server = [];
        if ($idJob !== null) {
            $server['HTTP_X_JOB_ID'] = $idJob;
        }
        if ($password !== null) {
            $server['HTTP_X_JOB_PASSWORD'] = $password;
        }
        $this->controller->initWith(new Request([], [], [], $server), $this->response, $this->rateLimiter);
        (new ReflectionClass(KleinController::class))->getProperty('database')->setValue($this->controller, obtainTestDatabase());

        $this->sessionStore->set('uid', 42);
        $this->controller->markAuthenticated(true, 42);

        return [$this->jobId(self::BASE), $this->projectId(self::BASE)];
    }

    /**
     * @return array<string, mixed>
     */
    private function mintedClaims(): array
    {
        $this->controller->socketToken();
        $this->assertSame(200, $this->controller->getResponse()->code(), 'A token is always minted for a logged user');

        $token = $this->controller->getResponse()->headers()->get(AppConfig::$XSRF_TOKEN);
        $this->assertIsString($token);

        return SimpleJWT::getValidatedInstanceFromString($token, AppConfig::$AUTHSECRET)->getPayload();
    }

    #[Test]
    public function socketToken_names_the_rooms_of_the_job_proven_by_its_translate_password(): void
    {
        [$idJob, $idProject] = $this->seedJobAndSendHeaders((string)$this->jobId(self::BASE), 'jobpw');

        $before = (int)floor(microtime(true) * 1000);
        try {
            $claims = $this->mintedClaims();
        } finally {
            $this->cleanFragments(self::BASE);
        }
        $after = (int)floor(microtime(true) * 1000);

        // To the millisecond: node drops the rooms of a token issued before the room's last revocation.
        $this->assertIsInt($claims['room_issued_at']);
        $this->assertGreaterThanOrEqual($before, $claims['room_issued_at']);
        $this->assertLessThanOrEqual($after, $claims['room_issued_at']);
        $this->assertSame($idJob, $claims['id_job']);
        $this->assertSame($idProject, $claims['id_project']);
        $this->assertSame([], $this->controller->logged);
        $this->assertSame(SocketRooms::job($idJob), $claims['room']);
        $this->assertArrayNotHasKey('chunk_room', $claims);
    }

    /**
     * A reviewer opens the job with the review password: it proves the same job, so the tab joins
     * the same room as the translator's, and the room never carries either password.
     */
    #[Test]
    public function socketToken_names_the_rooms_of_the_job_proven_by_its_review_password(): void
    {
        [$idJob] = $this->seedJobAndSendHeaders((string)$this->jobId(self::BASE), 'revpw');

        try {
            $claims = $this->mintedClaims();
        } finally {
            $this->cleanFragments(self::BASE);
        }

        $this->assertSame($idJob, $claims['id_job']);
        $this->assertSame(SocketRooms::job($idJob), $claims['room']);
        $this->assertArrayNotHasKey('chunk_room', $claims);
        $this->assertStringNotContainsString('revpw', json_encode($claims));
        $this->assertStringNotContainsString('jobpw', json_encode($claims));
    }

    /**
     * A wrong or rotated password still gets a token, without rooms: an error here would send the
     * editor into its two-second retry loop and cost it its logout and global messages.
     */
    #[Test]
    public function socketToken_names_no_job_rooms_when_the_password_does_not_match(): void
    {
        $this->seedJobAndSendHeaders((string)$this->jobId(self::BASE), 'wrong');

        try {
            $claims = $this->mintedClaims();
        } finally {
            $this->cleanFragments(self::BASE);
        }

        $this->assertSame(42, $claims['uid']);
        $this->assertArrayNotHasKey('id_job', $claims);
        $this->assertArrayNotHasKey('room', $claims);
        $this->assertArrayNotHasKey('room_issued_at', $claims);
        // The mismatch is logged, once: it is the trace of a rotated password or a split job.
        $this->assertCount(1, $this->controller->logged);
    }

    /**
     * The job id and password are both required: either one missing or malformed gives a token
     * without rooms, and no lookup is even attempted (a lookup that failed would log it).
     *
     * @return array<string, array{0: ?string, 1: ?string}>
     */
    public static function incompleteHandshakes(): array
    {
        return [
            'no password' => ['JOB', null],
            'empty password' => ['JOB', ''],
            'job id zero' => ['0', 'jobpw'],
            'job id not a number' => ['abc', 'jobpw'],
        ];
    }

    #[Test]
    #[DataProvider('incompleteHandshakes')]
    public function socketToken_names_no_job_rooms_for_an_incomplete_handshake(?string $idJob, ?string $password): void
    {
        $this->seedJobAndSendHeaders($idJob === 'JOB' ? (string)$this->jobId(self::BASE) : $idJob, $password);

        try {
            $claims = $this->mintedClaims();
        } finally {
            $this->cleanFragments(self::BASE);
        }

        $this->assertArrayNotHasKey('id_job', $claims);
        $this->assertSame([], $this->controller->logged);
    }

    #[Test]
    public function socketToken_names_no_job_rooms_without_the_handshake_headers(): void
    {
        $this->seedJobAndSendHeaders(null, null);

        try {
            $claims = $this->mintedClaims();
        } finally {
            $this->cleanFragments(self::BASE);
        }

        $this->assertArrayNotHasKey('id_job', $claims);
        $this->assertArrayNotHasKey('id_project', $claims);
    }

    // ─── socketToken: failures and the failed-match cap ──────────────

    /**
     * A database error while checking the headers still mints a token, without rooms: an error here
     * would send the editor into its retry loop and cost it its logout and global messages.
     */
    #[Test]
    public function socketToken_names_no_job_rooms_when_the_job_lookup_fails(): void
    {
        $this->seedJobAndSendHeaders((string)$this->jobId(self::BASE), 'jobpw');
        $this->cleanFragments(self::BASE);

        $database = $this->createStub(IDatabase::class);
        $database->method('getConnection')->willThrowException(new PDOException('lock wait timeout'));
        (new ReflectionClass(KleinController::class))->getProperty('database')->setValue($this->controller, $database);

        $claims = $this->mintedClaims();

        $this->assertSame(42, $claims['uid']);
        $this->assertArrayNotHasKey('id_job', $claims);
        $this->assertArrayNotHasKey('room', $claims);
        $this->assertArrayNotHasKey('room_issued_at', $claims);
        $this->assertCount(1, $this->controller->logged);
        $this->assertSame(Level::Error, $this->controller->logged[0][0]);
        $this->assertStringContainsString('lock wait timeout', $this->controller->logged[0][1]);
    }

    /**
     * Each mismatch spends one unit of the user's budget on that job; a match spends nothing.
     */
    #[Test]
    public function socketToken_counts_a_failed_match_against_the_user_on_that_job(): void
    {
        $limiter = $this->createMock(RateLimiterService::class);
        $limiter->expects($this->once())->method('increment')->with('uid:42:job:' . $this->jobId(self::BASE), $this->isString(), 1);
        $this->rateLimiter = $limiter;

        $this->seedJobAndSendHeaders((string)$this->jobId(self::BASE), 'wrong');

        try {
            $claims = $this->mintedClaims();
        } finally {
            $this->cleanFragments(self::BASE);
        }

        $this->assertArrayNotHasKey('room', $claims);
        $this->assertArrayNotHasKey('room_issued_at', $claims);
    }

    #[Test]
    public function socketToken_does_not_count_a_match(): void
    {
        $limiter = $this->createMock(RateLimiterService::class);
        $limiter->expects($this->never())->method('increment');
        $this->rateLimiter = $limiter;

        $this->seedJobAndSendHeaders((string)$this->jobId(self::BASE), 'jobpw');

        try {
            $claims = $this->mintedClaims();
        } finally {
            $this->cleanFragments(self::BASE);
        }

        $this->assertArrayHasKey('room', $claims);
    }

    /**
     * Past the cap the password is not even checked, so the token stops telling a right guess from
     * a wrong one; it still carries the uid.
     */
    #[Test]
    public function socketToken_checks_no_password_once_the_user_is_over_the_cap_on_that_job(): void
    {
        $limiter = $this->createMock(RateLimiterService::class);
        $limiter->expects($this->once())->method('isLimited')
            ->with('uid:42:job:' . $this->jobId(self::BASE), $this->isString(), LoginController::SOCKET_JOB_MAX_FAILED_MATCHES)
            ->willReturn(true);
        $limiter->expects($this->never())->method('increment');
        $this->rateLimiter = $limiter;

        // The right password: refused all the same, without a lookup.
        $this->seedJobAndSendHeaders((string)$this->jobId(self::BASE), 'jobpw');

        try {
            $claims = $this->mintedClaims();
        } finally {
            $this->cleanFragments(self::BASE);
        }

        $this->assertSame(42, $claims['uid']);
        $this->assertArrayNotHasKey('room', $claims);
        $this->assertArrayNotHasKey('room_issued_at', $claims);
        $this->assertCount(1, $this->controller->logged);
        $this->assertSame(Level::Warning, $this->controller->logged[0][0]);
    }
}
