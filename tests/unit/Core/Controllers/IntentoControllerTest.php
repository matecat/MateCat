<?php

namespace Matecat\Core\Controllers;

use Controller\API\App\IntentoController;
use Controller\API\Commons\Exceptions\AuthorizationError;
use Controller\API\Commons\Validators\LoginValidator;
use DomainException;
use Exception;
use Matecat\Jagua\Request;
use Matecat\Jagua\Response;
use Matecat\TestHelpers\AbstractTest;
use Model\DataAccess\IDatabase;
use Model\Engines\Structs\EngineStruct;
use Model\Exceptions\NotFoundException;
use Model\FeaturesBase\FeatureSet;
use Model\Users\UserStruct;
use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;
use ReflectionException;
use ReflectionMethod;
use Utils\Engines\Intento;
use Utils\Registry\AppConfig;

/**
 * Mock-seam suite for {@see IntentoController}.
 *
 * The Database is a stub whose PDOStatement::fetchAll() yields a controlled EngineStruct, so the
 * engine lookup of EngineOwnershipValidator runs with no real DB. The SQL cache is disabled for
 * the duration of each test. No rows are persisted; nothing to clean.
 */
class TestableIntentoController extends IntentoController
{
    public function __construct()
    {
    }

    protected function initDependencies(): void
    {
    }
}

#[AllowMockObjectsWithoutExpectations]
class IntentoControllerTest extends AbstractTest
{
    private const int OWNER_UID = 9_021_000;
    private const int ENGINE_ID = 9_021_001;

    /** @var ReflectionClass<IntentoController> */
    private ReflectionClass $reflector;
    private TestableIntentoController $controller;
    private bool $previousSkipSqlCache;

    /**
     * @throws ReflectionException
     * @throws Exception
     */
    protected function setUp(): void
    {
        parent::setUp();

        // EngineDAO::read() must always reach the stubbed PDOStatement instead of Redis.
        $this->previousSkipSqlCache = AppConfig::$SKIP_SQL_CACHE;
        AppConfig::$SKIP_SQL_CACHE = true;

        $this->controller = new TestableIntentoController();
        $this->reflector = new ReflectionClass(IntentoController::class);

        $user = new UserStruct();
        $user->uid = self::OWNER_UID;
        $this->setProp('user', $user);
        $this->setProp('userIsLogged', true);
        $this->setProp('featureSet', $this->createStub(FeatureSet::class));
        $this->setProp('response', $this->createStub(Response::class));
        $this->setProp('request', new Request(['engineId' => (string)self::ENGINE_ID]));
    }

    protected function tearDown(): void
    {
        AppConfig::$SKIP_SQL_CACHE = $this->previousSkipSqlCache;
        parent::tearDown();
    }

    /**
     * @throws ReflectionException
     */
    private function setProp(string $name, mixed $value): void
    {
        $this->reflector->getProperty($name)->setValue($this->controller, $value);
    }

    /**
     * Runs the controller's validators, as the router does before routingList(), with an engine
     * lookup that returns the given rows.
     *
     * @param list<EngineStruct> $rows
     *
     * @throws Exception
     */
    private function validateWithEngineRows(array $rows): void
    {
        $stmtStub = $this->createStub(PDOStatement::class);
        $stmtStub->queryString = '';
        $stmtStub->method('fetchAll')->willReturn($rows);

        $pdoStub = $this->createStub(PDO::class);
        $pdoStub->method('prepare')->willReturn($stmtStub);

        $dbStub = $this->createStub(IDatabase::class);
        $dbStub->method('getConnection')->willReturn($pdoStub);
        $this->setProp('database', $dbStub);

        (new ReflectionMethod(IntentoController::class, 'registerValidators'))->invoke($this->controller);
        (new ReflectionMethod(IntentoController::class, 'validateRequest'))->invoke($this->controller);
    }

    /**
     * A row as PDO::FETCH_CLASS hydrates it: JSON strings for `others`/`extra_parameters`.
     */
    private function engineRow(string $classLoad, int $ownerUid, bool $active = true): EngineStruct
    {
        $struct = new EngineStruct();
        $struct->id = self::ENGINE_ID;
        $struct->name = 'IntentoTest';
        $struct->type = 'MT';
        $struct->description = 'desc';
        $struct->base_url = 'https://example.org';
        $struct->others = '{}';
        $struct->class_load = $classLoad;
        $struct->extra_parameters = '{}';
        $struct->penalty = 0;
        $struct->active = $active;
        $struct->uid = $ownerUid;

        return $struct;
    }

    #[Test]
    public function the_owner_intento_engine_passes_validation(): void
    {
        $this->validateWithEngineRows([$this->engineRow('Intento', self::OWNER_UID)]);

        self::assertInstanceOf(Intento::class, $this->reflector->getProperty('intentoEngine')->getValue($this->controller));
    }

    /**
     * The routing list is fetched with the engine owner's API key: another user's engine id must
     * not resolve.
     */
    #[Test]
    public function another_user_intento_engine_is_refused(): void
    {
        $this->expectException(AuthorizationError::class);

        $this->validateWithEngineRows([$this->engineRow('Intento', self::OWNER_UID + 1)]);
    }

    #[Test]
    public function an_inactive_engine_is_refused(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Engine is no longer active');

        $this->validateWithEngineRows([$this->engineRow('Intento', self::OWNER_UID, active: false)]);
    }

    #[Test]
    public function an_unknown_engine_id_is_refused(): void
    {
        $this->expectException(NotFoundException::class);

        $this->validateWithEngineRows([]);
    }

    #[Test]
    public function an_engine_that_is_not_intento_is_refused(): void
    {
        $this->expectException(NotFoundException::class);
        $this->expectExceptionMessage('is not the expected');

        $this->validateWithEngineRows([$this->engineRow('GoogleTranslate', self::OWNER_UID)]);
    }

    /**
     * With no API key, Intento::getRoutingList() returns an empty list without calling Intento.
     *
     * @throws Exception
     */
    #[Test]
    public function routingList_returns_the_engine_routing_list(): void
    {
        $this->validateWithEngineRows([$this->engineRow('Intento', self::OWNER_UID)]);

        $captured = null;
        $response = $this->createMock(Response::class);
        $response->expects(self::once())
            ->method('json')
            ->willReturnCallback(function (mixed $data) use (&$captured, $response): Response {
                $captured = $data;

                return $response;
            });
        $this->setProp('response', $response);

        $this->controller->routingList();

        self::assertSame([], $captured);
    }

    #[Test]
    public function registerValidators_appends_only_the_login_validator(): void
    {
        (new ReflectionMethod(IntentoController::class, 'registerValidators'))->invoke($this->controller);

        $validators = $this->reflector->getProperty('validators')->getValue($this->controller);

        self::assertIsArray($validators);
        self::assertCount(1, $validators);
        self::assertInstanceOf(LoginValidator::class, $validators[0]);
    }
}
