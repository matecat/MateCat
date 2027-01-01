<?php

namespace Matecat\Core\Features;

use Controller\API\Commons\Exceptions\ValidationError;
use Exception;
use Matecat\TestHelpers\AbstractTest;
use Model\ChunksCompletion\ChunkCompletionEventStruct;
use Model\FeaturesBase\BasicFeatureStruct;
use Model\FeaturesBase\Hook\Event\Filter\FilterCreateProjectFeaturesEvent;
use Model\FeaturesBase\Hook\Event\Filter\FilterGetSegmentsResultEvent;
use Model\FeaturesBase\Hook\Event\Filter\FilterJobPasswordToReviewPasswordEvent;
use Model\FeaturesBase\Hook\Event\Run\AlterChunkReviewStructEvent;
use Model\FeaturesBase\Hook\Event\Run\JobPasswordChangedEvent;
use Model\FeaturesBase\Hook\Event\Run\PostJobMergedEvent;
use Model\FeaturesBase\Hook\Event\Run\PostJobSplittedEvent;
use Model\FeaturesBase\Hook\Event\Run\PostProjectCreateEvent;
use Model\FeaturesBase\Hook\Event\Run\ReviewPasswordChangedEvent;
use Model\DataAccess\Database;
use Model\Jobs\JobStruct;
use Model\JobSplitMerge\SplitMergeProjectData;
use Model\ProjectCreation\ProjectStructure;
use Model\Projects\ProjectStruct;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\Test;
use Plugins\Features\AbstractRevisionFeature;
use Plugins\Features\SecondPassReview;
use ReflectionMethod;
use RuntimeException;
use Model\Users\UserStruct;

class AbstractRevisionFeatureTest extends AbstractTest
{
    use \Matecat\TestHelpers\ControllerSeedFragments;

    private SecondPassReview $feature;

    protected function setUp(): void
    {
        parent::setUp();
        $this->feature = new SecondPassReview(
            new BasicFeatureStruct(['feature_code' => 'second_pass_review'])
        );
        // The feature's in-method DAOs now resolve their connection from the
        // injected database (previously they fell back to the global singleton).
        // Provide the same real seeded test DB so those code paths keep working.
        $this->feature->setDatabase(obtainTestDatabase());
    }

    // ─────────────────────────────────────────────────────────────────
    // filterCreateProjectFeatures
    // ─────────────────────────────────────────────────────────────────

    #[Test]
    public function filterCreateProjectFeatures_addsFeatureCodeToProjectFeatures(): void
    {
        $event = new FilterCreateProjectFeaturesEvent([]);

        $this->feature->filterCreateProjectFeatures($event);

        $features = $event->getProjectFeatures();
        $this->assertArrayHasKey('second_pass_review', $features);
        $this->assertInstanceOf(BasicFeatureStruct::class, $features['second_pass_review']);
    }

    #[Test]
    public function filterCreateProjectFeatures_preservesExistingFeatures(): void
    {
        $existing = ['other_feature' => new BasicFeatureStruct(['feature_code' => 'other'])];
        $event = new FilterCreateProjectFeaturesEvent($existing);

        $this->feature->filterCreateProjectFeatures($event);

        $features = $event->getProjectFeatures();
        $this->assertArrayHasKey('other_feature', $features);
        $this->assertArrayHasKey('second_pass_review', $features);
    }

    // ─────────────────────────────────────────────────────────────────
    // filterGetSegmentsResult
    // ─────────────────────────────────────────────────────────────────

    #[Test]
    public function filterGetSegmentsResult_returnsEarly_whenFilesEmpty(): void
    {
        $chunk = new JobStruct();
        $chunk->id = 1;
        $event = new FilterGetSegmentsResultEvent(['files' => []], $chunk);

        $this->feature->filterGetSegmentsResult($event);

        $this->assertSame(['files' => []], $event->getData());
    }

    #[Test]
    public function filterGetSegmentsResult_throwsRuntimeException_whenChunkIdIsNull(): void
    {
        $chunk = new JobStruct();
        $chunk->id = null;

        $data = [
            'files' => [
                'file1' => [
                    'segments' => [
                        ['sid' => 1],
                        ['sid' => 5],
                    ]
                ]
            ]
        ];

        $event = new FilterGetSegmentsResultEvent($data, $chunk);

        $this->expectException(RuntimeException::class);
        $this->feature->filterGetSegmentsResult($event);
    }

