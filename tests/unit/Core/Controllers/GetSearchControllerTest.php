<?php

namespace Matecat\Core\Controllers;

use Controller\API\App\GetSearchController;
use Controller\API\Commons\Validators\ChunkPasswordValidator;
use Controller\API\Commons\Validators\LoginValidator;
use InvalidArgumentException;
use Klein\Request;
use Klein\Response;
use Matecat\TestHelpers\AbstractTest;
use Matecat\TestHelpers\RecordingStatefulStomp;
use Model\DataAccess\IDatabase;
use Model\FeaturesBase\FeatureSet;
use Model\FeaturesBase\Hook\Event\Run\PostAddSegmentTranslationEvent;
use Model\FeaturesBase\Hook\Event\Run\SetTranslationCommittedEvent;
use Model\Jobs\JobDao;
use Model\Jobs\JobStruct;
use Model\Search\SearchQueryParamsStruct;
use Model\Translations\SegmentTranslationStruct;
use Model\Users\UserStruct;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use ReflectionClass;
use ReflectionException;
use RuntimeException;
use Utils\ActiveMQ\AMQHandler;
use Utils\Constants\SourcePages;
use Utils\Logger\MatecatLogger;
use Utils\Search\ReplaceHistory;

class TestableGetSearchController extends GetSearchController
{
    public function __construct()
    {
    }

    /**
     * Never a real broker: replace-all and undo publish a completion notification.
     */
    protected function getQueueHandler(): AMQHandler
    {
        return RecordingStatefulStomp::handler()[0];
    }
}

/**
 * Records dispatched events while preserving the real FeatureSet behaviour (empty feature list here),
 * so tests can assert which events the controller emits.
 */
class SpyFeatureSet extends FeatureSet
{
    /** @var object[] */
    public array $dispatched = [];

    public function dispatch(object $event): object
    {
        $this->dispatched[] = $event;

        return parent::dispatch($event);
    }
}

/**
 * Fails on one event class, so tests can drive the controller's dispatch-failure branches. Anything else
 * keeps the real (empty feature list) behaviour.
 */
class FailingFeatureSet extends FeatureSet
{
    public string $failOn = '';

    public function dispatch(object $event): object
    {
        if ($this->failOn !== '' && $event instanceof $this->failOn) {
            throw new RuntimeException('feature handler blew up');
        }

        return parent::dispatch($event);
    }
}

#[AllowMockObjectsWithoutExpectations]
class GetSearchControllerTest extends AbstractTest
{
    private const int TEST_PROJECT_ID = 9999001;
    private const int TEST_JOB_ID = 9999002;
    private const string TEST_JOB_PASSWORD = 'test_pw_abc';
    private const int TEST_SEGMENT_1 = 9999003;
    private const int TEST_SEGMENT_2 = 9999004;
    private const int TEST_SEGMENT_3 = 9999005;
    private const int TEST_FILE_ID = 9999006;
    // Seeded only by the test that needs a segment without a translation row; cleanTestData() removes it
    // along with the others, since it deletes the segments by file.
    private const int TEST_SEGMENT_WITHOUT_TRANSLATION = 9999007;

    private ReflectionClass $reflector;
    private TestableGetSearchController $controller;
    private Request $requestStub;
    private Response&MockObject $responseMock;

    /**
     * @throws ReflectionException
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->seedTestData();

        $this->controller = new TestableGetSearchController();
        $this->reflector = new ReflectionClass(GetSearchController::class);

        $this->requestStub = new Request();
        $this->responseMock = $this->createMock(Response::class);

        $reqProp = $this->reflector->getProperty('request');
        $reqProp->setValue($this->controller, $this->requestStub);

        $resProp = $this->reflector->getProperty('response');
        $resProp->setValue($this->controller, $this->responseMock);

        $user = new UserStruct();
        $user->uid = 1;
        $user->email = 'test@example.org';
        $user->first_name = 'Test';
        $user->last_name = 'User';

        $userProp = $this->reflector->getProperty('user');
        $userProp->setValue($this->controller, $user);
        $this->reflector->getProperty('userIsLogged')->setValue($this->controller, true);

        $logProp = $this->reflector->getProperty('logger');
        $logProp->setValue($this->controller, $this->createMock(MatecatLogger::class));

        $fsProp = $this->reflector->getProperty('featureSet');
        $fsProp->setValue($this->controller, new FeatureSet($this->createStub(\Model\DataAccess\IDatabase::class)));

        $dbProp = $this->reflector->getProperty('database');
        $dbProp->setValue($this->controller, obtainTestDatabase());

        // In production the ChunkPasswordValidator loads $this->chunk before the action runs; the test
        // bypasses the validator chain, so seed the same fully-hydrated chunk (translate source_page)
        // that the controller methods (validateTheRequest / doSearch / updateSegments) rely on.
        $this->seedChunk();
    }

    /**
     * @throws ReflectionException
     */
    private function seedChunk(?JobStruct $chunk = null): void
    {
        if ($chunk === null) {
            $chunk = (new JobDao(obtainTestDatabase()))->getByIdAndPassword(self::TEST_JOB_ID, self::TEST_JOB_PASSWORD);
            $chunk->setSourcePage(SourcePages::SOURCE_PAGE_TRANSLATE);
        }

        $chunkProp = $this->reflector->getProperty('chunk');
        $chunkProp->setValue($this->controller, $chunk);
    }

    protected function tearDown(): void
    {
        $this->cleanTestData();
        parent::tearDown();
    }

