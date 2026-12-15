<?php

namespace Matecat\Core\Controllers;

use Controller\API\App\GetSegmentsController;
use InvalidArgumentException;
use Klein\Request;
use Klein\Response;
use Matecat\TestHelpers\AbstractTest;
use Model\FeaturesBase\FeatureSet;
use Model\DataAccess\IDatabase;
use Model\Files\FilesMetadataMarshaller;
use Model\Files\MetadataDao as FilesMetadataDao;
use Model\Jobs\JobStruct;
use Model\Jobs\MetadataDao as JobMetadataDao;
use Model\Projects\MetadataDao as ProjectMetadataDao;
use Model\Projects\MetadataStruct;
use Model\Projects\ProjectStruct;
use Model\Segments\ContextStruct;
use Model\Segments\SegmentDao;
use Model\Segments\SegmentMetadataDao;
use Model\Segments\SegmentUIStruct;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;

/**
 * Testable subclass: skips constructor validators, overrides DB-dependent
 * helpers so unit tests never hit the database.
 */
class TestableGetSegmentsController extends GetSegmentsController
{
    public ?JobStruct $fakeJob = null;
    public ?SegmentDao $fakeSegmentDao = null;
    public ?ProjectMetadataDao $fakeProjectMetadataDao = null;
    public ?FilesMetadataDao $fakeFilesMetadataDao = null;
    public ?JobMetadataDao $fakeJobMetadataDao = null;
    public ?SegmentMetadataDao $fakeSegmentMetadataDao = null;

    public const string AS_OF = '2026-12-15 10:00:00.123456';

    /** @var list<string> the reads of segments(), in order: 'clock', 'rows' */
    public array $reads = [];

    public function __construct()
    {
    }

    protected function readAsOf(): string
    {
        $this->reads[] = 'clock';

        return self::AS_OF;
    }

    public function callValidateTheRequest(): array
    {
        return $this->validateTheRequest();
    }

    protected function findJob(int $jid, string $password): JobStruct
    {
        return $this->fakeJob ?? throw new \RuntimeException('fakeJob not set');
    }

    protected function createSegmentDao(): SegmentDao
    {
        return $this->fakeSegmentDao ?? new SegmentDao(obtainTestDatabase());
    }

    protected function createProjectMetadataDao(): ProjectMetadataDao
    {
        return $this->fakeProjectMetadataDao ?? new ProjectMetadataDao(obtainTestDatabase());
    }

    protected function createFilesMetadataDao(): FilesMetadataDao
    {
        return $this->fakeFilesMetadataDao ?? new FilesMetadataDao(obtainTestDatabase());
    }

    protected function createJobMetadataDao(): JobMetadataDao
    {
        return $this->fakeJobMetadataDao ?? new JobMetadataDao(obtainTestDatabase());
    }

    /** @var array<int, mixed>|null */
    public ?array $fakeNotes = null;

    /** @var array<int, mixed>|null */
    public ?array $fakeContexts = null;

    protected function prepareNotes(array $segments): array
    {
        return $this->fakeNotes ?? parent::prepareNotes($segments);
    }

    protected function getContextGroups(array $segments): array
    {
        return $this->fakeContexts ?? parent::getContextGroups($segments);
    }

    protected function createSegmentMetadataDao(): SegmentMetadataDao
    {
        return $this->fakeSegmentMetadataDao ?? new SegmentMetadataDao(obtainTestDatabase());
    }
}

/**
 * Minimal subclass that does NOT override prepareNotes / getContextGroups,
 * so we can test the real empty-array path.
 */
class DirectGetSegmentsController extends GetSegmentsController
{
    public function __construct()
    {
    }

}

class GetSegmentsControllerTest extends AbstractTest
{
    private TestableGetSegmentsController $controller;
    private ReflectionClass $reflector;
    private Request $requestStub;
    private Response $responseMock;

