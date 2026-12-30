<?php

namespace Matecat\Core\Model\JobSplitMerge;

use ArrayObject;
use Exception;
use Matecat\TestHelpers\AbstractTest;
use Model\DataAccess\IDatabase;
use Model\FeaturesBase\FeatureSet;
use Model\FeaturesBase\Hook\Event\Run\PostJobMergedEvent;
use Model\FeaturesBase\Hook\Event\Run\PostJobSplittedEvent;
use Model\Jobs\JobDao;
use Model\Jobs\JobsMetadataMarshaller;
use Model\Jobs\JobStruct;
use Model\Translators\JobsTranslatorsDao;
use Model\Jobs\MetadataDao as JobsMetadataDao;
use Model\JobSplitMerge\SplitMergeProjectData;
use Model\Projects\MetadataDao;
use Model\Projects\ProjectDao;
use Model\Projects\ProjectStruct;
use Model\Translators\TranslatorsModel;
use Model\WordCount\CounterModel;
use PDOStatement;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use RuntimeException;
use Utils\Logger\MatecatLogger;
use Utils\Shop\Cart;
use Model\Translators\JobsTranslatorsStruct;
use Model\Users\UserStruct;
use Model\Translations\WarningDao;
use Throwable;
use Utils\AsyncTasks\Workers\JobsWorker;

/**
 * Step 12 — Tests for JobSplitMergeService::splitJob() and mergeALL()
 *
 * These methods are now testable via constructor injection and protected
 * factory methods on JobSplitMergeService.
 */
#[AllowMockObjectsWithoutExpectations]
class SplitJobMergeTest extends AbstractTest
{
    private TestableJobSplitMergeService $service;
    private IDatabase&MockObject $dbHandler;
    private FeatureSet&MockObject $features;
    private JobDao&MockObject $jobDaoMock;
    private Cart&MockObject $cartMock;
    private CounterModel&MockObject $counterModelMock;
    private JobsMetadataDao&MockObject $jobsMetadataDaoMock;
    private MatecatLogger&Stub $logger;

    /** @var string[] The order in which the cart and the transaction scope were reached */
    private array $callOrder = [];

    /** @var list<int> */
    private array $evictedWarningsJobIds = [];

    /** How many workers were queued when the transaction scope returned, null if no scope ran. */
    private ?int $enqueuedWhenScopeClosed = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->callOrder = [];
        $this->enqueuedWhenScopeClosed = null;

        $this->dbHandler = $this->createMock(IDatabase::class);
        $this->features  = $this->createMock(FeatureSet::class);
        $this->logger    = $this->createStub(MatecatLogger::class);

        // Allow JobsTranslatorsDao (used inline in mergeALL) to prepare+execute without a real DB.
        $pdoStmt = $this->createStub(\PDOStatement::class);
        $pdoStmt->queryString = '';
        $pdoStmt->method('execute')->willReturn(true);
        $pdoStmt->method('fetchAll')->willReturn([]);
        $pdoStmt->method('fetch')->willReturn(false);
        $pdo = $this->createStub(\PDO::class);
        $pdo->method('prepare')->willReturn($pdoStmt);
        $this->dbHandler->method('getConnection')->willReturn($pdo);

        // An unconfigured transaction() returns null without ever calling its argument, which would
        // leave the whole body of applySplit() and mergeALL() unrun and every assertion below testing
        // nothing. Running it inline reproduces the single-scope behaviour; the nesting and rollback
        // contract belongs to TransactionScopeTest, which runs against a real connection. The marker
        // records when the scope opened, so the tests can pin what happens outside it.
        $this->dbHandler->method('transaction')->willReturnCallback(function (callable $work) {
            $this->callOrder[] = 'transaction';

            $result = $work();
            $this->enqueuedWhenScopeClosed = count($this->service->getEnqueuedWorkers());

            return $result;
        });

        // Same reasoning for the queue: the merge registers its credential sweep on it from inside the
        // scope, so an unconfigured onCommit() would swallow the sweep entirely.
        $this->dbHandler->method('onCommit')->willReturnCallback(static fn(callable $callback) => $callback());

        $this->service = new TestableJobSplitMergeService($this->dbHandler, $this->features, $this->logger);

        $this->jobDaoMock = $this->createMock(JobDao::class);
        $this->service->setJobDao($this->jobDaoMock);

        $warningDao = $this->createStub(WarningDao::class);
        $warningDao->method('destroyCachesByJobId')->willReturnCallback(function (int $jobId): void {
            $this->evictedWarningsJobIds[] = $jobId;
        });
        $this->service->setWarningDao($warningDao);

        $this->cartMock = $this->createMock(Cart::class);
        $this->service->setCart($this->cartMock);

        $this->counterModelMock = $this->createMock(CounterModel::class);
        $this->service->setCounterModel($this->counterModelMock);

        $this->jobsMetadataDaoMock = $this->createMock(JobsMetadataDao::class);
        $this->service->setJobsMetadataDao($this->jobsMetadataDaoMock);

        $projectDaoMock = $this->createMock(ProjectDao::class);
        $this->service->setProjectDao($projectDaoMock);

        // Default: no translator on the job being split
        $translatorModel = $this->createMock(TranslatorsModel::class);
        $translatorModel->method('getTranslator')->willReturn(null);
        $this->service->setTranslatorsModel($translatorModel);