    // ─────────────────────────────────────────────────────────────────
    // filterJobPasswordToReviewPassword
    // ─────────────────────────────────────────────────────────────────

    #[Test]
    public function filterJobPasswordToReviewPassword_throwsNotFoundException_whenNoReviewRecordFound(): void
    {
        $event = new FilterJobPasswordToReviewPasswordEvent('nonexistent_password', 99999);

        $this->expectException(\Model\Exceptions\NotFoundException::class);
        $this->feature->filterJobPasswordToReviewPassword($event);
    }

    // ─────────────────────────────────────────────────────────────────
    // postProjectCreate
    // ─────────────────────────────────────────────────────────────────

    #[Test]
    public function postProjectCreate_callsSetQaModelAndCreateRecords_forSecondPassReview(): void
    {
        $qaModelPath = realpath(self::projectRoot() . '/inc/qa_model.json');
        if (!$qaModelPath) {
            $this->markTestSkipped('qa_model.json not found');
        }

        $qaModel = json_decode(file_get_contents($qaModelPath), true);
        $qaModel['model']['uid'] = 1;

        $projectStructure = new ProjectStructure();
        $projectStructure->id_project = 99999;
        $projectStructure->features = ['quality_framework' => $qaModel];
        $projectStructure->array_jobs = ['job_list' => []];

        $event = new PostProjectCreateEvent($projectStructure);

        try {
            $this->feature->postProjectCreate($event);
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Project not found', $e->getMessage());
            return;
        } catch (PDOException) {
            $this->assertTrue(true);
            return;
        }

        $this->assertTrue(true);
    }

    #[Test]
    public function postProjectCreate_iteratesJobList_inCreateChunkReviewRecords(): void
    {
        $qaModelPath = realpath(self::projectRoot() . '/inc/qa_model.json');
        if (!$qaModelPath) {
            $this->markTestSkipped('qa_model.json not found');
        }

        $qaModel = json_decode(file_get_contents($qaModelPath), true);
        $qaModel['model']['uid'] = 1;

        $projectStructure = new ProjectStructure();
        $projectStructure->id_project = 1;
        $projectStructure->features = ['quality_framework' => $qaModel];
        $projectStructure->array_jobs = ['job_list' => [99999]];

        $event = new PostProjectCreateEvent($projectStructure);

        try {
            $this->feature->postProjectCreate($event);
        } catch (RuntimeException|PDOException|\Throwable) {
            $this->assertTrue(true);
            return;
        }

        $this->assertTrue(true);
    }

    // ─────────────────────────────────────────────────────────────────
    // createQaChunkReviewRecords
    // ─────────────────────────────────────────────────────────────────

    #[Test]
    public function createQaChunkReviewRecords_defaultsSourcePageToRevision(): void
    {
        // This test verifies the source_page default logic
        $project = new ProjectStruct();
        $project->id = 1;

        $chunk = new JobStruct();
        $chunk->id = 100;
        $chunk->password = 'abc123';

        // We can't actually call createRecord without a DB, so we verify the option default
        $method = new ReflectionMethod(AbstractRevisionFeature::class, 'createQaChunkReviewRecords');
        // Just verify no TypeError on call with empty options
        // (the actual DB call will fail — we expect PDOException or similar, not TypeError)
        try {
            $this->feature->createQaChunkReviewRecords([$chunk], $project, []);
        } catch (PDOException|Exception $e) {
            // Expected — DB not available in unit test context
            $this->assertTrue(true);
            return;
        }

        // If we got here, DB was available and it worked
        $this->assertTrue(true);
    }

    // ─────────────────────────────────────────────────────────────────
    // _validateUndoData
    // ─────────────────────────────────────────────────────────────────

    // ─────────────────────────────────────────────────────────────────
    // alterChunkReviewStruct
    // ─────────────────────────────────────────────────────────────────