    protected function setUp(): void
    {
        parent::setUp();

        $this->controller = new TestableGetSegmentsController();
        $this->reflector  = new ReflectionClass(GetSegmentsController::class);

        $this->requestStub  = $this->createStub(Request::class);
        $this->responseMock = $this->createStub(Response::class);

        $reqProp = $this->reflector->getProperty('request');
        $reqProp->setValue($this->controller, $this->requestStub);

        $resProp = $this->reflector->getProperty('response');
        $resProp->setValue($this->controller, $this->responseMock);
    }

    // ─── validateTheRequest ──────────────────────────────────────────

    #[Test]
    public function validateTheRequest_returns_shaped_array_on_valid_input(): void
    {
        $this->stubRequestParams([
            'jid'      => '42',
            'step'     => '20',
            'segment'  => '100',
            'password' => 'abc123',
            'where'    => 'after',
        ]);

        $result = $this->controller->callValidateTheRequest();

        self::assertSame(42, $result['jid']);
        self::assertSame('100', $result['id_segment']);
        self::assertSame('abc123', $result['password']);
        self::assertSame('after', $result['where']);
        self::assertSame(20, $result['step']);
    }

    #[Test]
    public function validateTheRequest_throws_on_missing_jid(): void
    {
        $this->stubRequestParams([
            'password' => 'x',
            'segment'  => '1',
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionCode(-1);
        $this->controller->callValidateTheRequest();
    }

    #[Test]
    public function validateTheRequest_throws_on_missing_password(): void
    {
        $this->stubRequestParams([
            'jid'     => '1',
            'segment' => '1',
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionCode(-2);
        $this->controller->callValidateTheRequest();
    }

    #[Test]
    public function validateTheRequest_throws_on_missing_segment(): void
    {
        $this->stubRequestParams([
            'jid'      => '1',
            'password' => 'x',
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionCode(-3);
        $this->controller->callValidateTheRequest();
    }

    #[Test]
    public function validateTheRequest_caps_step_at_max(): void
    {
        $this->stubRequestParams([
            'jid'      => '1',
            'step'     => '999',
            'segment'  => '1',
            'password' => 'x',
            'where'    => 'after',
        ]);

        $result = $this->controller->callValidateTheRequest();

        self::assertSame(GetSegmentsController::MAX_PER_PAGE, $result['step']);
    }

    #[Test]
    public function validateTheRequest_where_defaults_to_null_when_empty(): void
    {
        $this->stubRequestParams([
            'jid'      => '1',
            'step'     => '10',
            'segment'  => '1',
            'password' => 'x',
        ]);

        $result = $this->controller->callValidateTheRequest();

        self::assertNull($result['where']);
    }

    #[Test]
    public function validateTheRequest_step_defaults_to_zero_when_missing(): void
    {
        $this->stubRequestParams([
            'jid'      => '1',
            'segment'  => '1',
            'password' => 'x',
            'where'    => 'center',
        ]);

        $result = $this->controller->callValidateTheRequest();

        self::assertSame(0, $result['step']);
    }

    #[Test]
    public function validateTheRequest_casts_jid_to_int(): void
    {
        $this->stubRequestParams([
            'jid'      => '123',
            'step'     => '5',
            'segment'  => '50',
            'password' => 'pass',
            'where'    => 'before',
        ]);

        $result = $this->controller->callValidateTheRequest();

        self::assertIsInt($result['jid']);
        self::assertSame(123, $result['jid']);
    }

    #[Test]
    public function validateTheRequest_casts_step_to_int(): void
    {
        $this->stubRequestParams([
            'jid'      => '1',
            'step'     => '15',
            'segment'  => '1',
            'password' => 'x',
            'where'    => 'after',
        ]);

        $result = $this->controller->callValidateTheRequest();

        self::assertIsInt($result['step']);
        self::assertSame(15, $result['step']);
    }

    #[Test]
    public function validateTheRequest_where_is_before(): void
    {
        $this->stubRequestParams([
            'jid'      => '1',
            'step'     => '10',
            'segment'  => '1',
            'password' => 'x',
            'where'    => 'before',
        ]);

        $result = $this->controller->callValidateTheRequest();

        self::assertSame('before', $result['where']);
    }

    #[Test]
    public function validateTheRequest_step_at_boundary_not_capped(): void
    {
        $this->stubRequestParams([
            'jid'      => '1',
            'step'     => '200',
            'segment'  => '1',
            'password' => 'x',
            'where'    => 'after',
        ]);

        $result = $this->controller->callValidateTheRequest();

        self::assertSame(200, $result['step']);
    }

    // ─── prepareNotes ────────────────────────────────────────────────

    #[Test]
    public function prepareNotes_returns_empty_array_when_no_segments(): void
    {
        $controller = new DirectGetSegmentsController();
        $reflector  = new ReflectionClass(GetSegmentsController::class);
        $method     = $reflector->getMethod('prepareNotes');

        $result = $method->invoke($controller, []);

        self::assertSame([], $result);
    }

    // ─── getContextGroups ────────────────────────────────────────────

    #[Test]
    public function getContextGroups_returns_empty_array_when_no_segments(): void
    {
        $controller = new DirectGetSegmentsController();
        $reflector  = new ReflectionClass(GetSegmentsController::class);
        $method     = $reflector->getMethod('getContextGroups');

        $result = $method->invoke($controller, []);

        self::assertSame([], $result);
    }

    // ─── attachNotes ─────────────────────────────────────────────────

    #[Test]
    public function attachNotes_sets_null_when_no_matching_note(): void
    {
        $segment = new SegmentUIStruct();
        $segment->sid = 999;

        $this->setFeatureSet();
        $this->callPrivate('attachNotes', $segment, []);

        self::assertNull($segment['notes']);
    }

    #[Test]
    public function attachNotes_attaches_matching_notes(): void
    {
        $segment = new SegmentUIStruct();
        $segment->sid = 42;

        $notes          = [['id' => 1, 'note' => 'Test note']];
        $segment_notes  = [42 => $notes];

        $this->setFeatureSet();
        $this->callPrivate('attachNotes', $segment, $segment_notes);

        self::assertSame($notes, $segment['notes']);
    }

    #[Test]
    public function attachNotes_dispatches_filter_event(): void
    {
        $segment = new SegmentUIStruct();
        $segment->sid = 10;

        $notes         = [['id' => 5, 'note' => 'Hello']];
        $segment_notes = [10 => $notes];

        $featureSet = $this->createMock(FeatureSet::class);
        $featureSet->expects(self::once())->method('dispatch')
            ->willReturnArgument(0);
        $this->setFeatureSetInstance($featureSet);

        $this->callPrivate('attachNotes', $segment, $segment_notes);

        self::assertSame($notes, $segment['notes']);
    }

    // ─── attachContexts ──────────────────────────────────────────────

    #[Test]
    public function attachContexts_sets_null_when_no_matching_context(): void
    {
        $segment = new SegmentUIStruct();
        $segment->sid = 999;

        $this->callPrivate('attachContexts', $segment, []);

        self::assertNull($segment['context_groups']);
    }

    #[Test]
    public function attachContexts_attaches_matching_context(): void
    {
        $segment = new SegmentUIStruct();
        $segment->sid = 42;

        $ctx = new ContextStruct(['id_segment' => 42, 'context_json' => '{}']);
        $contexts = [42 => $ctx];

        $this->callPrivate('attachContexts', $segment, $contexts);

        self::assertSame($ctx, $segment['context_groups']);
    }

    // ─── constants ───────────────────────────────────────────────────

    #[Test]
    public function default_per_page_constant(): void
    {
        self::assertSame(40, GetSegmentsController::DEFAULT_PER_PAGE);
    }

    #[Test]
    public function max_per_page_constant(): void
    {
        self::assertSame(200, GetSegmentsController::MAX_PER_PAGE);
    }

    /**
     * The real clock: the database's, to the microsecond, as SegmentsUpdatedMessage stamps it.
     */
    #[Test]
    public function readAsOf_reads_the_database_clock_to_the_microsecond(): void
    {
        $controller = new DirectGetSegmentsController();
        $this->reflector->getProperty('database')->setValue($controller, obtainTestDatabase());

        $asOf = $this->reflector->getMethod('readAsOf')->invoke($controller);

        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\.\d{6}$/', $asOf);
    }

    /**
     * A database whose transaction runs its work, and records that it did, as the real scope does.
     */
    private function transactionalDatabase(): IDatabase
    {
        $database = $this->createStub(IDatabase::class);
        $database->method('transaction')->willReturnCallback(function (callable $work): mixed {
            $this->controller->reads[] = 'transaction';

            return $work();
        });

        return $database;
    }

    // ─── segments (empty data path) ──────────────────────────────────

    #[Test]
    public function segments_returns_empty_files_when_no_data(): void
    {
        $this->stubRequestParams([
            'jid'      => '10',
            'step'     => '20',
            'segment'  => '100',
            'password' => 'pw',
            'where'    => 'after',
        ]);

        $job = $this->createStub(JobStruct::class);
        $job->id       = 10;
        $job->password = 'pw';
        $job->source   = 'en-US';
        $job->target   = 'it-IT';

        $project = $this->createStub(ProjectStruct::class);
        $project->id = 1;
        $job->method('getProject')->willReturn($project);

        $this->controller->fakeJob = $job;

        $segmentDao = $this->createStub(SegmentDao::class);
        $pageArguments = null;
        $segmentDao->method('getPaginationSegments')->willReturnCallback(function (...$arguments) use (&$pageArguments): array {
            $this->controller->reads[] = 'rows';
            $pageArguments = $arguments;

            return [];
        });
        $this->controller->fakeSegmentDao = $segmentDao;

        $icuStruct = $this->createStub(MetadataStruct::class);
        $projectMetaDao = $this->createStub(ProjectMetadataDao::class);
        $projectMetaDao->method('setCacheTTL')->willReturn($projectMetaDao);
        $projectMetaDao->method('getValue')->willReturn(null);
        $this->controller->fakeProjectMetadataDao = $projectMetaDao;

        $filesMetaDao = $this->createStub(FilesMetadataDao::class);
        $filesMetaDao->method('setCacheTTL')->willReturn($filesMetaDao);
        $this->controller->fakeFilesMetadataDao = $filesMetaDao;

        $segmentMetaDao = $this->createStub(SegmentMetadataDao::class);
        $segmentMetaDao->method('getAllInRange')->willReturn([]);
        $this->controller->fakeSegmentMetadataDao = $segmentMetaDao;

        $this->setFeatureSet();

        $dbProp = $this->reflector->getProperty('database');
        $dbProp->setValue($this->controller, $this->transactionalDatabase());

        $captured = null;
        $responseMock = $this->createMock(Response::class);
        $responseMock->expects(self::once())
            ->method('json')
            ->willReturnCallback(function ($data) use (&$captured, $responseMock) {
                $captured = $data;

                return $responseMock;
            });

        $resProp = $this->reflector->getProperty('response');
        $resProp->setValue($this->controller, $responseMock);

        $this->controller->segments();

        self::assertIsArray($captured);
        self::assertArrayHasKey('data', $captured);
        self::assertSame([], $captured['data']['files']);
        self::assertSame('after', $captured['data']['where']);
        // The tab compares the live events' as_of with it: it must be read before the rows, so an
        // event committed in between is newer, never older, than what the tab holds.
        self::assertSame(TestableGetSegmentsController::AS_OF, $captured['data']['as_of']);
        // Both inside one transaction, which routes them to the primary.
        self::assertSame(['transaction', 'clock', 'rows'], $this->controller->reads);
        // The page is asked for with the editor's columns: edit distance and version number.
        self::assertSame(
            [$job, 20, 100, 'after', ['optional_fields' => ['st.edit_distance', 'st.version_number']]],
            $pageArguments,
        );
    }

    /**
     * The file context URL is read once per file at a 24h TTL, and that TTL has to travel as the
     * read's own argument: `Files\MetadataDao::get()` declares `int $ttl = 0` and calls
     * `setCacheTTL($ttl)` itself, so a TTL chained onto the DAO is overwritten with 0 and the read
     * caches nothing.
     */
    #[Test]
    public function segments_reads_the_file_context_url_with_the_ttl_as_an_argument(): void
    {
        $this->stubRequestParams([
            'jid'      => '10',
            'step'     => '20',
            'segment'  => '100',
            'password' => 'pw',
            'where'    => 'after',
        ]);

        $job = $this->createStub(JobStruct::class);
        $job->id       = 10;
        $job->password = 'pw';
        $job->source   = 'en-US';
        $job->target   = 'it-IT';

        $project = $this->createStub(ProjectStruct::class);
        $project->id = 1;
        $job->method('getProject')->willReturn($project);

        $this->controller->fakeJob = $job;

        $segmentDao = $this->createStub(SegmentDao::class);
        $segmentDao->method('getPaginationSegments')->willReturn([self::segmentRow()]);
        $this->controller->fakeSegmentDao = $segmentDao;

        $this->controller->fakeNotes    = [];
        $this->controller->fakeContexts = [];

        $projectMetaDao = $this->createStub(ProjectMetadataDao::class);
        $projectMetaDao->method('setCacheTTL')->willReturn($projectMetaDao);
        $projectMetaDao->method('getValue')->willReturn(null);
        $this->controller->fakeProjectMetadataDao = $projectMetaDao;

        $filesMetaDao = $this->createMock(FilesMetadataDao::class);
        $filesMetaDao->expects(self::never())->method('setCacheTTL');
        $filesMetaDao->expects(self::once())
            ->method('get')
            ->with(1, 7, FilesMetadataMarshaller::CONTEXT_URL->value, null, 60 * 60 * 24)
            ->willReturn(null);
        $this->controller->fakeFilesMetadataDao = $filesMetaDao;

        $jobMetaDao = $this->createStub(JobMetadataDao::class);
        $jobMetaDao->method('getSubfilteringCustomHandlers')->willReturn([]);
        $this->controller->fakeJobMetadataDao = $jobMetaDao;

        $segmentMetaDao = $this->createStub(SegmentMetadataDao::class);
        $segmentMetaDao->method('getAllInRange')->willReturn([]);
        $this->controller->fakeSegmentMetadataDao = $segmentMetaDao;

        $this->setFeatureSet();

        $dbProp = $this->reflector->getProperty('database');
        $dbProp->setValue($this->controller, $this->transactionalDatabase());

        $captured     = null;
        $responseMock = $this->createMock(Response::class);
        $responseMock->expects(self::once())
            ->method('json')
            ->willReturnCallback(function ($data) use (&$captured, $responseMock) {
                $captured = $data;

                return $responseMock;
            });

        $resProp = $this->reflector->getProperty('response');
        $resProp->setValue($this->controller, $responseMock);

        $this->controller->segments();

        self::assertIsArray($captured);
        self::assertArrayHasKey(7, $captured['data']['files']);
        self::assertCount(1, $captured['data']['files'][7]['segments']);
    }

    /**
     * The editor page reads the metadata of exactly its own segment range, uncached: the rows
     * decide whether a segment can be edited.
     */
    #[Test]
    public function segments_reads_segment_metadata_for_the_page_range(): void
    {
        $this->stubRequestParams([
            'jid'      => '10',
            'step'     => '20',
            'segment'  => '100',
            'password' => 'pw',
            'where'    => 'after',
        ]);

        $job = $this->createStub(JobStruct::class);
        $job->id       = 10;
        $job->password = 'pw';
        $job->source   = 'en-US';
        $job->target   = 'it-IT';

        $project = $this->createStub(ProjectStruct::class);
        $project->id = 1;
        $job->method('getProject')->willReturn($project);

        $this->controller->fakeJob = $job;

        $segmentDao = $this->createStub(SegmentDao::class);
        $segmentDao->method('getPaginationSegments')->willReturn([self::segmentRow()]);
        $this->controller->fakeSegmentDao = $segmentDao;

        $this->controller->fakeNotes    = [];
        $this->controller->fakeContexts = [];

        $projectMetaDao = $this->createStub(ProjectMetadataDao::class);
        $projectMetaDao->method('setCacheTTL')->willReturn($projectMetaDao);
        $projectMetaDao->method('getValue')->willReturn(null);
        $this->controller->fakeProjectMetadataDao = $projectMetaDao;

        $filesMetaDao = $this->createStub(FilesMetadataDao::class);
        $filesMetaDao->method('get')->willReturn(null);
        $this->controller->fakeFilesMetadataDao = $filesMetaDao;

        $jobMetaDao = $this->createStub(JobMetadataDao::class);
        $jobMetaDao->method('getSubfilteringCustomHandlers')->willReturn([]);
        $this->controller->fakeJobMetadataDao = $jobMetaDao;

        $segmentMetaDao = $this->createMock(SegmentMetadataDao::class);
        $segmentMetaDao->expects(self::once())
            ->method('getAllInRange')
            ->with(55, 55)
            ->willReturn([]);
        $this->controller->fakeSegmentMetadataDao = $segmentMetaDao;

        $this->setFeatureSet();

        $dbProp = $this->reflector->getProperty('database');
        $dbProp->setValue($this->controller, $this->transactionalDatabase());

        $responseMock = $this->createMock(Response::class);
        $responseMock->expects(self::once())->method('json')->with(self::callback(static function (array $result): bool {
            // Rendered by SegmentRenderer: the missing chunk lengths are filled in.
            $seg = $result['data']['files'][7]['segments'][0];
            self::assertSame([], $seg['source_chunk_lengths']);
            self::assertSame(['len' => [0], 'statuses' => ['DRAFT']], $seg['target_chunk_lengths']);

            return true;
        }));

        $resProp = $this->reflector->getProperty('response');
        $resProp->setValue($this->controller, $responseMock);

        $this->controller->segments();
    }

    /**
     * One row of the pagination read, carrying only the columns the loop touches.
     *
     */
    private static function segmentRow(): SegmentUIStruct
    {
        return new SegmentUIStruct([
            'sid'                  => '55',
            'id_file'              => 7,
            'jid'                  => 10,
            'filename'             => 'file.txt',
            'segment'              => 'hello',
            'translation'          => 'ciao',
            'time_to_edit'         => 0,
            'source_chunk_lengths' => null,
            'target_chunk_lengths' => null,
            'data_ref_map'         => null,
        ]);
    }

    // ─── prepareNotes / getContextGroups (non-empty path) ────────────

    #[Test]
    public function prepareNotes_queries_dao_when_segments_not_empty(): void
    {
        $controller = new DirectGetSegmentsController();
        $dbProp     = $this->reflector->getProperty('database');
        $dbProp->setValue($controller, obtainTestDatabase());

        $reflector = new ReflectionClass(GetSegmentsController::class);
        $method    = $reflector->getMethod('prepareNotes');

        $segments = [
            ['sid' => 9_947_001],
            ['sid' => 9_947_002],
        ];

        $result = $method->invoke($controller, $segments);

        self::assertIsArray($result);
    }

    #[Test]
    public function getContextGroups_queries_dao_when_segments_not_empty(): void
    {
        $controller = new DirectGetSegmentsController();
        $dbProp     = $this->reflector->getProperty('database');
        $dbProp->setValue($controller, obtainTestDatabase());

        $reflector = new ReflectionClass(GetSegmentsController::class);
        $method    = $reflector->getMethod('getContextGroups');

        $segments = [
            ['sid' => 9_947_001],
            ['sid' => 9_947_002],
        ];

        $result = $method->invoke($controller, $segments);

        self::assertIsArray($result);
    }

    // ─── DAO factory methods ─────────────────────────────────────────

    #[Test]
    public function findJob_returns_job_via_real_job_dao(): void
    {
        $controller = new DirectGetSegmentsController();
        $dbProp     = $this->reflector->getProperty('database');
        $dbProp->setValue($controller, obtainTestDatabase());

        $reflector = new ReflectionClass(GetSegmentsController::class);
        $method    = $reflector->getMethod('findJob');

        $this->expectException(\Model\Exceptions\NotFoundException::class);
        $method->invoke($controller, 9_947_003, 'nonexistent-password');
    }

    #[Test]
    public function createSegmentDao_returns_segment_dao_instance(): void
    {
        $controller = new DirectGetSegmentsController();
        $dbProp     = $this->reflector->getProperty('database');
        $dbProp->setValue($controller, obtainTestDatabase());

        $reflector = new ReflectionClass(GetSegmentsController::class);
        $method    = $reflector->getMethod('createSegmentDao');

        $result = $method->invoke($controller);

        self::assertInstanceOf(SegmentDao::class, $result);
    }

    #[Test]
    public function createProjectMetadataDao_returns_project_metadata_dao_instance(): void
    {
        $controller = new DirectGetSegmentsController();
        $dbProp     = $this->reflector->getProperty('database');
        $dbProp->setValue($controller, obtainTestDatabase());

        $reflector = new ReflectionClass(GetSegmentsController::class);
        $method    = $reflector->getMethod('createProjectMetadataDao');

        $result = $method->invoke($controller);

        self::assertInstanceOf(ProjectMetadataDao::class, $result);
    }

    #[Test]
    public function createFilesMetadataDao_returns_files_metadata_dao_instance(): void
    {
        $controller = new DirectGetSegmentsController();
        $dbProp     = $this->reflector->getProperty('database');
        $dbProp->setValue($controller, obtainTestDatabase());

        $reflector = new ReflectionClass(GetSegmentsController::class);
        $method    = $reflector->getMethod('createFilesMetadataDao');

        $result = $method->invoke($controller);

        self::assertInstanceOf(FilesMetadataDao::class, $result);
    }

    #[Test]
    public function createJobMetadataDao_returns_job_metadata_dao_instance(): void
    {
        $controller = new DirectGetSegmentsController();
        $dbProp     = $this->reflector->getProperty('database');
        $dbProp->setValue($controller, obtainTestDatabase());

        $reflector = new ReflectionClass(GetSegmentsController::class);
        $method    = $reflector->getMethod('createJobMetadataDao');

        $result = $method->invoke($controller);

        self::assertInstanceOf(JobMetadataDao::class, $result);
    }

    #[Test]
    public function createSegmentMetadataDao_returns_segment_metadata_dao_instance(): void
    {
        $controller = new DirectGetSegmentsController();
        $dbProp     = $this->reflector->getProperty('database');
        $dbProp->setValue($controller, obtainTestDatabase());

        $reflector = new ReflectionClass(GetSegmentsController::class);
        $method    = $reflector->getMethod('createSegmentMetadataDao');

        $result = $method->invoke($controller);

        self::assertInstanceOf(SegmentMetadataDao::class, $result);
    }

    // ─── helpers ─────────────────────────────────────────────────────

    private function stubRequestParams(array $params): void
    {
        $this->requestStub
            ->method('param')
            ->willReturnCallback(static fn(string $key) => $params[$key] ?? null);
    }

    private function callPrivate(string $method, mixed ...$args): mixed
    {
        $m = $this->reflector->getMethod($method);

        return $m->invoke($this->controller, ...$args);
    }

    private function setFeatureSet(): void
    {
        $featureSet = $this->createStub(FeatureSet::class);
        $this->setFeatureSetInstance($featureSet);
    }

    private function setFeatureSetInstance(FeatureSet $featureSet): void
    {
        $fsProp = $this->reflector->getProperty('featureSet');
        $fsProp->setValue($this->controller, $featureSet);
    }
}