        // Deterministic random strings
        $this->service->setRandomStrings(['pass_chunk2', 'pass_chunk3', 'pass_chunk4']);
    }

    // ── Helper: create a standard JobStruct for splitting ──

    private function makeJobToSplit(): JobStruct
    {
        $job = new JobStruct();
        $job->id = 100;
        $job->password = 'origpass';
        $job->id_project = 999;
        $job->job_first_segment = 1;
        $job->job_last_segment = 100;
        $job->source = 'en-US';
        $job->target = 'it-IT';
        $job->standard_analysis_wc = 500;
        $job->total_raw_wc = 600;
        $job->avg_post_editing_effort = 75;
        $job->total_time_to_edit = 3600;
        $job->create_date = '2025-01-01 00:00:00';
        $job->last_opened_segment = 1;
        $job->tm_keys = '[]';

        return $job;
    }

    /**
     * Helper: build a SplitMergeProjectData for splitJob with split_result pre-populated.
     */
    private function makeSplitProjectStructure(array $chunks = []): SplitMergeProjectData
    {
        $data = new SplitMergeProjectData(999);
        $data->jobToSplit     = 100;
        $data->jobToSplitPass = 'origpass';
        $data->splitResult    = new ArrayObject([
            'job_first_segment' => 1,
            'chunks'            => $chunks,
        ]);

        return $data;
    }

    private function makeTwoChunks(): array
    {
        return [
            [
                'segment_start'       => 1,
                'segment_end'         => 50,
                'last_opened_segment' => 1,
                'standard_word_count' => 250,
                'raw_word_count'      => 300,
                'eq_word_count'       => 200,
            ],
            [
                'segment_start'       => 51,
                'segment_end'         => 100,
                'last_opened_segment' => 51,
                'standard_word_count' => 250,
                'raw_word_count'      => 300,
                'eq_word_count'       => 200,
            ],
        ];
    }

    /**
     * Three chunks, so a test can tell "every chunk after the first" from "the second chunk".
     */
    private function makeThreeChunks(): array
    {
        return [
            [
                'segment_start'       => 1,
                'segment_end'         => 33,
                'last_opened_segment' => 1,
                'standard_word_count' => 160,
                'raw_word_count'      => 200,
                'eq_word_count'       => 130,
            ],
            [
                'segment_start'       => 34,
                'segment_end'         => 66,
                'last_opened_segment' => 34,
                'standard_word_count' => 160,
                'raw_word_count'      => 200,
                'eq_word_count'       => 130,
            ],
            [
                'segment_start'       => 67,
                'segment_end'         => 100,
                'last_opened_segment' => 67,
                'standard_word_count' => 160,
                'raw_word_count'      => 200,
                'eq_word_count'       => 130,
            ],
        ];
    }

    private function setupSplitJobStubs(): void
    {
        $jobToSplit = $this->makeJobToSplit();
        $this->service->setJobByIdAndPassword($jobToSplit);

        // ProjectStruct for cache invalidation (avoids DB call via getProject())
        $projectStruct = new ProjectStruct();
        $projectStruct->id = 999;
        $projectStruct->password = 'projpass';
        $this->service->setProjectForCacheInvalidation($projectStruct);

        // Mock the PDOStatement returned by getSplitJobPreparedStatement
        $stmt = $this->createMock(PDOStatement::class);
        $this->jobDaoMock->method('getSplitJobPreparedStatement')->willReturn($stmt);

        // rowCount returns 1 (success) for inserts
        $this->dbHandler->method('rowCount')->willReturn(1);
    }

    // ────────────────────────────────────────────────────────────────
    // splitJob tests
    // ────────────────────────────────────────────────────────────────

    /**
     * @throws Exception
     */
    #[Test]
    public function splitJobUpdatesFirstChunkWordCounts(): void
    {
        $this->setupSplitJobStubs();
        $chunks = $this->makeTwoChunks();
        $ps = $this->makeSplitProjectStructure($chunks);

        $this->jobDaoMock->expects($this->once())
            ->method('updateStdWcAndTotalWc')
            ->with(100, 'origpass', 250, 300);

        $this->service->splitJob($ps, new UserStruct(['uid' => 987, 'email' => 'actor@example.org']));
    }

    /**
     * The usual split: the first chunk keeps the id and password it had, so the translator working
     * on it carries on with a link that still resolves — to a smaller piece, the rest being free to
     * hand to somebody else. Telling them would be noise, and the only way to tell them would be to
     * rotate the password that currently works.
     *
     * @throws Exception
     */
    #[Test]
    public function splitJobLeavesTheTranslatorAloneWhenTheirLinkStillWorks(): void
    {
        $this->setupSplitJobStubs();

        $translators = $this->createMock(TranslatorsModel::class);
        $translators->method('getTranslator')->willReturn(new JobsTranslatorsStruct([
            'email' => 'translator@example.org',
            'delivery_date' => '2026-09-01 12:00:00',
            'job_owner_timezone' => 2.0,
        ]));
        $translators->expects($this->never())->method('update');
        $this->service->setTranslatorsModel($translators);

        $ps = $this->makeSplitProjectStructure($this->makeTwoChunks());

        $this->service->splitJob($ps, new UserStruct(['uid' => 987, 'email' => 'actor@example.org']));

        $this->assertEquals('origpass', $ps->jobPass[0], 'precondition: the first chunk kept its password');
    }

    /**
     * The case worth notifying: the first chunk does not begin where the job began, so it is given a
     * fresh password and the link the translator holds stops resolving. The password they are sent
     * is the one that chunk actually has — an earlier shape of this generated a third, unrelated one
     * — and handing it to TranslatorsModel::update() is what reaches its "split" mail.
     *
     * @throws Exception
     */
    #[Test]
    public function splitJobReInvitesTheTranslatorWhenTheirLinkStopsWorking(): void
    {
        $this->setupSplitJobStubs();
        $this->service->setRandomStrings(['newpass1', 'newpass2']);

        $translators = $this->createMock(TranslatorsModel::class);
        $translators->method('getTranslator')->willReturn(new JobsTranslatorsStruct([
            'email' => 'translator@example.org',
            'delivery_date' => '2026-09-01 12:00:00',
            'job_owner_timezone' => 2.0,
        ]));
        $translators->method('setUserInvite')->willReturnSelf();
        $translators->method('setDeliveryDate')->willReturnSelf();
        $translators->method('setJobOwnerTimezone')->willReturnSelf();
        $translators->method('setEmail')->willReturnSelf();

        // The new password is the one the chunk was actually given, not a freshly invented one.
        $translators->expects($this->once())->method('setNewJobPassword')->with('newpass1')->willReturnSelf();
        $translators->expects($this->once())->method('update');

        $this->service->setTranslatorsModel($translators);

        // Neither chunk starts at the job's first segment, so the first one is re-passworded too.
        $ps = $this->makeSplitProjectStructure($this->makeTwoChunks());
        $ps->splitResult['job_first_segment'] = 999;

        $this->service->splitJob($ps, new UserStruct(['uid' => 987, 'email' => 'actor@example.org']));

        $this->assertEquals('newpass1', $ps->jobPass[0], 'precondition: the first chunk was re-passworded');
    }

    /**
     * @throws Exception
     */
    #[Test]
    public function splitJobCreatesChunksWithCorrectSegmentBoundaries(): void
    {
        $this->setupSplitJobStubs();
        $chunks = $this->makeTwoChunks();
        $ps = $this->makeSplitProjectStructure($chunks);

        $this->service->splitJob($ps, new UserStruct(['uid' => 987, 'email' => 'actor@example.org']));

        // Should have 2 entries in job_list and job_pass
        $this->assertCount(2, $ps->jobList);
        $this->assertCount(2, $ps->jobPass);
        $this->assertCount(2, $ps->jobSegments);

        // First chunk retains original password
        $this->assertEquals('origpass', $ps->jobPass[0]);
        // Second chunk gets new password
        $this->assertEquals('pass_chunk2', $ps->jobPass[1]);
    }

    /**
     * @throws Exception
     */
    #[Test]
    public function splitJobKeepsOriginalPasswordForFirstChunk(): void
    {
        $this->setupSplitJobStubs();
        $chunks = $this->makeTwoChunks();
        $ps = $this->makeSplitProjectStructure($chunks);

        // The first chunk's segment_start == job_first_segment, so password is NOT changed
        $stmtArgs = [];
        $this->jobDaoMock->method('getSplitJobPreparedStatement')
            ->willReturnCallback(function ($newJob) use (&$stmtArgs) {
                $stmtArgs[] = clone $newJob;
                return $this->createMock(PDOStatement::class);
            });

        $this->service->splitJob($ps, new UserStruct(['uid' => 987, 'email' => 'actor@example.org']));

        // First chunk retains original password
        $this->assertEquals('origpass', $stmtArgs[0]->password);
        // Second chunk gets a new password
        $this->assertEquals('pass_chunk2', $stmtArgs[1]->password);
    }

    /**
     * A split that fails rolls back: there is nothing to recount, so nothing may be queued.
     *
     * @throws Throwable
     */
    #[Test]
    public function applySplitQueuesNothingWhenTheSplitFails(): void
    {
        $this->service->setJobByIdAndPassword($this->makeJobToSplit());

        $stmt = $this->createMock(PDOStatement::class);
        $stmt->queryString = 'INSERT INTO jobs ...';
        $this->jobDaoMock->method('getSplitJobPreparedStatement')->willReturn($stmt);
        $this->dbHandler->method('rowCount')->willReturn(0);

        $ps = $this->makeSplitProjectStructure($this->makeTwoChunks());

        try {
            $this->service->applySplit($ps, new UserStruct(['uid' => 987, 'email' => 'actor@example.org']));
            $this->fail('the split failure must reach the caller');
        } catch (Exception $e) {
            $this->assertSame(-8, $e->getCode());
        }

        $this->assertSame([], $this->service->getEnqueuedWorkers());
    }

    #[Test]
    public function splitJobThrowsWhenRowCountIsZero(): void
    {
        $jobToSplit = $this->makeJobToSplit();
        $this->service->setJobByIdAndPassword($jobToSplit);

        $stmt = $this->createMock(PDOStatement::class);
        // Initialize the typed property to avoid "must not be accessed before initialization"
        $stmt->queryString = 'INSERT INTO jobs ...';
        $this->jobDaoMock->method('getSplitJobPreparedStatement')->willReturn($stmt);

        // rowCount returns 0 → insert failed
        $this->dbHandler->method('rowCount')->willReturn(0);

        $chunks = $this->makeTwoChunks();
        $ps = $this->makeSplitProjectStructure($chunks);

        $this->expectException(Exception::class);
        $this->expectExceptionCode(-8);
        $this->expectExceptionMessage('Failed to insert job chunk');

        $this->service->splitJob($ps, new UserStruct(['uid' => 987, 'email' => 'actor@example.org']));
    }

    /**
     * @throws Exception
     */
    #[Test]
    public function splitJobInitializesWordCountForEachChunk(): void
    {
        $this->setupSplitJobStubs();
        $chunks = $this->makeTwoChunks();
        $ps = $this->makeSplitProjectStructure($chunks);

        $this->counterModelMock->expects($this->exactly(2))
            ->method('initializeJobWordCount');

        $this->service->splitJob($ps, new UserStruct(['uid' => 987, 'email' => 'actor@example.org']));
    }

    /**
     * @throws Exception
     */
    #[Test]
    public function splitJobReturnsTheChunksAndQueuesNothing(): void
    {
        $this->setupSplitJobStubs();
        $chunks = $this->makeTwoChunks();
        $ps = $this->makeSplitProjectStructure($chunks);

        $written = $this->service->splitJob($ps, new UserStruct(['uid' => 987, 'email' => 'actor@example.org']));

        $this->assertCount(2, $written);
        $this->assertSame([], $this->service->getEnqueuedWorkers());
    }

    /**
     * The recount is queued once the split has committed, never from inside the scope.
     *
     * @throws Throwable
     */
    #[Test]
    public function applySplitEnqueuesWorkerForEachChunkAfterTheScopeCloses(): void
    {
        $this->setupSplitJobStubs();
        $chunks = $this->makeTwoChunks();
        $ps = $this->makeSplitProjectStructure($chunks);

        $this->service->applySplit($ps, new UserStruct(['uid' => 987, 'email' => 'actor@example.org']));

        $this->assertSame(0, $this->enqueuedWhenScopeClosed, 'nothing may be queued while the split is open');
        $enqueued = $this->service->getEnqueuedWorkers();
        $this->assertCount(2, $enqueued);
        $this->assertEquals('JOBS', $enqueued[0]['queue']);
        $this->assertEquals('JOBS', $enqueued[1]['queue']);
        $this->assertSame(JobsWorker::class, $enqueued[0]['workerClass']);
    }

    /**
     * @throws Exception
     */
    #[Test]
    public function splitJobDestroysJobAndAnalysisCaches(): void
    {
        $this->setupSplitJobStubs();
        $chunks = $this->makeTwoChunks();
        $ps = $this->makeSplitProjectStructure($chunks);

        $this->jobDaoMock->expects($this->atLeastOnce())
            ->method('destroyCacheByProjectId')
            ->with(999);

        $this->service->splitJob($ps, new UserStruct(['uid' => 987, 'email' => 'actor@example.org']));

        $this->assertTrue($this->service->wasDestroyAnalysisCacheCalled());
        $this->assertEquals(999, $this->service->getDestroyAnalysisCacheProjectId());
        // The chunks own new segment ranges: their cached warnings_count must go.
        $this->assertSame([(int)$ps->jobToSplit], $this->evictedWarningsJobIds);
    }

    /**
     * @throws Exception
     */
    #[Test]
    public function splitJobDeletesCartAfterSplit(): void
    {
        $this->setupSplitJobStubs();
        $chunks = $this->makeTwoChunks();
        $ps = $this->makeSplitProjectStructure($chunks);

        $this->cartMock->expects($this->once())->method('deleteCart');

        $this->service->splitJob($ps, new UserStruct(['uid' => 987, 'email' => 'actor@example.org']));
    }

    /**
     * @throws Exception
     */
    #[Test]
    public function splitJobRunsPostJobSplittedFeatureHook(): void
    {
        $this->setupSplitJobStubs();
        $chunks = $this->makeTwoChunks();
        $ps = $this->makeSplitProjectStructure($chunks);

        $this->features->expects($this->once())->method('dispatch')
            ->with($this->isInstanceOf(PostJobSplittedEvent::class))
            ->willReturnArgument(0);

        $this->service->splitJob($ps, new UserStruct(['uid' => 987, 'email' => 'actor@example.org']));
    }

    /**
     * @throws Exception
     */
    #[Test]
    public function splitJobSetsSegmentRangesInJobSegments(): void
    {
        $this->setupSplitJobStubs();
        $chunks = $this->makeTwoChunks();
        $ps = $this->makeSplitProjectStructure($chunks);

        $this->service->splitJob($ps, new UserStruct(['uid' => 987, 'email' => 'actor@example.org']));

        $segments = $ps->jobSegments;

        // First chunk: key is "100-origpass"
        $firstKey = '100-origpass';
        $this->assertTrue($segments->offsetExists($firstKey), "Expected key '$firstKey' in jobSegments");
        $this->assertEquals(1, $segments[$firstKey][0]);
        $this->assertEquals(50, $segments[$firstKey][1]);

        // Second chunk: key is "100-pass_chunk2"
        $secondKey = '100-pass_chunk2';
        $this->assertTrue($segments->offsetExists($secondKey), "Expected key '$secondKey' in jobSegments");
        $this->assertEquals(51, $segments[$secondKey][0]);
        $this->assertEquals(100, $segments[$secondKey][1]);
    }

    // ────────────────────────────────────────────────────────────────
    // applySplit tests
    // ────────────────────────────────────────────────────────────────

    /**
     * @throws Exception
     */
    #[Test]
    public function applySplitEmptiesCartBeforeSplit(): void
    {
        $this->setupSplitJobStubs();
        $chunks = $this->makeTwoChunks();
        $ps = $this->makeSplitProjectStructure($chunks);

        $this->cartMock->expects($this->once())
            ->method('emptyCart')
            ->willReturnCallback(function () {
                $this->callOrder[] = 'emptyCart';
            });

        $this->service->applySplit($ps, new UserStruct(['uid' => 987, 'email' => 'actor@example.org']));

        $this->assertSame(['emptyCart', 'transaction'], $this->callOrder);
    }

    /**
     * @throws Exception
     */
    #[Test]
    public function applySplitRunsItsWriteInsideATransactionScope(): void
    {
        $this->setupSplitJobStubs();
        $chunks = $this->makeTwoChunks();
        $ps = $this->makeSplitProjectStructure($chunks);

        // The scope owns the transaction, so opening it once is what is left to assert.
        $this->dbHandler->expects($this->once())->method('transaction');

        $this->service->applySplit($ps, new UserStruct(['uid' => 987, 'email' => 'actor@example.org']));
    }

    // ────────────────────────────────────────────────────────────────
    // mergeALL tests
    // ────────────────────────────────────────────────────────────────

    /**
     * Helper: create an array of JobStruct chunks for merging.
     * @return JobStruct[]
     */
    private function makeJobChunksForMerge(): array
    {
        $chunk1 = new JobStruct();
        $chunk1->id = 100;
        $chunk1->password = 'pass1';
        $chunk1->id_project = 999;
        $chunk1->job_first_segment = 1;
        $chunk1->job_last_segment = 50;
        $chunk1->source = 'en-US';
        $chunk1->target = 'it-IT';
        $chunk1->total_raw_wc = 300;
        $chunk1->standard_analysis_wc = 250;
        $chunk1->avg_post_editing_effort = 50;
        $chunk1->total_time_to_edit = 1800;
        $chunk1->tm_keys = '[{"key":"abc123","r":true,"w":true}]';

        $chunk2 = new JobStruct();
        $chunk2->id = 100;
        $chunk2->password = 'pass2';
        $chunk2->id_project = 999;
        $chunk2->job_first_segment = 51;
        $chunk2->job_last_segment = 100;
        $chunk2->source = 'en-US';
        $chunk2->target = 'it-IT';
        $chunk2->total_raw_wc = 300;
        $chunk2->standard_analysis_wc = 250;
        $chunk2->avg_post_editing_effort = 25;
        $chunk2->total_time_to_edit = 1200;
        $chunk2->tm_keys = '[{"key":"abc123","r":true,"w":true}]';

        return [$chunk1, $chunk2];
    }

    /**
     * Helper: three JobStruct chunks for merging, so the delete can be told apart from the survivor.
     * @return JobStruct[]
     */
    private function makeThreeJobChunksForMerge(): array
    {
        $chunks = [];

        foreach ([['pass1', 1, 33, 30, 1000], ['pass2', 34, 66, 20, 800], ['pass3', 67, 100, 25, 900]] as $spec) {
            [$password, $first, $last, $pee, $tte] = $spec;

            $chunk = new JobStruct();
            $chunk->id = 100;
            $chunk->password = $password;
            $chunk->id_project = 999;
            $chunk->job_first_segment = $first;
            $chunk->job_last_segment = $last;
            $chunk->source = 'en-US';
            $chunk->target = 'it-IT';
            $chunk->total_raw_wc = 200;
            $chunk->standard_analysis_wc = 150;
            $chunk->avg_post_editing_effort = $pee;
            $chunk->total_time_to_edit = $tte;
            $chunk->tm_keys = '[]';

            $chunks[] = $chunk;
        }

        return $chunks;
    }

    /** @var JobStruct[] the chunks the merge deleted, in order */
    private array $deletedChunks = [];

    private function setupMergeStubs(int $deletedRows = 1): void
    {
        $this->jobDaoMock->method('deleteChunk')->willReturnCallback(function (JobStruct $chunk) use ($deletedRows): int {
            $this->deletedChunks[] = clone $chunk;

            return $deletedRows;
        });

        // ProjectStruct for cache invalidation (avoids DB call via getProject())
        $projectStruct = new ProjectStruct();
        $projectStruct->id = 999;
        $projectStruct->password = 'projpass';
        $this->service->setProjectForCacheInvalidation($projectStruct);

        $this->service->setOwnerKeysResult([]);

        $metadataDao = $this->createMock(MetadataDao::class);
        $this->service->setProjectsMetadataDao($metadataDao);
    }

    /**
     * @throws Exception
     */
    #[Test]
    public function mergeALLSetsJobSegmentRangeToMinMax(): void
    {
        $this->setupMergeStubs();
        $chunks = $this->makeJobChunksForMerge();
        $ps = new SplitMergeProjectData(999);

        // Capture the job passed to updateForMerge
        $this->service->mergeALL($ps, $chunks, new UserStruct(['uid' => 987, 'email' => 'actor@example.org']));

        // After merge, first_job should have full segment range
        $this->assertEquals(1, $chunks[0]['job_first_segment']);
        $this->assertEquals(100, $chunks[0]['job_last_segment']);
    }

    /**
     * @throws Exception
     */
    #[Test]
    public function mergeALLSumsRawAndStandardWordCounts(): void
    {
        $this->setupMergeStubs();
        $chunks = $this->makeJobChunksForMerge();
        $ps = new SplitMergeProjectData(999);

        // Expect updateStdWcAndTotalWc with summed values: 250+250=500, 300+300=600
        $this->jobDaoMock->expects($this->once())
            ->method('updateStdWcAndTotalWc')
            ->with(100, 'pass1', 500, 600);

        $this->service->mergeALL($ps, $chunks, new UserStruct(['uid' => 987, 'email' => 'actor@example.org']));
    }

    /**
     * @throws Exception
     */
    #[Test]
    public function mergeALLSumsAvgPeeAndTimeToEdit(): void
    {
        $this->setupMergeStubs();
        $chunks = $this->makeJobChunksForMerge();
        $ps = new SplitMergeProjectData(999);

        $this->service->mergeALL($ps, $chunks, new UserStruct(['uid' => 987, 'email' => 'actor@example.org']));

        // 50+25 = 75, 1800+1200 = 3000
        $this->assertEquals(75, $chunks[0]['avg_post_editing_effort']);
        $this->assertEquals(3000, $chunks[0]['total_time_to_edit']);
    }

    /**
     * @throws Exception
     */
    #[Test]
    public function mergeALLCallsUpdateForMergeWithFalseWhenNoTranslator(): void
    {
        $this->setupMergeStubs();
        $chunks = $this->makeJobChunksForMerge();
        $ps = new SplitMergeProjectData(999);

        $this->service->mergeALL($ps, $chunks, new UserStruct(['uid' => 987, 'email' => 'actor@example.org']));

        $calls = $this->service->getUpdateForMergeCalls();
        $this->assertCount(1, $calls);
        $this->assertSame('', $calls[0]['newPassword']);
    }

    /**
     * @throws Exception
     */
    #[Test]
    public function mergeALLDeletesEveryChunkButTheFirstByItsOwnPassword(): void
    {
        $this->setupMergeStubs();
        $chunks = $this->makeJobChunksForMerge();
        $ps = new SplitMergeProjectData(999);

        $this->service->mergeALL($ps, $chunks, new UserStruct(['uid' => 987, 'email' => 'actor@example.org']));

        $this->assertCount(1, $this->deletedChunks);
        $this->assertSame(100, $this->deletedChunks[0]->id);
        $this->assertSame('pass2', $this->deletedChunks[0]->password);
    }

    /**
     * The chunks were read holding the job: one already gone means the rows changed under the merge.
     *
     * @throws Exception
     */
    #[Test]
    public function mergeALLAbortsWhenAChunkIsAlreadyGone(): void
    {
        $this->setupMergeStubs(deletedRows: 0);
        $chunks = $this->makeJobChunksForMerge();
        $ps = new SplitMergeProjectData(999);

        $this->counterModelMock->expects($this->never())->method('initializeJobWordCount');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('A chunk of job 100 is gone: merge aborted');

        $this->service->mergeALL($ps, $chunks, new UserStruct(['uid' => 987, 'email' => 'actor@example.org']));
    }

    /**
     * @throws Exception
     */
    #[Test]
    public function mergeALLInitializesWordCount(): void
    {
        $this->setupMergeStubs();
        $chunks = $this->makeJobChunksForMerge();
        $ps = new SplitMergeProjectData(999);

        $this->counterModelMock->expects($this->once())
            ->method('initializeJobWordCount')
            ->with(100, 'pass1');

        $this->service->mergeALL($ps, $chunks, new UserStruct(['uid' => 987, 'email' => 'actor@example.org']));
    }

    /**
     * @throws Exception
     */
    #[Test]
    public function mergeALLRunsPostJobMergedFeatureHook(): void
    {
        $this->setupMergeStubs();
        $chunks = $this->makeJobChunksForMerge();
        $ps = new SplitMergeProjectData(999);

        $this->features->expects($this->once())->method('dispatch')
            ->with($this->isInstanceOf(PostJobMergedEvent::class))
            ->willReturnArgument(0);

        $this->service->mergeALL($ps, $chunks, new UserStruct(['uid' => 987, 'email' => 'actor@example.org']));
    }

    /**
     * @throws Exception
     */
    #[Test]
    public function mergeALLDestroysAnalysisCacheAndSweepsEveryMergedCredential(): void
    {
        $this->setupMergeStubs();
        $chunks = $this->makeJobChunksForMerge();
        $ps = new SplitMergeProjectData(999);

        $this->service->mergeALL($ps, $chunks, new UserStruct(['uid' => 987, 'email' => 'actor@example.org']));

        $this->assertTrue($this->service->wasDestroyAnalysisCacheCalled());
        $this->assertEquals(999, $this->service->getDestroyAnalysisCacheProjectId());
        $this->assertSame([(int)$chunks[0]->id], $this->evictedWarningsJobIds);

        // Both chunk passwords are swept: the first one's row was rewritten, and the second one's row
        // was deleted, so neither answers what the cache still holds for it.
        $sweeps = $this->service->getSweepCredentialCachesCalls();
        $this->assertSame(['pass1', 'pass2'], array_column($sweeps, 'oldPassword'));

        foreach ($sweeps as $sweep) {
            $this->assertEquals(100, $sweep['chunk']->id);
            $this->assertSame('pass1', $sweep['newPassword']);
        }
    }

    /**
     * The commit queue drains in order. The sweeps have to be on it before the merge hooks queue their
     * own work, which would otherwise run first and, on a fatal error the drain cannot catch, skip the
     * sweeps altogether.
     *
     * @throws Exception
     */
    #[Test]
    public function mergeALLRegistersTheCredentialSweepsBeforeThePostJobMergedHook(): void
    {
        $this->setupMergeStubs();
        $chunks = $this->makeJobChunksForMerge();
        $ps = new SplitMergeProjectData(999);

        // onCommit() runs its callback inline in this test, so a sweep already recorded when the hook
        // is dispatched is one registered before it.
        $sweepsWhenDispatched = null;
        $this->features->expects($this->once())->method('dispatch')
            ->with($this->isInstanceOf(PostJobMergedEvent::class))
            ->willReturnCallback(function (PostJobMergedEvent $event) use (&$sweepsWhenDispatched) {
                $sweepsWhenDispatched = count($this->service->getSweepCredentialCachesCalls());

                return $event;
            });

        $this->service->mergeALL($ps, $chunks, new UserStruct(['uid' => 987, 'email' => 'actor@example.org']));

        $this->assertSame(2, $sweepsWhenDispatched);
    }

    /**
     * @return void
     * @throws Exception
     */
    #[Test]
    public function mergeALLRunsItsWriteInsideATransactionScope(): void
    {
        $this->dbHandler->expects($this->once())->method('transaction');

        // ProjectStruct for cache invalidation
        $projectStruct = new ProjectStruct();
        $projectStruct->id = 999;
        $projectStruct->password = 'projpass';
        $this->service->setProjectForCacheInvalidation($projectStruct);

        $this->service->setOwnerKeysResult([]);
        $metadataDao = $this->createMock(MetadataDao::class);
        $this->service->setProjectsMetadataDao($metadataDao);
        $this->jobDaoMock->method('deleteChunk')->willReturn(1);

        $chunks = $this->makeJobChunksForMerge();
        $ps = new SplitMergeProjectData(999);

        $this->service->mergeALL($ps, $chunks, new UserStruct(['uid' => 987, 'email' => 'actor@example.org']));
    }

    /**
     * @return void
     * @throws Exception
     */
    #[Test]
    public function mergeALLHandlesTmKeyManagerErrorGracefully(): void
    {
        // ProjectStruct for cache invalidation
        $projectStruct = new ProjectStruct();
        $projectStruct->id = 999;
        $projectStruct->password = 'projpass';
        $this->service->setProjectForCacheInvalidation($projectStruct);

        $metadataDao = $this->createMock(MetadataDao::class);
        $this->service->setProjectsMetadataDao($metadataDao);

        // getOwnerKeys will throw → method should catch and continue
        $this->service->setOwnerKeysThrows(true);
        $this->jobDaoMock->method('deleteChunk')->willReturn(1);

        $chunks = $this->makeJobChunksForMerge();
        $ps = new SplitMergeProjectData(999);

        // Should NOT throw — the error is caught and logged
        $this->service->mergeALL($ps, $chunks, new UserStruct(['uid' => 987, 'email' => 'actor@example.org']));

        // tm_keys should NOT have been updated (remains original)
        $this->assertEquals('[{"key":"abc123","r":true,"w":true}]', $chunks[0]['tm_keys']);
    }

    // ────────────────────────────────────────────────────────────────
    // Metadata propagation / deletion tests
    // ────────────────────────────────────────────────────────────────

    /**
     * job_metadata is keyed by (id_job, password, key), so a chunk that gets a fresh password gets
     * an empty address and keeps nothing it is not given.
     *
     * This test used to pin the opposite and assert that exactly three keys were copied —
     * character_counter_count_tags, character_counter_mode and subfiltering_handlers. That list was
     * the bug: dialect_strict, mandatory_issues, public_tm_penalty and tm_prioritization were left
     * behind on every chunk after the first. Do not narrow it back down.
     *
     * @throws Exception
     */
    #[Test]
    public function splitJobCopiesEveryMetadataKeyOntoEachNewChunk(): void
    {
        $this->setupSplitJobStubs();
        $chunks = $this->makeTwoChunks();
        $ps = $this->makeSplitProjectStructure($chunks);

        $sourceMetadata = [
            JobsMetadataMarshaller::CHARACTER_COUNTER_COUNT_TAGS->value => '1',
            JobsMetadataMarshaller::CHARACTER_COUNTER_MODE->value       => 'google_ads',
            JobsMetadataMarshaller::SUBFILTERING_HANDLERS->value        => '["markup"]',
            JobsMetadataMarshaller::DIALECT_STRICT->value               => '1',
            JobsMetadataMarshaller::MANDATORY_ISSUES->value             => '["r1","r2"]',
            JobsMetadataMarshaller::PUBLIC_TM_PENALTY->value            => '25',
            JobsMetadataMarshaller::TM_PRIORITIZATION->value            => '1',
        ];

        $this->jobsMetadataDaoMock->method('getRawMapByJobIdAndPassword')->willReturn($sourceMetadata);

        $bulkSetCalls = [];
        $this->jobsMetadataDaoMock->method('bulkSet')
            ->willReturnCallback(function (int $jobId, string $password, array $metadata) use (&$bulkSetCalls) {
                $bulkSetCalls[] = [$jobId, $password, $metadata];
            });

        $this->service->splitJob($ps, new UserStruct(['uid' => 987, 'email' => 'actor@example.org']));

        // Chunk 1 keeps 'origpass', so its rows are already at that address and it is skipped.
        $this->assertCount(1, $bulkSetCalls, 'Only the chunk that got a new password is written to');
        $this->assertSame(100, $bulkSetCalls[0][0], 'wrong job id');
        $this->assertSame('pass_chunk2', $bulkSetCalls[0][1], 'wrong chunk password');
        $this->assertSame($sourceMetadata, $bulkSetCalls[0][2], 'every key must reach the chunk, values verbatim');
    }

    /**
     * The chunks inherit what JobsMetadataMarshaller vouches for, not whatever the table holds. A
     * key it does not know and a value the write path would refuse today stay on the job being
     * split rather than being multiplied across every chunk, and the log names them.
     *
     * @throws Exception
     */
    #[Test]
    public function splitJobDoesNotCopyARowThatIsNotValidJobMetadata(): void
    {
        $this->setupSplitJobStubs();
        $chunks = $this->makeTwoChunks();
        $ps = $this->makeSplitProjectStructure($chunks);

        $this->jobsMetadataDaoMock->method('getRawMapByJobIdAndPassword')->willReturn([
            JobsMetadataMarshaller::DIALECT_STRICT->value         => '1',
            'retired_setting'                                     => 'x',
            JobsMetadataMarshaller::PUBLIC_TM_PENALTY->value      => '150',
            JobsMetadataMarshaller::CHARACTER_COUNTER_MODE->value => 'foo',
            JobsMetadataMarshaller::MANDATORY_ISSUES->value       => '["r1"]',
        ]);

        $bulkSetCalls = [];
        $this->jobsMetadataDaoMock->method('bulkSet')
            ->willReturnCallback(function (int $jobId, string $password, array $metadata) use (&$bulkSetCalls) {
                $bulkSetCalls[$password] = $metadata;
            });

        $logged = [];
        $this->logger->method('debug')->willReturnCallback(function (mixed $message) use (&$logged) {
            $logged[] = (string)$message;
        });

        $this->service->splitJob($ps, new UserStruct(['uid' => 987, 'email' => 'actor@example.org']));

        $this->assertSame(
            [
                JobsMetadataMarshaller::DIALECT_STRICT->value   => '1',
                JobsMetadataMarshaller::MANDATORY_ISSUES->value => '["r1"]',
            ],
            $bulkSetCalls['pass_chunk2']
        );

        $dropLines = array_values(array_filter($logged, fn(string $line) => str_contains($line, 'not valid job metadata')));
        $this->assertCount(1, $dropLines, 'the dropped keys are logged once per split, not once per chunk');
        $this->assertStringContainsString('retired_setting, public_tm_penalty, character_counter_mode', $dropLines[0]);
        $this->assertStringNotContainsString('150', $dropLines[0], 'the log names keys, never values');
    }

    /**
     * A row that passes is written in its canonical form: a boolean the editor stored as '' reaches
     * the chunk as '0', the way creation writes it.
     *
     * @throws Exception
     */
    #[Test]
    public function splitJobCopiesAValidRowInItsCanonicalForm(): void
    {
        $this->setupSplitJobStubs();
        $chunks = $this->makeTwoChunks();
        $ps = $this->makeSplitProjectStructure($chunks);

        $this->jobsMetadataDaoMock->method('getRawMapByJobIdAndPassword')
            ->willReturn([JobsMetadataMarshaller::TM_PRIORITIZATION->value => '']);

        $bulkSetCalls = [];
        $this->jobsMetadataDaoMock->method('bulkSet')
            ->willReturnCallback(function (int $jobId, string $password, array $metadata) use (&$bulkSetCalls) {
                $bulkSetCalls[$password] = $metadata;
            });

        $this->service->splitJob($ps, new UserStruct(['uid' => 987, 'email' => 'actor@example.org']));

        $this->assertSame([JobsMetadataMarshaller::TM_PRIORITIZATION->value => '0'], $bulkSetCalls['pass_chunk2']);
    }

    /**
     * The reported defect, named: a split used to leave both of these behind, so the second chunk
     * fell back to the default — no strict dialect on the MyMemory request, no mandatory issue
     * gating delivery.
     *
     * @throws Exception
     */
    #[Test]
    public function splitJobPropagatesDialectSettingsAndMandatoryIssuesToEveryChunk(): void
    {
        $this->setupSplitJobStubs();
        $chunks = $this->makeThreeChunks();
        $ps = $this->makeSplitProjectStructure($chunks);

        $this->jobsMetadataDaoMock->method('getRawMapByJobIdAndPassword')->willReturn([
            JobsMetadataMarshaller::DIALECT_STRICT->value   => '1',
            JobsMetadataMarshaller::DIALECT_VARIANTS->value => '{"fr-BE":5}',
            JobsMetadataMarshaller::MANDATORY_ISSUES->value => '["r2"]',
        ]);

        $writtenTo = [];
        $this->jobsMetadataDaoMock->method('bulkSet')
            ->willReturnCallback(function (int $jobId, string $password, array $metadata) use (&$writtenTo) {
                $writtenTo[$password] = $metadata;
            });

        $this->service->splitJob($ps, new UserStruct(['uid' => 987, 'email' => 'actor@example.org']));

        foreach (['pass_chunk2', 'pass_chunk3'] as $chunkPassword) {
            $this->assertArrayHasKey($chunkPassword, $writtenTo, "chunk $chunkPassword received no metadata");
            $this->assertSame('1', $writtenTo[$chunkPassword][JobsMetadataMarshaller::DIALECT_STRICT->value]);
            $this->assertSame('{"fr-BE":5}', $writtenTo[$chunkPassword][JobsMetadataMarshaller::DIALECT_VARIANTS->value]);
            $this->assertSame('["r2"]', $writtenTo[$chunkPassword][JobsMetadataMarshaller::MANDATORY_ISSUES->value]);
        }
    }

    /**
     * The source is the same for every chunk, so it is read before the loop rather than once per
     * chunk. The previous shape also evicted the source row on each iteration, which no write there
     * ever touched.
     *
     * @throws Exception
     */
    #[Test]
    public function splitJobReadsTheSourceMetadataOnceForAllChunks(): void
    {
        $this->setupSplitJobStubs();
        $chunks = $this->makeThreeChunks();
        $ps = $this->makeSplitProjectStructure($chunks);

        $this->jobsMetadataDaoMock->expects($this->once())
            ->method('getRawMapByJobIdAndPassword')
            ->with(100, 'origpass')
            ->willReturn([JobsMetadataMarshaller::TM_PRIORITIZATION->value => '1']);

        // Nothing is copied away from the job being split, so nothing on it goes stale.
        $this->jobsMetadataDaoMock->expects($this->never())->method('destroyCache');

        $this->service->splitJob($ps, new UserStruct(['uid' => 987, 'email' => 'actor@example.org']));
    }

    /**
     * The first chunk keeps the password of the job being split, so its rows are already where they
     * belong and re-writing them would be a self-upsert.
     *
     * @throws Exception
     */
    #[Test]
    public function splitJobDoesNotCopyMetadataOntoTheChunkThatKeptItsPassword(): void
    {
        $this->setupSplitJobStubs();
        $chunks = $this->makeTwoChunks();
        $ps = $this->makeSplitProjectStructure($chunks);

        $this->jobsMetadataDaoMock->method('getRawMapByJobIdAndPassword')
            ->willReturn([JobsMetadataMarshaller::DIALECT_STRICT->value => '1']);

        $passwords = [];
        $this->jobsMetadataDaoMock->method('bulkSet')
            ->willReturnCallback(function (int $jobId, string $password) use (&$passwords) {
                $passwords[] = $password;
            });

        $this->service->splitJob($ps, new UserStruct(['uid' => 987, 'email' => 'actor@example.org']));

        $this->assertSame(['pass_chunk2'], $passwords);
        $this->assertNotContains('origpass', $passwords, 'the retained password must not be written to');
    }

    /**
     * A job with no metadata gives the chunks nothing to inherit.
     *
     * @throws Exception
     */
    #[Test]
    public function splitJobCopiesNothingWhenTheJobHasNoMetadata(): void
    {
        $this->setupSplitJobStubs();
        $chunks = $this->makeTwoChunks();
        $ps = $this->makeSplitProjectStructure($chunks);

        $this->jobsMetadataDaoMock->method('getRawMapByJobIdAndPassword')->willReturn([]);

        $bulkSetCalls = [];
        $this->jobsMetadataDaoMock->method('bulkSet')
            ->willReturnCallback(function (int $jobId, string $password, array $metadata) use (&$bulkSetCalls) {
                $bulkSetCalls[] = $metadata;
            });

        $this->jobsMetadataDaoMock->expects($this->never())->method('destroyCache');

        $this->service->splitJob($ps, new UserStruct(['uid' => 987, 'email' => 'actor@example.org']));

        // bulkSet() early-returns on an empty map, so handing it one is harmless; what matters is
        // that nothing is invented for the chunk.
        foreach ($bulkSetCalls as $metadata) {
            $this->assertSame([], $metadata);
        }
    }

    /**
     * deleteOnMerge() drops the row of every chunk but the first, so their metadata has to go with
     * them — all of it. This too used to name three keys and leave four behind as rows addressed to
     * a password that no longer exists.
     *
     * @throws Exception
     */
    #[Test]
    public function mergeALLDeletesEveryMetadataKeyFromNonFirstChunks(): void
    {
        $this->setupMergeStubs();
        $chunks = $this->makeJobChunksForMerge();
        $ps = new SplitMergeProjectData(999);

        $deleteCalls = [];
        $this->jobsMetadataDaoMock->method('deleteByJobIdAndPassword')
            ->willReturnCallback(function (int $jobId, string $password) use (&$deleteCalls) {
                $deleteCalls[] = [$jobId, $password];
            });

        // The merge does not evict on its own: the delete owns the eviction of the rows it removes.
        $this->jobsMetadataDaoMock->expects($this->never())->method('destroyCache');

        $this->service->mergeALL($ps, $chunks, new UserStruct(['uid' => 987, 'email' => 'actor@example.org']));

        $this->assertSame([[100, 'pass2']], $deleteCalls, 'only the chunk being removed loses its metadata');
    }

    /**
     * With three chunks, the two that are removed lose their metadata and the surviving one keeps
     * its own.
     *
     * @throws Exception
     */
    #[Test]
    public function mergeALLDeletesMetadataFromAllNonFirstChunksWithThreeChunks(): void
    {
        $this->setupMergeStubs();

        $chunks = $this->makeThreeJobChunksForMerge();
        $ps = new SplitMergeProjectData(999);

        $deleteCalls = [];
        $this->jobsMetadataDaoMock->method('deleteByJobIdAndPassword')
            ->willReturnCallback(function (int $jobId, string $password) use (&$deleteCalls) {
                $deleteCalls[] = [$jobId, $password];
            });

        $this->service->mergeALL($ps, $chunks, new UserStruct(['uid' => 987, 'email' => 'actor@example.org']));

        $this->assertSame([[100, 'pass2'], [100, 'pass3']], $deleteCalls);
    }

    /**
     * The delete belongs inside the scope: run before it, a merge that fails afterwards would leave
     * the settings already gone with nothing to roll them back.
     *
     * @throws Exception
     */
    #[Test]
    public function mergeALLDeletesChunkMetadataInsideTheTransactionScope(): void
    {
        $this->setupMergeStubs();
        $chunks = $this->makeJobChunksForMerge();
        $ps = new SplitMergeProjectData(999);

        $this->jobsMetadataDaoMock->method('deleteByJobIdAndPassword')
            ->willReturnCallback(function (): void {
                $this->callOrder[] = 'deleteChunkMetadata';
            });

        $this->service->mergeALL($ps, $chunks, new UserStruct(['uid' => 987, 'email' => 'actor@example.org']));

        $this->assertSame(['transaction', 'deleteChunkMetadata'], $this->callOrder);
    }
}