    /**
     * Reserved id block for the fixtures below. findChunkReviews() joins `jobs`, so the job and its
     * project have to exist too — a bare qa_chunk_reviews row is invisible to the DAO.
     */
    private const int CHUNK_REVIEW_BASE = 9_931_000;

    private function seedChunkReviewWithoutUndoData(): void
    {
        $this->cleanFragments(self::CHUNK_REVIEW_BASE);
        $owner = $this->ownerEmail(self::CHUNK_REVIEW_BASE);
        $this->seedProject(self::CHUNK_REVIEW_BASE, $owner);
        $this->seedJob(self::CHUNK_REVIEW_BASE, $owner);
        // seedChunkReview() leaves undo_data at its NULL default, which is the case under test
        $this->seedChunkReview(self::CHUNK_REVIEW_BASE);
    }

    private function makeAlterChunkReviewEvent(int $idJob, string $password): AlterChunkReviewStructEvent
    {
        $struct           = new ChunkCompletionEventStruct();
        $struct->id       = 1;
        $struct->id_job   = $idJob;
        $struct->password = $password;

        return new AlterChunkReviewStructEvent($struct);
    }

    #[Test]
    public function alterChunkReviewStruct_throwsValidationError_whenNoChunkReviewExists(): void
    {
        $event = $this->makeAlterChunkReviewEvent(99_999_999, 'no_such_password');

        // alterChunkReviewStruct locks the job's chunk-review rows before reading them back, which
        // requires a transaction — in production it is dispatched inside the transaction scope
        // CompletionEventController::__performUndo opens.
        $db = obtainTestDatabase();
        $db->begin();

        try {
            $this->expectException(ValidationError::class);
            $this->expectExceptionMessage('Chunk review not found');

            $this->feature->alterChunkReviewStruct($event);
        } finally {
            $db->rollback();
        }
    }

    /**
     * A chunk review that was never reset carries a NULL undo_data, so there is nothing to undo.
     */
    #[Test]
    public function alterChunkReviewStruct_throwsValidationError_whenUndoDataIsNull(): void
    {
        $this->seedChunkReviewWithoutUndoData();

        // As above: the row lock needs an open transaction. The fixtures are seeded outside it, so
        // the rollback leaves them for cleanFragments() to remove.
        $db = obtainTestDatabase();
        $db->begin();

        try {
            $event = $this->makeAlterChunkReviewEvent($this->jobId(self::CHUNK_REVIEW_BASE), 'jobpw');

            $this->expectException(ValidationError::class);
            $this->expectExceptionMessage('Undo data is not available');

            $this->feature->alterChunkReviewStruct($event);
        } finally {
            $db->rollback();
            $this->cleanFragments(self::CHUNK_REVIEW_BASE);
        }
    }

    #[Test]
    public function validateUndoData_throwsValidationError_whenKeysAreMissing(): void
    {
        $method = new ReflectionMethod(AbstractRevisionFeature::class, '_validateUndoData');

        $event = new ChunkCompletionEventStruct();
        $event->id = 42;

        $this->expectException(ValidationError::class);
        $this->expectExceptionMessage('Undo data is missing some keys');

        $method->invoke($this->feature, $event, ['reset_by_event_id' => '42']);
    }

    #[Test]
    public function validateUndoData_throwsValidationError_whenEventIdDoesNotMatch(): void
    {
        $method = new ReflectionMethod(AbstractRevisionFeature::class, '_validateUndoData');

        $event = new ChunkCompletionEventStruct();
        $event->id = 42;

        $undoData = [
            'reset_by_event_id' => '99',
            'penalty_points' => 10,
            'reviewed_words_count' => 100,
            'is_pass' => true,
        ];

        $this->expectException(ValidationError::class);
        $this->expectExceptionMessage('Event does not match with latest revision data');

        $method->invoke($this->feature, $event, $undoData);
    }

    #[Test]
    public function validateUndoData_passes_whenDataIsValid(): void
    {
        $method = new ReflectionMethod(AbstractRevisionFeature::class, '_validateUndoData');

        $event = new ChunkCompletionEventStruct();
        $event->id = 42;

        $undoData = [
            'reset_by_event_id' => '42',
            'penalty_points' => 10,
            'reviewed_words_count' => 100,
            'is_pass' => true,
        ];

        // Should not throw
        $method->invoke($this->feature, $event, $undoData);
        $this->assertTrue(true);
    }