    private function seedTestData(): void
    {
        $db = obtainTestDatabase();
        $conn = $db->getConnection();

        $this->cleanTestData();

        $conn->exec("INSERT INTO projects (id, id_customer, password, name, create_date, status_analysis) VALUES (" . self::TEST_PROJECT_ID . ", 'test@example.org', 'projpw', 'TestSearchProject', NOW(), 'DONE')");

        $conn->exec("INSERT INTO files (id, id_project, filename, source_language, mime_type) VALUES (" . self::TEST_FILE_ID . ", " . self::TEST_PROJECT_ID . ", 'test.xliff', 'en-US', 'application/xliff+xml')");

        $conn->exec("INSERT INTO jobs (id, password, id_project, source, target, job_first_segment, job_last_segment, owner, tm_keys, create_date, disabled) VALUES (" . self::TEST_JOB_ID . ", '" . self::TEST_JOB_PASSWORD . "', " . self::TEST_PROJECT_ID . ", 'en-US', 'it-IT', " . self::TEST_SEGMENT_1 . ", " . self::TEST_SEGMENT_3 . ", 'test@example.org', '[]', NOW(), 0)");

        $conn->exec("INSERT INTO segments (id, id_file, internal_id, segment, segment_hash, raw_word_count) VALUES
            (" . self::TEST_SEGMENT_1 . ", " . self::TEST_FILE_ID . ", '1', 'Hello world', 'hash1_test_search', 2),
            (" . self::TEST_SEGMENT_2 . ", " . self::TEST_FILE_ID . ", '2', 'Good morning', 'hash2_test_search', 2),
            (" . self::TEST_SEGMENT_3 . ", " . self::TEST_FILE_ID . ", '3', 'Goodbye', 'hash3_test_search', 1)
        ");

        $conn->exec("INSERT INTO segment_translations (id_segment, id_job, segment_hash, translation, status, version_number, translation_date) VALUES
            (" . self::TEST_SEGMENT_1 . ", " . self::TEST_JOB_ID . ", 'hash1_test_search', 'Ciao mondo', 'TRANSLATED', 0, NOW()),
            (" . self::TEST_SEGMENT_2 . ", " . self::TEST_JOB_ID . ", 'hash2_test_search', 'Buongiorno amico', 'TRANSLATED', 0, NOW()),
            (" . self::TEST_SEGMENT_3 . ", " . self::TEST_JOB_ID . ", 'hash3_test_search', 'Arrivederci', 'TRANSLATED', 0, NOW())
        ");
    }

    private function cleanTestData(): void
    {
        $db = obtainTestDatabase();
        $conn = $db->getConnection();

        $conn->exec("DELETE FROM segment_translations WHERE id_job = " . self::TEST_JOB_ID);
        $conn->exec("DELETE FROM segments WHERE id_file = " . self::TEST_FILE_ID);
        $conn->exec("DELETE FROM jobs WHERE id = " . self::TEST_JOB_ID);
        $conn->exec("DELETE FROM files WHERE id = " . self::TEST_FILE_ID);
        $conn->exec("DELETE FROM projects WHERE id = " . self::TEST_PROJECT_ID);
    }

    /**
     * @throws ReflectionException
     */
    private function invokePrivate(string $method, array $args = []): mixed
    {
        $m = $this->reflector->getMethod($method);

        return $m->invoke($this->controller, ...$args);
    }

    private function setRequestParams(array $params): void
    {
        $serverParams = ['REQUEST_URI' => '/api/app/search', 'REQUEST_METHOD' => 'POST'];
        $this->requestStub = new Request($params, [], [], $serverParams);
        $reqProp = $this->reflector->getProperty('request');
        $reqProp->setValue($this->controller, $this->requestStub);
    }

    // ─── registerValidators ───

    #[Test]
    public function registerValidators_appends_login_and_chunk_password_validators(): void
    {
        $controller = $this->reflector->newInstanceWithoutConstructor();
        $this->reflector->getProperty('request')->setValue($controller, new Request());

        $this->reflector->getMethod('registerValidators')->invoke($controller);

        /** @var array<int, object> $validators */
        $validators = $this->reflector->getProperty('validators')->getValue($controller);

        $this->assertCount(2, $validators);
        $this->assertInstanceOf(LoginValidator::class, $validators[0]);
        $this->assertInstanceOf(ChunkPasswordValidator::class, $validators[1]);
    }

    #[Test]
    public function registerValidators_onSuccess_stores_the_validated_chunk(): void
    {
        $controller = $this->reflector->newInstanceWithoutConstructor();
        $this->reflector->getProperty('request')->setValue($controller, new Request());
        $this->reflector->getMethod('registerValidators')->invoke($controller);

        /** @var array<int, object> $validators */
        $validators = $this->reflector->getProperty('validators')->getValue($controller);
        $chunkValidator = $validators[1];
        $this->assertInstanceOf(ChunkPasswordValidator::class, $chunkValidator);

        $chunk = new JobStruct();
        $chunk->id = self::TEST_JOB_ID;
        $chunk->password = self::TEST_JOB_PASSWORD;
        (new ReflectionClass(ChunkPasswordValidator::class))
            ->getProperty('chunk')
            ->setValue($chunkValidator, $chunk);

        // Run the stored onSuccess callback: it copies the validated chunk onto the controller.
        (new ReflectionClass(\Controller\API\Commons\Validators\Base::class))
            ->getMethod('_executeCallbacks')
            ->invoke($chunkValidator);

        $stored = $this->reflector->getProperty('chunk')->getValue($controller);
        $this->assertSame($chunk, $stored);
    }

    // ─── validateTheRequest ───

    #[Test]
    public function validateTheRequest_throws_on_missing_job(): void
    {
        $this->setRequestParams(['password' => 'abc123']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionCode(-2);

        $this->invokePrivate('validateTheRequest');
    }

    #[Test]
    public function validateTheRequest_throws_on_missing_password(): void
    {
        $this->setRequestParams(['id_job' => '123']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionCode(-3);

        $this->invokePrivate('validateTheRequest');
    }

    #[Test]
    public function validateTheRequest_returns_expected_structure(): void
    {
        $this->setRequestParams([
            'id_job' => (string)self::TEST_JOB_ID,
            'password' => self::TEST_JOB_PASSWORD,
            'token' => 'tok123',
            'source' => 'hello',
            'target' => 'ciao',
            'status' => 'translated',
            'replace' => 'world',
            'matchcase' => '1',
            'exactmatch' => '0',
            'inCurrentChunkOnly' => '1',
            'revision_number' => '2',
        ]);

        $result = $this->invokePrivate('validateTheRequest');

        $this->assertIsArray($result);
        $this->assertSame(self::TEST_JOB_ID, $result['job']);
        $this->assertInstanceOf(SearchQueryParamsStruct::class, $result['queryParams']);
        // queryParams->job is taken from the validated chunk, not the raw request param.
        $this->assertSame(self::TEST_JOB_ID, $result['queryParams']->job);
        $this->assertTrue($result['isMatchCaseRequested']);
        $this->assertFalse($result['isExactMatchRequested']);
        $this->assertTrue($result['inCurrentChunkOnly']);
    }

    #[Test]
    public function validateTheRequest_defaults_status_to_all_for_invalid(): void
    {
        $this->setRequestParams([
            'id_job' => (string)self::TEST_JOB_ID,
            'password' => self::TEST_JOB_PASSWORD,
            'status' => 'invalid_status',
        ]);

        $result = $this->invokePrivate('validateTheRequest');

        $this->assertSame('all', $result['status']);
    }

    #[Test]
    public function validateTheRequest_accepts_valid_statuses(): void
    {
        $validStatuses = ['translated', 'approved', 'approved2', 'rejected', 'draft', 'new'];

        foreach ($validStatuses as $status) {
            $this->setRequestParams([
                'id_job' => (string)self::TEST_JOB_ID,
                'password' => self::TEST_JOB_PASSWORD,
                'status' => $status,
            ]);

            $result = $this->invokePrivate('validateTheRequest');
            $this->assertSame($status, $result['status'], "Status '$status' should be preserved");
        }
    }

    // includeLocked is the one flag whose default is "on", and FILTER_VALIDATE_BOOLEAN reads a missing or
    // empty value as false rather than null, so the fallback is easy to lose. These cases pin it.
    #[Test]
    #[\PHPUnit\Framework\Attributes\DataProvider('includeLockedParamProvider')]
    public function validateTheRequest_reads_the_include_locked_flag(?string $param, bool $expected): void
    {
        $params = [
            'id_job' => (string)self::TEST_JOB_ID,
            'password' => self::TEST_JOB_PASSWORD,
        ];

        if ($param !== null) {
            $params['includeLocked'] = $param;
        }

        $this->setRequestParams($params);

        $result = $this->invokePrivate('validateTheRequest');

        $this->assertSame($expected, $result['queryParams']['includeLocked']);
    }

    /**
     * @return array<string, array{0: ?string, 1: bool}>
     */
    public static function includeLockedParamProvider(): array
    {
        return [
            'absent'  => [null, true],
            'empty'   => ['', true],
            'garbage' => ['maybe', true],
            'one'     => ['1', true],
            'true'    => ['true', true],
            'zero'    => ['0', false],
            'false'   => ['false', false],
            'off'     => ['off', false],
        ];
    }

    // ─── getReplaceHistory ───

    #[Test]
    public function getReplaceHistory_returns_replace_history_instance(): void
    {
        $result = $this->invokePrivate('getReplaceHistory', [12345]);

        $this->assertInstanceOf(ReplaceHistory::class, $result);
    }

    // ─── getNewStatus ───
    // A replace-all is an automated, unseen change, so the editor must re-review it. The touched
    // segment is demoted, and the result is never higher than the actor's ceiling nor higher than the
    // segment's current tier (a replace never promotes). Every reviewer, whichever pass, hands the
    // segment back to the revision queue as TRANSLATED:
    //   - Translator (revisionNumber null): ceiling DRAFT      -> APPROVED2/APPROVED/TRANSLATED -> DRAFT
    //   - R1 (revisionNumber 1):            ceiling TRANSLATED -> APPROVED2/APPROVED/TRANSLATED -> TRANSLATED
    //   - R2 (revisionNumber 2):            ceiling TRANSLATED -> APPROVED2/APPROVED/TRANSLATED -> TRANSLATED

    /**
     * @return array<string, array{string, ?int, string}>
     */
    public static function newStatusMatrixProvider(): array
    {
        return [
            // translator: everything collapses to DRAFT
            'translator on approved2'  => ['APPROVED2', null, 'DRAFT'],
            'translator on approved'   => ['APPROVED', null, 'DRAFT'],
            'translator on translated' => ['TRANSLATED', null, 'DRAFT'],
            'translator on rejected'   => ['REJECTED', null, 'DRAFT'],
            'translator on draft'      => ['DRAFT', null, 'DRAFT'],
            // R1: ceiling is TRANSLATED, never promotes below it
            'r1 on approved2'  => ['APPROVED2', 1, 'TRANSLATED'],
            'r1 on approved'   => ['APPROVED', 1, 'TRANSLATED'],
            'r1 on translated' => ['TRANSLATED', 1, 'TRANSLATED'],
            'r1 on draft'      => ['DRAFT', 1, 'DRAFT'],
            // R2: same ceiling as R1, TRANSLATED, so an approved segment goes back to the revision queue
            'r2 on approved2'  => ['APPROVED2', 2, 'TRANSLATED'],
            'r2 on approved'   => ['APPROVED', 2, 'TRANSLATED'],
            'r2 on translated' => ['TRANSLATED', 2, 'TRANSLATED'],
            'r2 on rejected'   => ['REJECTED', 2, 'DRAFT'],
            'r2 on draft'      => ['DRAFT', 2, 'DRAFT'],
        ];
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\DataProvider('newStatusMatrixProvider')]
    public function getNewStatus_demotes_by_actor_revision_level(
        string $currentStatus,
        ?int $revisionNumber,
        string $expected
    ): void {
        $translation = new \Model\Translations\SegmentTranslationStruct();
        $translation->status = $currentStatus;

        $result = $this->invokePrivate('getNewStatus', [$translation, $revisionNumber]);

        $this->assertSame($expected, $result);
    }

    // ─── getReplacedSegmentTranslation ───

    #[Test]
    public function getReplacedSegmentTranslation_replaces_text(): void
    {
        $queryParams = new SearchQueryParamsStruct([
            'job' => 1,
            'password' => 'pw',
            'target' => 'hello',
            'replacement' => 'world',
            'isMatchCaseRequested' => false,
            'isExactMatchRequested' => false,
        ]);

        $result = $this->invokePrivate('getReplacedSegmentTranslation', ['say hello to all', $queryParams]);

        $this->assertSame('say world to all', $result);
    }

    #[Test]
    public function getReplacedSegmentTranslation_returns_original_when_no_match(): void
    {
        $queryParams = new SearchQueryParamsStruct([
            'job' => 1,
            'password' => 'pw',
            'target' => 'xyz_not_found',
            'replacement' => 'replaced',
            'isMatchCaseRequested' => false,
            'isExactMatchRequested' => false,
        ]);

        $result = $this->invokePrivate('getReplacedSegmentTranslation', ['original text', $queryParams]);

        $this->assertSame('original text', $result);
    }

    #[Test]
    public function getReplacedSegmentTranslation_handles_null_target_gracefully(): void
    {
        $queryParams = new SearchQueryParamsStruct([
            'job' => 1,
            'password' => 'pw',
            'target' => null,
            'replacement' => 'replaced',
            'isMatchCaseRequested' => false,
            'isExactMatchRequested' => false,
        ]);

        $result = $this->invokePrivate('getReplacedSegmentTranslation', ['original text', $queryParams]);

        $this->assertSame('original text', $result);
    }

    #[Test]
    public function getReplacedSegmentTranslation_handles_case_sensitive(): void
    {
        $queryParams = new SearchQueryParamsStruct([
            'job' => 1,
            'password' => 'pw',
            'target' => 'Hello',
            'replacement' => 'World',
            'isMatchCaseRequested' => true,
            'isExactMatchRequested' => false,
        ]);

        $result = $this->invokePrivate('getReplacedSegmentTranslation', ['Hello there', $queryParams]);
        $this->assertSame('World there', $result);

        $resultNoMatch = $this->invokePrivate('getReplacedSegmentTranslation', ['hello there', $queryParams]);
        $this->assertSame('hello there', $resultNoMatch);
    }

    // ─── getSearchModel ───

    #[Test]
    public function getSearchModel_throws_on_null_job_id(): void
    {
        $queryParams = new SearchQueryParamsStruct([
            'job' => 1,
            'password' => 'pw',
            'isMatchCaseRequested' => false,
            'isExactMatchRequested' => false,
        ]);

        $jobStruct = new JobStruct();
        $jobStruct->id = null;
        $jobStruct->password = 'pw';
        $jobStruct->source = 'en-US';
        $jobStruct->target = 'it-IT';

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("Job struct has null id or password");

        $this->invokePrivate('getSearchModel', [$queryParams, $jobStruct]);
    }

    #[Test]
    public function getSearchModel_returns_search_model_with_valid_job(): void
    {
        $queryParams = new SearchQueryParamsStruct([
            'job' => self::TEST_JOB_ID,
            'password' => self::TEST_JOB_PASSWORD,
            'isMatchCaseRequested' => false,
            'isExactMatchRequested' => false,
        ]);

        $jobStruct = new JobStruct();
        $jobStruct->id = self::TEST_JOB_ID;
        $jobStruct->password = self::TEST_JOB_PASSWORD;
        $jobStruct->source = 'en-US';
        $jobStruct->target = 'it-IT';

        $result = $this->invokePrivate('getSearchModel', [$queryParams, $jobStruct]);

        $this->assertInstanceOf(\Model\Search\SearchModel::class, $result);
    }

    // ─── doSearch ───

    #[Test]
    public function doSearch_throws_runtime_exception_on_internal_error(): void
    {
        // Force getSearchModel() to throw by giving the controller a chunk with a null id; doSearch
        // must wrap it into the generic RuntimeException.
        $badChunk = new JobStruct();
        $badChunk->id = null;
        $badChunk->password = null;
        $this->seedChunk($badChunk);

        $request = [
            'job' => 99999999,
            'password' => 'nonexistent',
            'queryParams' => new SearchQueryParamsStruct([
                'job' => 99999999,
                'password' => 'nonexistent',
                'isMatchCaseRequested' => false,
                'isExactMatchRequested' => false,
            ]),
            'source' => '',
            'target' => '',
        ];

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("Internal error: see the log");

        $this->invokePrivate('doSearch', [$request]);
    }

    #[Test]
    public function doSearch_finds_target_in_seeded_translations(): void
    {
        $queryParams = new SearchQueryParamsStruct([
            'job' => self::TEST_JOB_ID,
            'password' => self::TEST_JOB_PASSWORD,
            'isMatchCaseRequested' => false,
            'isExactMatchRequested' => false,
            'inCurrentChunkOnly' => false,
        ]);

        $request = [
            'job' => self::TEST_JOB_ID,
            'password' => self::TEST_JOB_PASSWORD,
            'queryParams' => $queryParams,
            'source' => '',
            'target' => 'Ciao',
        ];

        $result = $this->invokePrivate('doSearch', [$request]);

        $this->assertIsArray($result);
        $this->assertArrayHasKey('count', $result);
        $this->assertArrayHasKey('sid_list', $result);
    }

    #[Test]
    public function doSearch_returns_zero_when_no_match(): void
    {
        $queryParams = new SearchQueryParamsStruct([
            'job' => self::TEST_JOB_ID,
            'password' => self::TEST_JOB_PASSWORD,
            'isMatchCaseRequested' => false,
            'isExactMatchRequested' => false,
            'inCurrentChunkOnly' => false,
        ]);

        $request = [
            'job' => self::TEST_JOB_ID,
            'password' => self::TEST_JOB_PASSWORD,
            'queryParams' => $queryParams,
            'source' => '',
            'target' => 'nonexistent_xyz_999',
        ];

        $result = $this->invokePrivate('doSearch', [$request]);

        $this->assertSame(0, $result['count']);
    }

    #[Test]
    public function doSearch_sets_key_to_source_when_only_source_provided(): void
    {
        $queryParams = new SearchQueryParamsStruct([
            'job' => self::TEST_JOB_ID,
            'password' => self::TEST_JOB_PASSWORD,
            'isMatchCaseRequested' => false,
            'isExactMatchRequested' => false,
            'inCurrentChunkOnly' => false,
        ]);

        $request = [
            'job' => self::TEST_JOB_ID,
            'password' => self::TEST_JOB_PASSWORD,
            'queryParams' => $queryParams,
            'source' => 'Hello',
            'target' => '',
        ];

        $result = $this->invokePrivate('doSearch', [$request]);

        $this->assertIsArray($result);
        $this->assertArrayHasKey('count', $result);
        $this->assertArrayHasKey('sid_list', $result);
    }

    #[Test]
    public function doSearch_builds_query_params_from_array_with_coupled_source_and_target(): void
    {
        $request = [
            'job' => self::TEST_JOB_ID,
            'password' => self::TEST_JOB_PASSWORD,
            'queryParams' => [
                'job' => self::TEST_JOB_ID,
                'password' => self::TEST_JOB_PASSWORD,
                'isMatchCaseRequested' => false,
                'isExactMatchRequested' => false,
                'inCurrentChunkOnly' => false,
            ],
            'source' => 'Hello',
            'target' => 'Ciao',
        ];

        $result = $this->invokePrivate('doSearch', [$request]);

        $this->assertIsArray($result);
        $this->assertArrayHasKey('count', $result);
        $this->assertArrayHasKey('sid_list', $result);
    }

    #[Test]
    public function doSearch_status_only_mode(): void
    {
        $queryParams = new SearchQueryParamsStruct([
            'job' => self::TEST_JOB_ID,
            'password' => self::TEST_JOB_PASSWORD,
            'isMatchCaseRequested' => false,
            'isExactMatchRequested' => false,
            'inCurrentChunkOnly' => false,
            'status' => 'TRANSLATED',
        ]);

        $request = [
            'job' => self::TEST_JOB_ID,
            'password' => self::TEST_JOB_PASSWORD,
            'queryParams' => $queryParams,
            'source' => '',
            'target' => '',
        ];

        $result = $this->invokePrivate('doSearch', [$request]);

        $this->assertIsArray($result);
        $this->assertArrayHasKey('count', $result);
        $this->assertArrayHasKey('sid_list', $result);
    }

    // ─── getSegmentForUndoReplaceAll ───

    #[Test]
    public function getSegmentForUndoReplaceAll_returns_empty_array_when_no_events(): void
    {
        $srh = $this->createMock(ReplaceHistory::class);
        $srh->method('getCursor')->willReturn(0);
        $srh->method('get')->willReturn([]);

        $result = $this->invokePrivate('getSegmentForUndoReplaceAll', [$srh]);

        $this->assertSame([], $result);
    }

    #[Test]
    public function getSegmentForUndoReplaceAll_reverts_current_version_with_before_text_and_status(): void
    {
        // Undo reverts the CURRENT version (cursor), restoring the pre-replacement text and the status
        // captured in the event.
        $event = new \Model\Search\ReplaceEventStruct();
        $event->id_segment = 100;
        $event->id_job = 200;
        $event->translation_before_replacement = 'original text';
        $event->translation_after_replacement = 'replaced text';
        $event->status = 'TRANSLATED';

        $srh = $this->createMock(ReplaceHistory::class);
        $srh->method('getCursor')->willReturn(3);
        $srh->expects($this->once())->method('get')->with(3)->willReturn([$event]);

        $result = $this->invokePrivate('getSegmentForUndoReplaceAll', [$srh]);

        $this->assertCount(1, $result);
        $this->assertSame(100, $result[0]['id_segment']);
        $this->assertSame(200, $result[0]['id_job']);
        $this->assertSame('original text', $result[0]['translation']);
        $this->assertSame('TRANSLATED', $result[0]['status']);
    }

    #[Test]
    public function getSegmentForUndoReplaceAll_returns_empty_when_cursor_is_zero(): void
    {
        $srh = $this->createMock(ReplaceHistory::class);
        $srh->method('getCursor')->willReturn(0);
        $srh->expects($this->never())->method('get');

        $result = $this->invokePrivate('getSegmentForUndoReplaceAll', [$srh]);

        $this->assertSame([], $result);
    }

    // ─── saveReplacementEvent ───

    #[Test]
    public function saveReplacementEvent_saves_event_without_advancing_the_index(): void
    {
        $queryParams = new SearchQueryParamsStruct([
            'job' => 100,
            'password' => 'pw',
            'source' => 'src',
            'target' => 'hello',
            'replacement' => 'world',
            'isMatchCaseRequested' => false,
            'isExactMatchRequested' => false,
        ]);

        $oldTranslation = new SegmentTranslationStruct([
            'id_segment' => 55,
            'id_job' => 100,
            'translation' => 'say hello',
            'status' => 'TRANSLATED',
        ]);

        // saveReplacementEvent only persists the event. The undo-cursor advance is done once by
        // replaceAll() after the whole batch loop, so the replace-all lands as one history version.
        $srh = $this->createMock(ReplaceHistory::class);
        $srh->expects($this->once())->method('save');
        $srh->expects($this->never())->method('updateIndex');

        $this->invokePrivate('saveReplacementEvent', ['3', $oldTranslation, $srh, $queryParams]);
    }

    // ─── search() public action ───

    #[Test]
    public function search_returns_json_response_with_results(): void
    {
        $this->setRequestParams([
            'id_job' => (string)self::TEST_JOB_ID,
            'password' => self::TEST_JOB_PASSWORD,
            'source' => '',
            'target' => 'Ciao',
            'token' => 'mytoken',
            'status' => 'all',
            'matchcase' => '0',
            'exactmatch' => '0',
            'inCurrentChunkOnly' => '0',
        ]);

        $this->responseMock->expects($this->once())
            ->method('json')
            ->with($this->callback(function (array $data): bool {
                $this->assertArrayHasKey('total', $data);
                $this->assertArrayHasKey('segments', $data);
                return true;
            }));

        $this->controller->search();
    }

    #[Test]
    public function search_throws_on_missing_job(): void
    {
        $this->setRequestParams(['password' => 'abc']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionCode(-2);

        $this->controller->search();
    }

    #[Test]
    public function search_with_no_match_returns_zero(): void
    {
        $this->setRequestParams([
            'id_job' => (string)self::TEST_JOB_ID,
            'password' => self::TEST_JOB_PASSWORD,
            'source' => '',
            'target' => 'nonexistent_unique_xyz_99',
            'token' => 'tok',
            'status' => 'all',
            'matchcase' => '0',
            'exactmatch' => '0',
            'inCurrentChunkOnly' => '0',
        ]);

        $this->responseMock->expects($this->once())
            ->method('json')
            ->with($this->callback(function (array $data): bool {
                $this->assertSame(0, $data['total']);
                return true;
            }));

        $this->controller->search();
    }

    // ─── updateSegments ───

    #[Test]
    public function updateSegments_performs_replacement_on_seeded_segment(): void
    {
        $queryParams = new SearchQueryParamsStruct([
            'job' => self::TEST_JOB_ID,
            'password' => self::TEST_JOB_PASSWORD,
            'target' => 'mondo',
            'replacement' => 'universo',
            'isMatchCaseRequested' => false,
            'isExactMatchRequested' => false,
        ]);

        $search_results = [
            new SegmentTranslationStruct([
                'id_segment' => self::TEST_SEGMENT_1,
                'id_job' => self::TEST_JOB_ID,
                'translation' => 'Ciao mondo',
                'status' => 'TRANSLATED',
            ]),
        ];

        $committed = $this->invokePrivate('updateSegments', [$search_results, self::TEST_JOB_ID, $queryParams]);

        $this->assertCount(1, $committed);
        $updated = (new \Model\Translations\SegmentTranslationDao(obtainTestDatabase()))->findBySegmentAndJob(self::TEST_SEGMENT_1, self::TEST_JOB_ID);
        $this->assertNotNull($updated);
        $this->assertStringContainsString('universo', $updated->translation);
    }

    #[Test]
    public function updateSegments_skips_a_locked_segment_when_locked_are_excluded(): void
    {
        $queryParams = new SearchQueryParamsStruct([
            'job' => self::TEST_JOB_ID,
            'password' => self::TEST_JOB_PASSWORD,
            'target' => 'mondo',
            'replacement' => 'universo',
            'isMatchCaseRequested' => false,
            'isExactMatchRequested' => false,
            'includeLocked' => false,
        ]);

        // Locked but not an ICE: the lock alone takes the segment out of scope.
        $search_results = [
            new SegmentTranslationStruct([
                'id_segment' => self::TEST_SEGMENT_1,
                'id_job' => self::TEST_JOB_ID,
                'translation' => 'Ciao mondo',
                'status' => 'TRANSLATED',
                'match_type' => '100%',
                'locked' => 1,
            ]),
        ];

        $committed = $this->invokePrivate('updateSegments', [$search_results, self::TEST_JOB_ID, $queryParams]);

        $this->assertSame([], $committed);
        $untouched = (new \Model\Translations\SegmentTranslationDao(obtainTestDatabase()))->findBySegmentAndJob(self::TEST_SEGMENT_1, self::TEST_JOB_ID);
        $this->assertNotNull($untouched);
        $this->assertSame('Ciao mondo', $untouched->translation);
    }

    #[Test]
    public function updateSegments_replaces_an_unlocked_ice_when_locked_are_excluded(): void
    {
        $queryParams = new SearchQueryParamsStruct([
            'job' => self::TEST_JOB_ID,
            'password' => self::TEST_JOB_PASSWORD,
            'target' => 'mondo',
            'replacement' => 'universo',
            'isMatchCaseRequested' => false,
            'isExactMatchRequested' => false,
            'includeLocked' => false,
        ]);

        // An ICE nobody locked, such as an XLIFF pre-translation, is in scope.
        $search_results = [
            new SegmentTranslationStruct([
                'id_segment' => self::TEST_SEGMENT_1,
                'id_job' => self::TEST_JOB_ID,
                'translation' => 'Ciao mondo',
                'status' => 'TRANSLATED',
                'match_type' => 'ICE',
                'locked' => 0,
            ]),
        ];

        $committed = $this->invokePrivate('updateSegments', [$search_results, self::TEST_JOB_ID, $queryParams]);

        $this->assertCount(1, $committed);
        $updated = (new \Model\Translations\SegmentTranslationDao(obtainTestDatabase()))->findBySegmentAndJob(self::TEST_SEGMENT_1, self::TEST_JOB_ID);
        $this->assertNotNull($updated);
        $this->assertStringContainsString('universo', $updated->translation);
    }

    #[Test]
    public function updateSegments_triggers_propagation_when_translation_changes(): void
    {
        $queryParams = new SearchQueryParamsStruct([
            'job' => self::TEST_JOB_ID,
            'password' => self::TEST_JOB_PASSWORD,
            'target' => 'mondo',
            'replacement' => 'pianeta',
            'isMatchCaseRequested' => false,
            'isExactMatchRequested' => false,
        ]);

        // tRow translation differs from the currently-stored translation
        // (which is still 'Ciao mondo'), so the propagation branch is entered.
        $search_results = [
            new SegmentTranslationStruct([
                'id_segment' => self::TEST_SEGMENT_1,
                'id_job' => self::TEST_JOB_ID,
                'translation' => 'Ciao mondo modificato',
                'status' => 'TRANSLATED',
            ]),
        ];

        $this->invokePrivate('updateSegments', [$search_results, self::TEST_JOB_ID, $queryParams]);

        $updated = (new \Model\Translations\SegmentTranslationDao(obtainTestDatabase()))->findBySegmentAndJob(self::TEST_SEGMENT_1, self::TEST_JOB_ID);
        $this->assertNotNull($updated);
    }

    /**
     * A replace whose replacement equals what is already there is not an edit. It must not demote the
     * segment, because a lower transition soft-deletes that segment's LQA issues — throwing away a
     * reviewer's work on a segment nobody actually changed.
     */
    #[Test]
    public function updateSegments_skipsSegmentsWhoseReplacementLeavesTheTextUnchanged(): void
    {
        $dao    = new \Model\Translations\SegmentTranslationDao(obtainTestDatabase());
        $before = $dao->findBySegmentAndJob(self::TEST_SEGMENT_1, self::TEST_JOB_ID);
        $this->assertNotNull($before);

        $queryParams = new SearchQueryParamsStruct([
            'job' => self::TEST_JOB_ID,
            'password' => self::TEST_JOB_PASSWORD,
            'target' => 'mondo',
            'replacement' => 'mondo',
            'isMatchCaseRequested' => false,
            'isExactMatchRequested' => false,
        ]);

        $search_results = [
            new SegmentTranslationStruct([
                'id_segment' => self::TEST_SEGMENT_1,
                'id_job' => self::TEST_JOB_ID,
                'translation' => $before->translation,
                'status' => 'TRANSLATED',
            ]),
        ];

        $committed = $this->invokePrivate('updateSegments', [$search_results, self::TEST_JOB_ID, $queryParams]);

        $this->assertSame([], $committed, 'a no-op replacement must commit nothing');

        $after = $dao->findBySegmentAndJob(self::TEST_SEGMENT_1, self::TEST_JOB_ID);
        $this->assertNotNull($after);
        $this->assertSame($before->translation, $after->translation);
        $this->assertSame($before->status, $after->status);
    }

    /**
     * The unchanged-text skip belongs to the forward replace only. Undo/redo carries the historical text
     * AND status, and the counters are driven purely by the status transition, so a replay whose text
     * happens to match must still be written or the counters never move back.
     */
    #[Test]
    public function updateSegments_historyReplayIsNotSkippedWhenTheTextIsIdentical(): void
    {
        $dao    = new \Model\Translations\SegmentTranslationDao(obtainTestDatabase());
        $before = $dao->findBySegmentAndJob(self::TEST_SEGMENT_1, self::TEST_JOB_ID);
        $this->assertNotNull($before);

        $queryParams = new SearchQueryParamsStruct([
            'job' => self::TEST_JOB_ID,
            'password' => self::TEST_JOB_PASSWORD,
            'target' => 'mondo',
            'replacement' => 'mondo',
            'isMatchCaseRequested' => false,
            'isExactMatchRequested' => false,
        ]);

        $search_results = [
            new SegmentTranslationStruct([
                'id_segment' => self::TEST_SEGMENT_1,
                'id_job' => self::TEST_JOB_ID,
                'translation' => $before->translation,
                'status' => 'DRAFT',
            ]),
        ];

        $committed = $this->invokePrivate('updateSegments', [$search_results, self::TEST_JOB_ID, $queryParams, true]);

        $this->assertCount(1, $committed, 'a history replay must be written even when the text does not change');

        $after = $dao->findBySegmentAndJob(self::TEST_SEGMENT_1, self::TEST_JOB_ID);
        $this->assertNotNull($after);
        $this->assertSame('DRAFT', $after->status);
    }

    #[Test]
    public function updateSegments_throws_not_found_when_project_is_missing(): void
    {
        $orphanJobId = 9_946_001;

        $db = obtainTestDatabase();
        $conn = $db->getConnection();
        $conn->exec("DELETE FROM jobs WHERE id = " . $orphanJobId);
        $conn->exec("INSERT INTO jobs (id, password, id_project, source, target, job_first_segment, job_last_segment, owner, tm_keys, create_date, disabled) VALUES (" . $orphanJobId . ", 'orphanpw', 9946999, 'en-US', 'it-IT', 1, 1, 'test@example.org', '[]', NOW(), 0)");

        try {
            $queryParams = new SearchQueryParamsStruct([
                'job' => $orphanJobId,
                'password' => 'orphanpw',
                'isMatchCaseRequested' => false,
                'isExactMatchRequested' => false,
            ]);

            $this->expectException(\Model\Exceptions\NotFoundException::class);
            $this->expectExceptionMessage("Project not found for job $orphanJobId");

            $this->invokePrivate('updateSegments', [[], $orphanJobId, $queryParams]);
        } finally {
            $conn->exec("DELETE FROM jobs WHERE id = " . $orphanJobId);
        }
    }

    #[Test]
    public function replaceAll_skips_search_hits_without_a_translation_row(): void
    {
        $conn = obtainTestDatabase()->getConnection();

        // The source query reads the segments table with a LEFT JOIN on the translations, so a segment
        // carrying no translation row still comes back as a hit and replaceAll() has to skip it. That
        // query also needs the files_job row, which the shared fixture does not seed.
        $conn->exec("INSERT INTO files_job (id_file, id_job) VALUES (" . self::TEST_FILE_ID . ", " . self::TEST_JOB_ID . ")");
        $conn->exec("INSERT INTO segments (id, id_file, internal_id, segment, segment_hash, raw_word_count, show_in_cattool) VALUES (" . self::TEST_SEGMENT_WITHOUT_TRANSLATION . ", " . self::TEST_FILE_ID . ", '4', 'Hello world again', 'hash4_test_search', 3, 1)");

        $this->setRequestParams([
            'id_job' => (string)self::TEST_JOB_ID,
            'password' => self::TEST_JOB_PASSWORD,
            'source' => 'Hello',
            'target' => '',
            'replace' => 'Salve',
            'token' => 'tok',
            'status' => 'all',
            'matchcase' => '0',
            'exactmatch' => '0',
            'inCurrentChunkOnly' => '0',
        ]);

        $this->responseMock->expects($this->once())
            ->method('json')
            ->with($this->callback(function (array $data): bool {
                $this->assertContains((string)self::TEST_SEGMENT_WITHOUT_TRANSLATION, $data['segments']);
                return true;
            }));

        try {
            $this->controller->replaceAll();

            // Skipped, not created: the controller must not invent a translation row for it.
            $count = $conn->query("SELECT COUNT(*) FROM segment_translations WHERE id_segment = " . self::TEST_SEGMENT_WITHOUT_TRANSLATION)->fetchColumn();
            $this->assertSame(0, (int)$count);
        } finally {
            $conn->exec("DELETE FROM files_job WHERE id_job = " . self::TEST_JOB_ID);
        }
    }

    #[Test]
    public function updateSegments_wraps_a_write_failure_into_a_runtime_exception(): void
    {
        $queryParams = new SearchQueryParamsStruct([
            'job' => self::TEST_JOB_ID,
            'password' => self::TEST_JOB_PASSWORD,
            'target' => 'mondo',
            'replacement' => 'universo',
            'isMatchCaseRequested' => false,
            'isExactMatchRequested' => false,
        ]);

        // A replay writes the historical status verbatim, so an over-long one does not fit the column.
        // The server default may or may not be strict, so the session says so explicitly: the point of
        // the test is the branch that rolls the segment back and re-throws, not MySQL's configuration.
        $search_results = [
            new SegmentTranslationStruct([
                'id_segment' => self::TEST_SEGMENT_1,
                'id_job' => self::TEST_JOB_ID,
                'translation' => 'Ciao mondo',
                'status' => str_repeat('LONG_STATUS_', 6),
            ]),
        ];

        $conn = obtainTestDatabase()->getConnection();
        $previousSqlMode = (string)$conn->query('SELECT @@SESSION.sql_mode')->fetchColumn();
        $conn->exec("SET SESSION sql_mode = 'STRICT_ALL_TABLES'");

        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('A fatal error occurred during saving of segments');

            $this->invokePrivate('updateSegments', [$search_results, self::TEST_JOB_ID, $queryParams, true]);
        } finally {
            $conn->exec("SET SESSION sql_mode = " . $conn->quote($previousSqlMode));
        }
    }

    #[Test]
    public function updateSegments_wraps_a_set_translation_committed_failure_into_a_runtime_exception(): void
    {
        $featureSet = new FailingFeatureSet($this->createStub(IDatabase::class));
        $featureSet->failOn = SetTranslationCommittedEvent::class;
        $this->reflector->getProperty('featureSet')->setValue($this->controller, $featureSet);

        $queryParams = new SearchQueryParamsStruct([
            'job' => self::TEST_JOB_ID,
            'password' => self::TEST_JOB_PASSWORD,
            'target' => 'mondo',
            'replacement' => 'universo',
            'isMatchCaseRequested' => false,
            'isExactMatchRequested' => false,
        ]);

        // The segment is already written and committed at this point: only the post-commit notification
        // fails, and the controller turns it into a RuntimeException of its own.
        $search_results = [
            new SegmentTranslationStruct([
                'id_segment' => self::TEST_SEGMENT_1,
                'id_job' => self::TEST_JOB_ID,
                'translation' => 'Ciao mondo',
                'status' => 'TRANSLATED',
            ]),
        ];

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Exception in setTranslationCommitted callback');

        $this->invokePrivate('updateSegments', [$search_results, self::TEST_JOB_ID, $queryParams, true]);
    }

    #[Test]
    public function undoSegments_skips_rows_whose_translation_row_is_gone(): void
    {
        $queryParams = new SearchQueryParamsStruct([
            'job' => self::TEST_JOB_ID,
            'password' => self::TEST_JOB_PASSWORD,
            'target' => 'mondo',
            'replacement' => 'universo',
            'isMatchCaseRequested' => false,
            'isExactMatchRequested' => false,
        ]);

        // A replace event can outlive its segment (a job cleanup, a re-import): there is nothing to
        // hydrate from, so the row is dropped instead of restoring a half-built struct.
        $this->invokePrivate('undoSegments', [
            [['id_segment' => 888888888, 'id_job' => self::TEST_JOB_ID, 'translation' => 'gone', 'status' => 'TRANSLATED']],
            self::TEST_JOB_ID,
            $queryParams,
            true,
        ]);

        $untouched = (new \Model\Translations\SegmentTranslationDao(obtainTestDatabase()))->findBySegmentAndJob(self::TEST_SEGMENT_1, self::TEST_JOB_ID);
        $this->assertNotNull($untouched);
        $this->assertSame('Ciao mondo', $untouched->translation);
    }

    #[Test]
    // The rows handed over are already SegmentTranslationStruct instances, so the row itself is never
    // missing: what can be absent is the segment behind it, looked up while building the new translation.
    public function updateSegments_skips_when_the_segment_is_missing(): void
    {
        $queryParams = new SearchQueryParamsStruct([
            'job' => self::TEST_JOB_ID,
            'password' => self::TEST_JOB_PASSWORD,
            'target' => 'test',
            'replacement' => 'replaced',
            'isMatchCaseRequested' => false,
            'isExactMatchRequested' => false,
        ]);

        $search_results = [
            new SegmentTranslationStruct(['id_segment' => 888888888, 'id_job' => self::TEST_JOB_ID, 'translation' => 'text', 'status' => 'TRANSLATED']),
        ];

        $committed = $this->invokePrivate('updateSegments', [$search_results, self::TEST_JOB_ID, $queryParams]);

        $this->assertSame([], $committed);
    }

    #[Test]
    public function updateSegments_empty_search_results_does_nothing(): void
    {
        $queryParams = new SearchQueryParamsStruct([
            'job' => self::TEST_JOB_ID,
            'password' => self::TEST_JOB_PASSWORD,
            'target' => 'test',
            'replacement' => 'replaced',
            'isMatchCaseRequested' => false,
            'isExactMatchRequested' => false,
        ]);

        $committed = $this->invokePrivate('updateSegments', [[], self::TEST_JOB_ID, $queryParams]);

        $this->assertSame([], $committed);
    }

    #[Test]
    public function updateSegments_dispatches_post_add_segment_translation_event_once_per_batch(): void
    {
        // ProjectCompletion listens to PostAddSegmentTranslationEvent to refresh chunk completion.
        // Replace-all must emit it (once per chunk) just like the single-segment save path.
        $spy = new SpyFeatureSet($this->createStub(IDatabase::class));
        $this->reflector->getProperty('featureSet')->setValue($this->controller, $spy);

        $queryParams = new SearchQueryParamsStruct([
            'job' => self::TEST_JOB_ID,
            'password' => self::TEST_JOB_PASSWORD,
            'target' => 'mondo',
            'replacement' => 'universo',
            'isMatchCaseRequested' => false,
            'isExactMatchRequested' => false,
        ]);

        $search_results = [
            new SegmentTranslationStruct(['id_segment' => self::TEST_SEGMENT_1, 'id_job' => self::TEST_JOB_ID, 'translation' => 'Ciao mondo', 'status' => 'TRANSLATED']),
        ];

        $committed = $this->invokePrivate('updateSegments', [$search_results, self::TEST_JOB_ID, $queryParams]);
        $this->assertCount(1, $committed);

        $postAdd = array_values(array_filter(
            $spy->dispatched,
            static fn(object $e): bool => $e instanceof PostAddSegmentTranslationEvent
        ));

        $this->assertCount(1, $postAdd, 'exactly one PostAddSegmentTranslationEvent per replace batch');
        $context = $postAdd[0]->context;
        $this->assertSame(self::TEST_JOB_ID, $context['chunk']->id);
        $this->assertFalse($context['is_review'], 'translate-page chunk => is_review false');
        $this->assertSame(1, $context['logged_user']->uid);
    }

    #[Test]
    public function updateSegments_does_not_dispatch_post_add_event_when_nothing_committed(): void
    {
        $spy = new SpyFeatureSet($this->createStub(IDatabase::class));
        $this->reflector->getProperty('featureSet')->setValue($this->controller, $spy);

        $queryParams = new SearchQueryParamsStruct([
            'job' => self::TEST_JOB_ID,
            'password' => self::TEST_JOB_PASSWORD,
            'target' => 'test',
            'replacement' => 'replaced',
            'isMatchCaseRequested' => false,
            'isExactMatchRequested' => false,
        ]);

        $this->invokePrivate('updateSegments', [[], self::TEST_JOB_ID, $queryParams]);

        $postAdd = array_filter(
            $spy->dispatched,
            static fn(object $e): bool => $e instanceof PostAddSegmentTranslationEvent
        );

        $this->assertCount(0, $postAdd, 'no completion event when no segment was committed');
    }

    // ─── undoReplaceAll ───

    #[Test]
    public function undoReplaceAll_with_empty_history_returns_success(): void
    {
        $this->setRequestParams([
            'id_job' => (string)self::TEST_JOB_ID,
            'password' => self::TEST_JOB_PASSWORD,
            'source' => '',
            'target' => 'Ciao',
            'token' => 'tok',
            'status' => 'all',
            'replace' => 'replacement',
            'matchcase' => '0',
            'exactmatch' => '0',
            'inCurrentChunkOnly' => '0',
        ]);

        $this->responseMock->expects($this->once())
            ->method('json')
            ->with(['success' => true]);

        $this->controller->undoReplaceAll();
    }

    // ─── replaceAll ───

    #[Test]
    public function replaceAll_with_no_matching_segments_returns_empty(): void
    {
        $this->setRequestParams([
            'id_job' => (string)self::TEST_JOB_ID,
            'password' => self::TEST_JOB_PASSWORD,
            'source' => '',
            'target' => 'nonexistent_unique_xyz_99',
            'token' => 'tok',
            'status' => 'all',
            'replace' => 'replacement_text',
            'matchcase' => '0',
            'exactmatch' => '0',
            'inCurrentChunkOnly' => '0',
        ]);

        $this->responseMock->expects($this->once())
            ->method('json')
            ->with($this->callback(function (array $data): bool {
                $this->assertSame(0, $data['total']);
                return true;
            }));

        $this->controller->replaceAll();
    }

    /**
     * The search query reads the segments table joined to files_job, which the shared fixture does
     * not seed. Every test that needs real search hits (rather than hand-built structs) needs it.
     */
    private function withFilesJob(callable $body): void
    {
        $conn = obtainTestDatabase()->getConnection();
        $conn->exec("INSERT INTO files_job (id_file, id_job) VALUES (" . self::TEST_FILE_ID . ", " . self::TEST_JOB_ID . ")");

        try {
            $body();
        } finally {
            $conn->exec("DELETE FROM files_job WHERE id_job = " . self::TEST_JOB_ID);
        }
    }

    /**
     * @return array<int, string|null> translation text keyed by segment id
     */
    private function translationsBySegment(): array
    {
        $rows = obtainTestDatabase()->getConnection()->query(
            "SELECT id_segment, translation FROM segment_translations WHERE id_job = " . self::TEST_JOB_ID
        )->fetchAll(\PDO::FETCH_ASSOC);

        $out = [];
        foreach ($rows as $row) {
            $out[(int)$row['id_segment']] = $row['translation'];
        }

        return $out;
    }

    #[Test]
    public function replaceAll_writes_each_matched_segment_its_own_replaced_text(): void
    {
        // Two of the three seeded segments contain "o"; "Arrivederci" does not and must not be
        // touched. Pins that every hit is replaced from its OWN row: a hydration step that paired a
        // segment id with another segment's translation would write one segment's text over another.
        $this->withFilesJob(function (): void {
            $this->setRequestParams([
                'id_job' => (string)self::TEST_JOB_ID,
                'password' => self::TEST_JOB_PASSWORD,
                'source' => '',
                'target' => 'o',
                'replace' => '0',
                'token' => 'tok',
                'status' => 'all',
                'matchcase' => '0',
                'exactmatch' => '0',
                'inCurrentChunkOnly' => '0',
            ]);

            $this->controller->replaceAll();

            $after = $this->translationsBySegment();

            $this->assertSame('Cia0 m0nd0', $after[self::TEST_SEGMENT_1]);
            $this->assertSame('Bu0ngi0rn0 amic0', $after[self::TEST_SEGMENT_2]);
            $this->assertSame('Arrivederci', $after[self::TEST_SEGMENT_3], 'no match => untouched');
        });
    }

    #[Test]
    public function replaceAll_commits_segments_in_the_order_the_search_returned_them(): void
    {
        // The commit order is observable: it drives the order of the replace-history events, and a
        // single undo replays them. Pins that the hydration loop preserves sid_list order rather
        // than whatever order a batched read happens to return rows in.
        $spy = new SpyFeatureSet($this->createStub(IDatabase::class));
        $this->reflector->getProperty('featureSet')->setValue($this->controller, $spy);

        $this->withFilesJob(function () use ($spy): void {
            $this->setRequestParams([
                'id_job' => (string)self::TEST_JOB_ID,
                'password' => self::TEST_JOB_PASSWORD,
                'source' => '',
                'target' => 'o',
                'replace' => '0',
                'token' => 'tok',
                'status' => 'all',
                'matchcase' => '0',
                'exactmatch' => '0',
                'inCurrentChunkOnly' => '0',
            ]);

            $searched = [];
            $this->responseMock->expects($this->once())
                ->method('json')
                ->with($this->callback(function (array $data) use (&$searched): bool {
                    $searched = array_map('intval', $data['segments']);

                    return true;
                }));

            $this->controller->replaceAll();

            $committed = array_values(array_map(
                static fn(object $e): int => (int)$e->context['translation']->id_segment,
                array_filter($spy->dispatched, static fn(object $e): bool => $e instanceof SetTranslationCommittedEvent)
            ));

            $this->assertSame([self::TEST_SEGMENT_1, self::TEST_SEGMENT_2], $searched);
            $this->assertSame($searched, $committed, 'commit order follows the search result order');
        });
    }

    /**
     * Locks segments 1 and 3 and leaves segment 2 unlocked. Segment 1 is a locked 100% match and segment 2
     * an unlocked ICE, so the result proves `locked` alone decides, whatever the match type.
     */
    private function seedLockedSegments(): void
    {
        $conn = obtainTestDatabase()->getConnection();
        $conn->exec("UPDATE segment_translations SET match_type = '100%', locked = 1 WHERE id_job = " . self::TEST_JOB_ID . " AND id_segment = " . self::TEST_SEGMENT_1);
        $conn->exec("UPDATE segment_translations SET match_type = 'ICE', locked = 0 WHERE id_job = " . self::TEST_JOB_ID . " AND id_segment = " . self::TEST_SEGMENT_2);
        $conn->exec("UPDATE segment_translations SET match_type = 'ICE', locked = 1 WHERE id_job = " . self::TEST_JOB_ID . " AND id_segment = " . self::TEST_SEGMENT_3);
    }

    #[Test]
    public function replaceAll_returns_the_locked_segments_it_replaced(): void
    {
        // The UI unlocks segments client-side only, so it needs to know which locked ones a
        // replace-all rewrote. Segment 1 is a locked 100% hit: listed. Segment 2 is an unlocked ICE
        // hit: replaced, not listed. Segment 3 is a locked segment with no "o": not a hit.
        $this->seedLockedSegments();

        $this->withFilesJob(function (): void {
            $this->setRequestParams([
                'id_job' => (string)self::TEST_JOB_ID,
                'password' => self::TEST_JOB_PASSWORD,
                'source' => '',
                'target' => 'o',
                'replace' => '0',
                'token' => 'tok',
                'status' => 'all',
                'matchcase' => '0',
                'exactmatch' => '0',
                'inCurrentChunkOnly' => '0',
                'includeLocked' => '1',
            ]);

            $this->responseMock->expects($this->once())
                ->method('json')
                ->with($this->callback(function (array $data): bool {
                    $this->assertSame([self::TEST_SEGMENT_1], $data['replaced_locked_segments']);

                    return true;
                }));

            $this->controller->replaceAll();

            $after = $this->translationsBySegment();
            $this->assertSame('Cia0 m0nd0', $after[self::TEST_SEGMENT_1]);
            $this->assertSame('Bu0ngi0rn0 amic0', $after[self::TEST_SEGMENT_2]);
        });
    }

    #[Test]
    public function replaceAll_does_not_list_a_locked_hit_whose_text_did_not_change(): void
    {
        // Replacing "o" with "o" matches segment 1 but writes nothing, so nothing is listed as replaced.
        $this->seedLockedSegments();

        $this->withFilesJob(function (): void {
            $this->setRequestParams([
                'id_job' => (string)self::TEST_JOB_ID,
                'password' => self::TEST_JOB_PASSWORD,
                'source' => '',
                'target' => 'o',
                'replace' => 'o',
                'token' => 'tok',
                'status' => 'all',
                'matchcase' => '0',
                'exactmatch' => '0',
                'inCurrentChunkOnly' => '0',
                'includeLocked' => '1',
            ]);

            $this->responseMock->expects($this->once())
                ->method('json')
                ->with($this->callback(function (array $data): bool {
                    $this->assertContains((string)self::TEST_SEGMENT_1, array_map('strval', $data['segments']));
                    $this->assertSame([], $data['replaced_locked_segments']);

                    return true;
                }));

            $this->controller->replaceAll();
        });
    }

    #[Test]
    public function replaceAll_lists_no_locked_segments_when_they_are_excluded(): void
    {
        $this->seedLockedSegments();

        $this->withFilesJob(function (): void {
            $this->setRequestParams([
                'id_job' => (string)self::TEST_JOB_ID,
                'password' => self::TEST_JOB_PASSWORD,
                'source' => '',
                'target' => 'o',
                'replace' => '0',
                'token' => 'tok',
                'status' => 'all',
                'matchcase' => '0',
                'exactmatch' => '0',
                'inCurrentChunkOnly' => '0',
                'includeLocked' => '0',
            ]);

            $this->responseMock->expects($this->once())
                ->method('json')
                ->with($this->callback(function (array $data): bool {
                    $this->assertSame([], $data['replaced_locked_segments']);

                    return true;
                }));

            $this->controller->replaceAll();

            $after = $this->translationsBySegment();
            $this->assertSame('Ciao mondo', $after[self::TEST_SEGMENT_1], 'locked excluded => untouched');
        });
    }

    /**
     * Seeds $count extra matching segments beyond the shared fixture's three, and widens the job's
     * segment range to cover them. cleanTestData() removes them: it deletes segments by file and
     * translations by job.
     *
     * @return array<int, int> the seeded segment ids, ascending
     */
    private function seedManyMatchingSegments(int $count): array
    {
        $conn = obtainTestDatabase()->getConnection();
        $base = 9999100;
        $ids = [];

        for ($i = 0; $i < $count; $i++) {
            $id = $base + $i;
            $ids[] = $id;
            $conn->exec("INSERT INTO segments (id, id_file, internal_id, segment, segment_hash, raw_word_count, show_in_cattool) VALUES ($id, " . self::TEST_FILE_ID . ", '" . (100 + $i) . "', 'source $id', 'hash_$id', 2, 1)");
            $conn->exec("INSERT INTO segment_translations (id_segment, id_job, segment_hash, translation, status, version_number, translation_date) VALUES ($id, " . self::TEST_JOB_ID . ", 'hash_$id', 'parola numero $id', 'TRANSLATED', 0, NOW())");
        }

        $conn->exec("UPDATE jobs SET job_last_segment = " . end($ids) . " WHERE id = " . self::TEST_JOB_ID);

        return $ids;
    }

    #[Test]
    public function replaceAll_keeps_search_order_across_the_daos_chunk_boundary(): void
    {
        // The DAO reads 20 ids at a time and PREPENDS each chunk to the accumulated set, so past 20
        // hits its return order is the chunks reversed. Below that boundary the batch order and the
        // search order coincide and every ordering test passes vacuously. This one seeds 21 extra
        // matches so the batch spans two chunks and the re-pick against sid_list is the only thing
        // holding the commit order: delete it and this test fails.
        $extra = $this->seedManyMatchingSegments(21);

        $spy = new SpyFeatureSet($this->createStub(IDatabase::class));
        $this->reflector->getProperty('featureSet')->setValue($this->controller, $spy);

        $this->withFilesJob(function () use ($spy, $extra): void {
            $this->setRequestParams([
                'id_job' => (string)self::TEST_JOB_ID,
                'password' => self::TEST_JOB_PASSWORD,
                'source' => '',
                'target' => 'o',
                'replace' => '0',
                'token' => 'tok',
                'status' => 'all',
                'matchcase' => '0',
                'exactmatch' => '0',
                'inCurrentChunkOnly' => '0',
            ]);

            $searched = [];
            $this->responseMock->expects($this->once())
                ->method('json')
                ->with($this->callback(function (array $data) use (&$searched): bool {
                    $searched = array_map('intval', $data['segments']);

                    return true;
                }));

            $this->controller->replaceAll();

            $committed = array_values(array_map(
                static fn(object $e): int => (int)$e->context['translation']->id_segment,
                array_filter($spy->dispatched, static fn(object $e): bool => $e instanceof SetTranslationCommittedEvent)
            ));

            $this->assertGreaterThan(20, count($searched), 'the batch has to span more than one chunk or this proves nothing');
            $this->assertSame($searched, $committed, 'commit order follows the search order across the chunk boundary');
            $this->assertContains(end($extra), $committed);
        });
    }

    #[Test]
    public function undoSegments_restores_each_row_from_its_own_historical_values(): void
    {
        $queryParams = new SearchQueryParamsStruct([
            'job' => self::TEST_JOB_ID,
            'password' => self::TEST_JOB_PASSWORD,
            'target' => 'mondo',
            'replacement' => 'universo',
            'isMatchCaseRequested' => false,
            'isExactMatchRequested' => false,
        ]);

        // Two rows, two different historical texts. A lookup that lost the row-to-segment pairing
        // would restore one segment's history onto the other and still look like it worked.
        $this->invokePrivate('undoSegments', [
            [
                ['id_segment' => self::TEST_SEGMENT_1, 'id_job' => self::TEST_JOB_ID, 'translation' => 'PRIMA UNO', 'status' => 'TRANSLATED'],
                ['id_segment' => self::TEST_SEGMENT_2, 'id_job' => self::TEST_JOB_ID, 'translation' => 'PRIMA DUE', 'status' => 'DRAFT'],
            ],
            self::TEST_JOB_ID,
            $queryParams,
            true,
        ]);

        $after = $this->translationsBySegment();
        $this->assertSame('PRIMA UNO', $after[self::TEST_SEGMENT_1]);
        $this->assertSame('PRIMA DUE', $after[self::TEST_SEGMENT_2]);

        $statuses = obtainTestDatabase()->getConnection()->query(
            "SELECT id_segment, status FROM segment_translations WHERE id_job = " . self::TEST_JOB_ID
                . " AND id_segment IN (" . self::TEST_SEGMENT_1 . ", " . self::TEST_SEGMENT_2 . ") ORDER BY id_segment"
        )->fetchAll(\PDO::FETCH_KEY_PAIR);

        $this->assertSame('TRANSLATED', $statuses[self::TEST_SEGMENT_1]);
        $this->assertSame('DRAFT', $statuses[self::TEST_SEGMENT_2], 'history replay restores the exact historical status');
    }

    #[Test]
    public function undoSegments_ignores_a_row_whose_job_does_not_match_the_segment(): void
    {
        $queryParams = new SearchQueryParamsStruct([
            'job' => self::TEST_JOB_ID,
            'password' => self::TEST_JOB_PASSWORD,
            'target' => 'mondo',
            'replacement' => 'universo',
            'isMatchCaseRequested' => false,
            'isExactMatchRequested' => false,
        ]);

        // The lookup keys on the PAIR (id_segment, id_job), not on the segment alone. A real segment
        // id carried under a foreign job must find nothing and be skipped, not fall through to this
        // job's row. The event rows carry their own id_job, so the pair is not a formality.
        $this->invokePrivate('undoSegments', [
            [['id_segment' => self::TEST_SEGMENT_1, 'id_job' => self::TEST_JOB_ID + 424242, 'translation' => 'FOREIGN', 'status' => 'DRAFT']],
            self::TEST_JOB_ID,
            $queryParams,
            true,
        ]);

        $after = $this->translationsBySegment();
        $this->assertSame('Ciao mondo', $after[self::TEST_SEGMENT_1], 'foreign job row must not touch this job');
    }

    #[Test]
    public function undoSegments_keeps_the_live_rows_own_fields_and_overrides_only_text_and_status(): void
    {
        $conn = obtainTestDatabase()->getConnection();
        $conn->exec("UPDATE segment_translations SET time_to_edit = 4321 WHERE id_job = " . self::TEST_JOB_ID . " AND id_segment = " . self::TEST_SEGMENT_1);

        $queryParams = new SearchQueryParamsStruct([
            'job' => self::TEST_JOB_ID,
            'password' => self::TEST_JOB_PASSWORD,
            'target' => 'mondo',
            'replacement' => 'universo',
            'isMatchCaseRequested' => false,
            'isExactMatchRequested' => false,
        ]);

        // A replace event stores only the text and status to put back; everything else must come
        // from the live row it is hydrated onto.
        $this->invokePrivate('undoSegments', [
            [['id_segment' => self::TEST_SEGMENT_1, 'id_job' => self::TEST_JOB_ID, 'translation' => 'PRIMA UNO', 'status' => 'TRANSLATED']],
            self::TEST_JOB_ID,
            $queryParams,
            true,
        ]);

        $row = $conn->query(
            "SELECT translation, time_to_edit, segment_hash FROM segment_translations WHERE id_job = " . self::TEST_JOB_ID . " AND id_segment = " . self::TEST_SEGMENT_1
        )->fetch(\PDO::FETCH_ASSOC);

        $this->assertSame('PRIMA UNO', $row['translation']);
        $this->assertSame(4321, (int)$row['time_to_edit'], 'live time_to_edit survives the undo');
        $this->assertSame('hash1_test_search', $row['segment_hash']);
    }

    #[Test]
    public function updateSegments_writes_each_segments_own_segment_hash(): void
    {
        $queryParams = new SearchQueryParamsStruct([
            'job' => self::TEST_JOB_ID,
            'password' => self::TEST_JOB_PASSWORD,
            'target' => 'o',
            'replacement' => '0',
            'isMatchCaseRequested' => false,
            'isExactMatchRequested' => false,
        ]);

        // segment_hash is copied off the segments row read per segment, and it is the key TM
        // propagation matches on. Two segments in one batch must each keep their own.
        $committed = $this->invokePrivate('updateSegments', [
            [
                new SegmentTranslationStruct(['id_segment' => self::TEST_SEGMENT_1, 'id_job' => self::TEST_JOB_ID, 'translation' => 'Ciao mondo', 'status' => 'TRANSLATED']),
                new SegmentTranslationStruct(['id_segment' => self::TEST_SEGMENT_2, 'id_job' => self::TEST_JOB_ID, 'translation' => 'Buongiorno amico', 'status' => 'TRANSLATED']),
            ],
            self::TEST_JOB_ID,
            $queryParams,
        ]);

        $this->assertCount(2, $committed);

        $hashes = obtainTestDatabase()->getConnection()->query(
            "SELECT id_segment, segment_hash FROM segment_translations WHERE id_job = " . self::TEST_JOB_ID
                . " AND id_segment IN (" . self::TEST_SEGMENT_1 . ", " . self::TEST_SEGMENT_2 . ")"
        )->fetchAll(\PDO::FETCH_KEY_PAIR);

        $this->assertSame('hash1_test_search', $hashes[self::TEST_SEGMENT_1]);
        $this->assertSame('hash2_test_search', $hashes[self::TEST_SEGMENT_2]);
    }
}