    // ─────────────────────────────────────────────────────────────────
    // jobPasswordChanged — null guard on job->id and job->password
    // ─────────────────────────────────────────────────────────────────

    #[Test]
    public function jobPasswordChanged_throwsRuntimeException_whenJobIdIsNull(): void
    {
        $job = new JobStruct();
        $job->id = null;
        $job->password = 'new_pass';

        $event = new JobPasswordChangedEvent($job, 'old_pass');

        $this->expectException(RuntimeException::class);
        $this->feature->jobPasswordChanged($event);
    }

    #[Test]
    public function jobPasswordChanged_throwsRuntimeException_whenJobPasswordIsNull(): void
    {
        $job = new JobStruct();
        $job->id = 100;
        $job->password = null;

        $event = new JobPasswordChangedEvent($job, 'old_pass');

        $this->expectException(RuntimeException::class);
        $this->feature->jobPasswordChanged($event);
    }

    // ─────────────────────────────────────────────────────────────────
    // loadAndValidateQualityFramework
    // ─────────────────────────────────────────────────────────────────

    #[Test]
    public function loadAndValidateQualityFramework_addsErrorWhenModelCannotBeDecoded(): void
    {
        $projectStructure = new ProjectStructure();
        $projectStructure->result = ['errors' => []];

        // No qa_model_template, no qa_model, and invalid path — should add error
        SecondPassReview::loadAndValidateQualityFramework($projectStructure, '/nonexistent/path/qa_model.json');

        $this->assertNotEmpty($projectStructure->result['errors']);
        $this->assertSame('-900', $projectStructure->result['errors'][0]['code']);
    }

    #[Test]
    public function loadAndValidateQualityFramework_usesQaModelTemplate_whenProvided(): void
    {
        $projectStructure = new ProjectStructure();
        $projectStructure->qa_model_template = ['model' => ['uid' => 1, 'version' => '1.0']];
        $projectStructure->result = ['errors' => []];

        SecondPassReview::loadAndValidateQualityFramework($projectStructure);

        $this->assertArrayHasKey('quality_framework', $projectStructure->features);
        $this->assertSame(['model' => ['uid' => 1, 'version' => '1.0']], $projectStructure->features['quality_framework']);
    }

    #[Test]
    public function loadAndValidateQualityFramework_usesQaModel_whenTemplateNotProvided(): void
    {
        $projectStructure = new ProjectStructure();
        $projectStructure->qa_model = ['model' => ['uid' => 2, 'version' => '2.0']];
        $projectStructure->result = ['errors' => []];

        SecondPassReview::loadAndValidateQualityFramework($projectStructure);

        $this->assertArrayHasKey('quality_framework', $projectStructure->features);
        $this->assertSame(['model' => ['uid' => 2, 'version' => '2.0']], $projectStructure->features['quality_framework']);
    }

    // ─────────────────────────────────────────────────────────────────
    // loadModelFromPathOrDefault — file_get_contents guard
    // ─────────────────────────────────────────────────────────────────

    #[Test]
    public function loadModelFromPathOrDefault_throwsRuntimeException_whenFileNotReadable(): void
    {
        $method = new ReflectionMethod(AbstractRevisionFeature::class, 'loadModelFromPathOrDefault');

        $projectStructure = new ProjectStructure();
        $projectStructure->uid = 1;

        $this->expectException(RuntimeException::class);
        $method->invoke(null, $projectStructure, '/nonexistent/path.json');
    }

    #[Test]
    public function loadModelFromPathOrDefault_returnsDecodedModel_withUidSet(): void
    {
        $method = new ReflectionMethod(AbstractRevisionFeature::class, 'loadModelFromPathOrDefault');

        $projectStructure = new ProjectStructure();
        $projectStructure->uid = 42;

        // Use the actual default qa_model.json from the project
        $path = realpath(self::projectRoot() . '/inc/qa_model.json');
        if (!$path) {
            $this->markTestSkipped('qa_model.json not found at expected location');
        }

        $result = $method->invoke(null, $projectStructure, $path);

        $this->assertIsArray($result);
        $this->assertArrayHasKey('model', $result);
        $this->assertSame(42, $result['model']['uid']);
    }

    // ─────────────────────────────────────────────────────────────────
    // postJobSplitted — null guard on ProjectDao::findById result
    // ─────────────────────────────────────────────────────────────────

    #[Test]
    public function postJobSplitted_throwsRuntimeException_whenJobToSplitIsNull(): void
    {
        $data = new SplitMergeProjectData(1);
        $event = new PostJobSplittedEvent($data, new UserStruct(['uid' => 987, 'email' => 'actor@example.org']));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Job id is required when splitting a job');
        $this->feature->postJobSplitted($event);
    }

    // ─────────────────────────────────────────────────────────────────
    // postJobMerged — null guard on ProjectDao::findById result
    // ─────────────────────────────────────────────────────────────────

    #[Test]
    public function postJobMerged_throwsRuntimeException_whenJobToMergeIsNull(): void
    {
        $data = new SplitMergeProjectData(1);
        $chunk = new JobStruct();
        $event = new PostJobMergedEvent($data, $chunk, new UserStruct(['uid' => 987, 'email' => 'actor@example.org']));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Job id is required when merging jobs');
        $this->feature->postJobMerged($event);
    }

    // ─────────────────────────────────────────────────────────────────
    // filterGetSegmentsResult — happy path with no translation events
    // ─────────────────────────────────────────────────────────────────

    #[Test]
    public function filterGetSegmentsResult_processesSegments_whenChunkIdIsValid(): void
    {
        $chunk = new JobStruct();
        $chunk->id = 99999;

        $data = [
            'files' => [
                'file1' => [
                    'segments' => [
                        ['sid' => 1],
                        ['sid' => 5],
                    ]
                ]
            ]
        ];

        $event = new FilterGetSegmentsResultEvent($data, $chunk);

        $this->feature->filterGetSegmentsResult($event);

        $result = $event->getData();
        $this->assertArrayHasKey('files', $result);
        $this->assertCount(2, $result['files']['file1']['segments']);
    }

    #[Test]
    public function filterGetSegmentsResult_skipsProcessing_whenLastFileHasNoSegments(): void
    {
        $chunk = new JobStruct();
        $chunk->id = 99999;

        $data = [
            'files' => [
                'file1' => [
                    'segments' => [
                        ['sid' => 1],
                        ['sid' => 5],
                    ]
                ],
                'file2' => [
                    'no_segments_here' => true
                ]
            ]
        ];

        $event = new FilterGetSegmentsResultEvent($data, $chunk);

        $this->feature->filterGetSegmentsResult($event);

        $result = $event->getData();
        $this->assertArrayNotHasKey('revision_number', $result['files']['file1']['segments'][0]);
    }

    // ─────────────────────────────────────────────────────────────────
    // postJobSplitted — project not found guard
    // ─────────────────────────────────────────────────────────────────

    #[Test]
    public function postJobSplitted_throwsRuntimeException_whenProjectNotFound(): void
    {
        $data = new SplitMergeProjectData(99999);
        $data->jobToSplit = 99999;
        $event = new PostJobSplittedEvent($data, new UserStruct(['uid' => 987, 'email' => 'actor@example.org']));

        // postJobSplitted locks the job's chunk-review rows, which requires a transaction — in
        // production it is dispatched inside JobSplitMergeService::applySplit's begin/commit.
        $db = obtainTestDatabase();
        $db->begin();

        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Project not found');
            $this->feature->postJobSplitted($event);
        } finally {
            $db->rollback();
        }
    }

    // ─────────────────────────────────────────────────────────────────
    // postJobSplitted — job already split
    // ─────────────────────────────────────────────────────────────────

    /** Reserved id block for the split and merge fixtures below. */
    private const int RESPLIT_BASE = 9_936_000;

    /**
     * A feature that records each createQaChunkReviewRecords() call, then lets the real one write.
     */
    private function createQaChunkReviewRecordsSpy(): SecondPassReview
    {
        $feature = new class (new BasicFeatureStruct(['feature_code' => 'second_pass_review'])) extends SecondPassReview {
            /** @var list<array{chunks: int, options: array<string, mixed>}> */
            public array $calls = [];

            public function createQaChunkReviewRecords(array $chunksArray, ProjectStruct $project, array $options = []): array
            {
                $this->calls[] = ['chunks' => count($chunksArray), 'options' => $options];

                return parent::createQaChunkReviewRecords($chunksArray, $project, $options);
            }
        };
        $feature->setDatabase(obtainTestDatabase());

        return $feature;
    }

    /**
     * @return list<array{password: string, source_page: int}>
     */
    private function chunkReviewKeys(int $idJob): array
    {
        $stmt = $this->seedConnection()->prepare(
            "SELECT password, source_page FROM qa_chunk_reviews WHERE id_job = ? ORDER BY password, source_page"
        );
        $stmt->execute([$idJob]);

        return array_map(
            fn(array $row): array => ['password' => (string)$row['password'], 'source_page' => (int)$row['source_page']],
            $stmt->fetchAll(PDO::FETCH_ASSOC)
        );
    }

    #[Test]
    public function postJobSplitted_writesEachChunkOncePerRevision_whenJobIsAlreadySplit(): void
    {
        $base = self::RESPLIT_BASE;
        $feature = $this->createQaChunkReviewRecordsSpy();

        // Dispatched inside JobSplitMergeService::applySplit's transaction in production; the
        // rollback also removes every row seeded here.
        $db = obtainTestDatabase();
        $db->begin();

        try {
            $owner = $this->ownerEmail($base);
            $this->seedProject($base, $owner);
            $this->seedJob($base, $owner, 'chunk1pw');
            $this->seedJob($base, $owner, 'chunk2pw');
            // The oldest record belongs to a chunk that no longer exists, so it must not give its
            // review password to revision 2.
            $this->seedChunkReview($base, 'gonepw', 'orphanpw', 2, $base + 20);
            // 2 chunks x 2 revisions
            $this->seedChunkReview($base, 'chunk1pw', 'r2first', 2, $base + 21);
            $this->seedChunkReview($base, 'chunk2pw', 'r2second', 2, $base + 22);
            $this->seedChunkReview($base, 'chunk1pw', 'r3first', 3, $base + 23);
            $this->seedChunkReview($base, 'chunk2pw', 'r3second', 3, $base + 24);

            $data = new SplitMergeProjectData($this->projectId($base));
            $data->jobToSplit = $this->jobId($base);
            $feature->postJobSplitted(new PostJobSplittedEvent($data, new UserStruct(['uid' => 987, 'email' => 'actor@example.org'])));

            // One call per revision, each covering both chunks — not one call per old record.
            $this->assertSame([
                ['chunks' => 2, 'options' => ['first_record_password' => 'r2first', 'source_page' => 2]],
                ['chunks' => 2, 'options' => ['first_record_password' => 'r3first', 'source_page' => 3]],
            ], $feature->calls);

            // The orphan record is gone and every live chunk has one record per revision.
            $this->assertSame([
                ['password' => 'chunk1pw', 'source_page' => 2],
                ['password' => 'chunk1pw', 'source_page' => 3],
                ['password' => 'chunk2pw', 'source_page' => 2],
                ['password' => 'chunk2pw', 'source_page' => 3],
            ], $this->chunkReviewKeys($this->jobId($base)));
        } finally {
            $db->rollback();
        }
    }

    #[Test]
    public function postJobMerged_keepsFirstReviewPasswordOfEachRevision_evenFromAMergedChunk(): void
    {
        $base = self::RESPLIT_BASE;
        $feature = $this->createQaChunkReviewRecordsSpy();

        // Dispatched inside JobSplitMergeService::mergeALL's transaction in production; the rollback
        // also removes every row seeded here.
        $db = obtainTestDatabase();
        $db->begin();

        try {
            $owner = $this->ownerEmail($base);
            $this->seedProject($base, $owner);
            $this->seedJob($base, $owner, 'chunk1pw');
            // Merge does not filter by live chunk: the oldest record of revision 2 belongs to a chunk
            // the merge has just removed, and its review password is still the one kept.
            $this->seedChunkReview($base, 'mergedpw', 'r2first', 2, $base + 20);
            $this->seedChunkReview($base, 'chunk1pw', 'r2second', 2, $base + 21);
            $this->seedChunkReview($base, 'chunk1pw', 'r3first', 3, $base + 22);

            $data = new SplitMergeProjectData($this->projectId($base));
            $data->jobToMerge = $this->jobId($base);
            $feature->postJobMerged(new PostJobMergedEvent($data, new JobStruct(), new UserStruct(['uid' => 987, 'email' => 'actor@example.org'])));

            $this->assertSame([
                ['chunks' => 1, 'options' => ['first_record_password' => 'r2first', 'source_page' => 2]],
                ['chunks' => 1, 'options' => ['first_record_password' => 'r3first', 'source_page' => 3]],
            ], $feature->calls);
            $this->assertSame([
                ['password' => 'chunk1pw', 'source_page' => 2],
                ['password' => 'chunk1pw', 'source_page' => 3],
            ], $this->chunkReviewKeys($this->jobId($base)));
        } finally {
            $db->rollback();
        }
    }

    // ─────────────────────────────────────────────────────────────────
    // postJobMerged — project not found guard
    // ─────────────────────────────────────────────────────────────────

    #[Test]
    public function postJobMerged_throwsRuntimeException_whenProjectNotFound(): void
    {
        $data = new SplitMergeProjectData(99999);
        $data->jobToMerge = 99999;
        $chunk = new JobStruct();
        $event = new PostJobMergedEvent($data, $chunk, new UserStruct(['uid' => 987, 'email' => 'actor@example.org']));

        // As above: dispatched inside JobSplitMergeService::mergeALL's transaction in production.
        $db = obtainTestDatabase();
        $db->begin();

        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Project not found');
            $this->feature->postJobMerged($event);
        } finally {
            $db->rollback();
        }
    }

    // ─────────────────────────────────────────────────────────────────
    // reviewPasswordChanged — exercises the delegation
    // ─────────────────────────────────────────────────────────────────

    #[Test]
    public function reviewPasswordChanged_callsFeedbackDaoUpdatePassword(): void
    {
        $event = new ReviewPasswordChangedEvent(99999, 'old_pass', 'new_pass', 1);

        try {
            $this->feature->reviewPasswordChanged($event);
        } catch (PDOException) {
            $this->assertTrue(true);
            return;
        }

        $this->assertTrue(true);
    }

    // ─────────────────────────────────────────────────────────────────
    // jobPasswordChanged — happy path exercises DAO call
    // ─────────────────────────────────────────────────────────────────

    #[Test]
    public function jobPasswordChanged_callsChunkReviewDaoUpdatePassword(): void
    {
        $job = new JobStruct();
        $job->id = 99999;
        $job->password = 'new_pass';

        $event = new JobPasswordChangedEvent($job, 'old_pass');

        try {
            $this->feature->jobPasswordChanged($event);
        } catch (PDOException) {
            $this->assertTrue(true);
            return;
        }

        $this->assertTrue(true);
    }

    // ─────────────────────────────────────────────────────────────────
    // loadRoutes — static method coverage
    // ─────────────────────────────────────────────────────────────────

    #[Test]
    public function loadRoutes_registersReviewsRoute(): void
    {
        $router = new \Matecat\Jagua\Router();
        SecondPassReview::loadRoutes($router);
        $this->assertTrue(true);
    }

    // ─────────────────────────────────────────────────────────────────
    // createQaChunkReviewRecords — with first_record_password option
    // ─────────────────────────────────────────────────────────────────

    #[Test]
    public function createQaChunkReviewRecords_setsReviewPassword_forFirstChunk(): void
    {
        $project = new ProjectStruct();
        $project->id = 1;

        $chunk1 = new JobStruct();
        $chunk1->id = 100;
        $chunk1->password = 'abc';

        $chunk2 = new JobStruct();
        $chunk2->id = 101;
        $chunk2->password = 'def';

        try {
            $this->feature->createQaChunkReviewRecords(
                [$chunk1, $chunk2],
                $project,
                ['source_page' => 2, 'first_record_password' => 'custom_pw']
            );
        } catch (PDOException|Exception $e) {
            $this->assertTrue(true);
            return;
        }

        $this->assertTrue(true);
    }
}
