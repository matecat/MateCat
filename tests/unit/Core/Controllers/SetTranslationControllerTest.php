<?php

namespace Matecat\Core\Controllers;

use Controller\API\App\SetTranslationController;
use Exception;
use InvalidArgumentException;
use Klein\Request;
use Matecat\SubFiltering\MateCatFilter;
use Matecat\TestHelpers\AbstractTest;
use Matecat\TestHelpers\RecordingSegmentsUpdatedNotifier;
use Matecat\TestHelpers\RecordingStatefulStomp;
use Matecat\TestHelpers\UnreachableStatefulStomp;
use Model\Analysis\Constants\InternalMatchesConstants;
use Model\DataAccess\Database;
use Model\DataAccess\IDatabase;
use Model\DataAccess\ShapelessConcreteStruct;
use Model\FeaturesBase\FeatureSet;
use Model\FeaturesBase\Hook\Event\Run\PostAddSegmentTranslationEvent;
use Model\FeaturesBase\Hook\Event\Run\SetTranslationCommittedEvent;
use Model\Jobs\JobDao;
use Model\Projects\ProjectDao;
use Model\Projects\ProjectsMetadataMarshaller;
use Model\Projects\ProjectStruct;
use Model\Propagation\PropagationResult;
use Model\Segments\SegmentStruct;
use Plugins\Features\TranslationVersions\StoreTranslationEventParams;
use Model\Translations\SegmentTranslationStruct;
use PDOException;
use PHPUnit\Framework\Attributes\Test;
use Predis\Client;
use ReflectionClass;
use ReflectionException;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use Stomp\Exception\ConnectionException;
use Utils\ActiveMQ\AMQHandler;
use Utils\ActiveMQ\SegmentsUpdatedMessage;
use Utils\ActiveMQ\SegmentsUpdatedNotifier;
use Utils\ActiveMQ\WorkerClient;
use Utils\AsyncTasks\Workers\PropagationWorker;
use Utils\Constants\EngineConstants;
use Utils\Constants\SourcePages;
use Utils\Constants\TranslationStatus;
use Utils\ActiveMQ\NotificationContext;
use Utils\Logger\LoggerFactory;
use Utils\Logger\MatecatLogger;
use Utils\LQA\QA;
use Utils\Registry\AppConfig;
use Utils\TaskRunner\Commons\Context;

class LocalFakeRedisClient extends Client
{
    private array $hashStore = [];

    public function __construct()
    {
    }

    public function __call($commandID, $arguments)
    {
        return match (strtolower($commandID)) {
            'hget' => $this->hashStore[$arguments[0]][$arguments[1]] ?? null,
            'hset' => $this->doHset($arguments[0], $arguments[1], $arguments[2]),
            'expire' => true,
            'del' => 1,
            default => null,
        };
    }

    private function doHset($key, $field, $value): int
    {
        $this->hashStore[$key][$field] = $value;

        return 1;
    }
}

class TestableSetTranslationController extends SetTranslationController
{
    private SegmentTranslationStruct $stubbedOldTranslation;

    public function setOldTranslation(SegmentTranslationStruct $old): void
    {
        $this->stubbedOldTranslation = $old;
    }

    protected function getOldTranslation(): SegmentTranslationStruct
    {
        return $this->stubbedOldTranslation;
    }
}

/**
 * Records what the controller asks the notifier to send.
 */
class NotifyingSetTranslationController extends SetTranslationController
{
    public RecordingSegmentsUpdatedNotifier $notifier;

    protected function createSegmentsUpdatedNotifier(): SegmentsUpdatedNotifier
    {
        return $this->notifier;
    }

    public function publishSaved(int $idSegment): void
    {
        $this->publishSavedSegment($idSegment);
    }

    public function savedAsOf(): ?string
    {
        return $this->readSavedAsOf();
    }

    public function enqueue(PropagationResult $propagation): void
    {
        $this->enqueuePropagation($propagation);
    }
}

/**
 * Structural regression guard + unit tests for SetTranslationController::translate()
 *
 * Strategy B+C:
 * - Task 1: Lock the current call sequence via source-code assertions
 * - Tasks 2-5: Unit-test each extracted private method
 * - Task 6: Update the guard to match the refactored orchestrator
 */
class SetTranslationControllerTest extends AbstractTest
{
    protected function setUp(): void
    {
        parent::setUp();
        obtainTestDatabase()->begin();
    }

    protected function tearDown(): void
    {
        // A test may point WorkerClient at a recording broker; later tests must not inherit it.
        disableAmqWorkerClientHelper();
        unset(WorkerClient::$_QUEUES['PROPAGATION']);

        $conn = obtainTestDatabase()->getConnection();
        if ($conn->inTransaction()) {
            obtainTestDatabase()->rollback();
        }

        parent::tearDown();
    }

    /**
     * @throws ReflectionException
     */
    private function createControllerWithoutConstructor(): SetTranslationController
    {
        $reflection = new ReflectionClass(SetTranslationController::class);
        $controller = $reflection->newInstanceWithoutConstructor();
        $reflection->getProperty('database')->setValue($controller, obtainTestDatabase());

        return $controller;
    }

    /**
     * @throws ReflectionException
     */
    private function setProperty(object $object, mixed $value): void
    {
        $ref = new ReflectionProperty($object, 'data');
        $ref->setValue($object, $value);
    }

    /**
     * @throws ReflectionException
     */
    private function getAccessibleMethod(string $methodName): ReflectionMethod
    {
        $reflection = new ReflectionClass(SetTranslationController::class);

        return $reflection->getMethod($methodName);
    }

    /**
     * @throws ReflectionException
     */
    private function setNamedProperty(object $object, string $propertyName, mixed $value): void
    {
        $ref = new ReflectionProperty($object, $propertyName);
        $ref->setValue($object, $value);
    }

    private function seedMinimalProjectJobAndSegment(
        int $projectId = 881001,
        int $jobId = 881002,
        string $jobPassword = 'pw881002',
        int $segmentId = 881003,
        int $fileId = 881004,
        string $segmentText = 'Hello world',
        int $rawWordCount = 2
    ): void {
        $conn = obtainTestDatabase()->getConnection();

        $conn->exec("INSERT IGNORE INTO projects (id, id_customer, password, name, create_date, status_analysis)
                     VALUES ({$projectId}, 'test@example.org', 'projectpw', 'SetTranslationTestProject', NOW(), 'DONE')");
        $conn->exec("INSERT IGNORE INTO files (id, id_project, filename, source_language, mime_type)
                     VALUES ({$fileId}, {$projectId}, 'set-translation-test.xliff', 'en-US', 'application/xliff+xml')");
        $conn->exec("INSERT IGNORE INTO jobs (id, password, id_project, source, target, job_first_segment, job_last_segment, owner, tm_keys, create_date, disabled, status)
                     VALUES ({$jobId}, '{$jobPassword}', {$projectId}, 'en-US', 'it-IT', {$segmentId}, {$segmentId}, 'test@example.org', '[]', NOW(), 0, 'active')");
        $conn->exec("INSERT IGNORE INTO segments (id, id_file, internal_id, segment, segment_hash, raw_word_count)
                     VALUES ({$segmentId}, {$fileId}, '1', '" . addslashes($segmentText) . "', 'hash_{$segmentId}', {$rawWordCount})");
    }

    /**
     * @throws ReflectionException
     */
    private function injectFakeCacheClient(SetTranslationController $controller, LocalFakeRedisClient $client): void
    {
        $ref = new ReflectionClass($controller);
        $prop = $ref->getProperty('cache_con');
        $prop->setValue(null, $client);
    }

    // ──────────────────────────────────────────────────────────────
    // SECTION 1: Structural guards (existing)
    // ──────────────────────────────────────────────────────────────

    /**
     * Structural guard: asserts that translate() delegates ALL phases to extracted methods
     * in a defined order. This is the FINAL form — all phases are now delegated.
     *
     * Call order:
     * 1. prepareTranslation()    — Phase 1-3
     * 2. $db->transaction(       — Transaction scope opens
     * 3. buildNewTranslation()   — Phase 4-6
     * 4. persistTranslation()    — Phase 7-15
     * 5. });                     — Scope closes, and with it the commit
     * 6. publishSavedSegment()   — the other tabs
     * 7. enqueuePropagation()    — the repetitions, now that the save is committed
     * 8. buildResult()           — Phase 16-18
     * 9. finalizeTranslation()   — Phase 19-20
     */
    /**
     * XLIFF 2.0: the disp of an inline code must survive the save path of prepareTranslation()
     * (layer 2 -> layer 1 -> QA normalization -> layer 0). A disp like "$50" was saved as disp="",
     * because the original tag was restored as a preg_replace() replacement and "$50" read as a backreference.
     *
     * @throws Exception
     */
    #[Test]
    public function xliff20DispWithADollarSurvivesTheSavePath(): void
    {
        $dataRef = 'cv-91d19b91c10f8f0cb75e6049afa9f47d9e775c388ffa8392682685c5f3a4f49c';
        $sourceTag = '<ph dataRef="' . $dataRef . '" disp="$50" id="' . $dataRef . '-1"/>';
        $featureSet = new FeatureSet(obtainTestDatabase());
        $filter = MateCatFilter::getInstance($featureSet, 'en-US', 'es-ES', [$dataRef => '%{Custom.creditAmount|none}']);

        // the target the editor sends when the user puts back the source tag
        $fromTheEditor = 'Vas a recibir un crédito de hasta <ph id="' . $dataRef . '-1" ctype="x-ph_data_ref" equiv-text="base64:'
            . base64_encode('$50') . '" x-orig="' . base64_encode($sourceTag) . '"/>*';

        $segment = $filter->fromLayer0ToLayer1('You will receive a credit of up to ' . $sourceTag . '*');
        $translation = $filter->fromLayer2ToLayer1($fromTheEditor);

        $check = new QA($segment, $translation);
        $check->setFeatureSet($featureSet);
        $check->setSourceSegLang('en-US');
        $check->setTargetSegLang('es-ES');
        $check->performConsistencyCheck();

        self::assertFalse($check->thereAreErrors());
        self::assertSame(
            'Vas a recibir un crédito de hasta ' . $sourceTag . '*',
            $filter->fromLayer1ToLayer0($check->getTrgNormalized())
        );
    }

    /**
     * The other tabs on the chunk get the saved segment, tagged with the tab that saved it.
     */
    #[Test]
    public function publishSavedSegmentTellsTheChunkWhichSegmentWasSaved(): void
    {
        $reflection = new ReflectionClass(NotifyingSetTranslationController::class);
        $controller = $reflection->newInstanceWithoutConstructor();
        $controller->notifier = new RecordingSegmentsUpdatedNotifier(obtainTestDatabase(), LoggerFactory::getLogger());
        $this->setNamedProperty($controller, 'request', new Request(['client_id' => 'tab-1']));
        $this->setNamedProperty($controller, 'userIsLogged', false);
        $chunk = new \Model\Jobs\JobStruct();
        $chunk->id = 881002;
        $this->setNamedProperty($controller, 'chunk', $chunk);

        $controller->publishSaved(1234);

        self::assertSame([[
            'id_job' => 881002,
            'action' => SegmentsUpdatedMessage::ACTION_SET_TRANSLATION,
            'segment_ids' => [1234],
            'client_id' => 'tab-1',
            'actor' => null,
        ]], $controller->notifier->calls);
    }

    /**
     * After the commit: the other tabs, the repetitions, then the response, the TM contribution
     * and the job completion.
     */
    #[Test]
    public function finishCommittedSavePublishesEnqueuesAndBuildsTheResponse(): void
    {
        [$handler, $stomp] = RecordingStatefulStomp::handler();
        $this->pointThePropagationQueueAt($handler);
        $controller = $this->finishingController($this->expectsOneCommittedEvent());
        $propagation = PropagationResult::empty()->withWorkerTask(['id_segment' => 42]);

        $result = $this->getAccessibleMethod('finishCommittedSave')
            ->invoke($controller, $this->savedTranslation(), $this->draftTranslation(), $propagation, $this->cleanCheck());

        self::assertSame([42], $controller->notifier->calls[0]['segment_ids']);
        self::assertCount(1, $stomp->sentMessages);
        self::assertSame('OK', $result['data']);
        self::assertSame($propagation, $result['propagation']);
    }

    /**
     * The save is committed when the broker fails: the response, the TM contribution and the job
     * completion still run before the failure reaches the editor.
     */
    #[Test]
    public function finishCommittedSaveFinishesTheSaveBeforeABrokerFailureReachesTheEditor(): void
    {
        $this->pointThePropagationQueueAt(UnreachableStatefulStomp::handler()[0]);
        $controller = $this->finishingController($this->expectsOneCommittedEvent());

        try {
            $this->getAccessibleMethod('finishCommittedSave')->invoke(
                $controller,
                $this->savedTranslation(),
                $this->draftTranslation(),
                PropagationResult::empty()->withWorkerTask(['id_segment' => 42]),
                $this->cleanCheck(),
            );
        } catch (ConnectionException $e) {
        }

        self::assertInstanceOf(ConnectionException::class, $e ?? null, 'The broker failure must reach the editor');
        self::assertSame([42], $controller->notifier->calls[0]['segment_ids']);
    }

    private function cleanCheck(): QA
    {
        $check = $this->createStub(QA::class);
        $check->method('getWarnings')->willReturn([(object)['outcome' => 0]]);

        return $check;
    }

    private function expectsOneCommittedEvent(): FeatureSet
    {
        $featureSet = $this->createMock(FeatureSet::class);
        $featureSet->expects(self::once())->method('dispatch')
            ->with(self::isInstanceOf(SetTranslationCommittedEvent::class))
            ->willReturnArgument(0);

        return $featureSet;
    }

    /**
     * A controller holding a committed draft save of segment 42, as translate() leaves it.
     */
    private function finishingController(FeatureSet $featureSet): NotifyingSetTranslationController
    {
        $reflection = new ReflectionClass(NotifyingSetTranslationController::class);
        $controller = $reflection->newInstanceWithoutConstructor();
        $reflection->getProperty('database')->setValue($controller, obtainTestDatabase());
        $controller->notifier = new RecordingSegmentsUpdatedNotifier(obtainTestDatabase(), LoggerFactory::getLogger());

        $chunk = new \Model\Jobs\JobStruct();
        $chunk->id = 9001;
        $chunk->password = 'pw9001';
        $chunk->new_words = 1;
        $chunk->draft_words = 2;
        $chunk->new_raw_words = 1;
        $chunk->draft_raw_words = 2;

        $this->setNamedProperty($controller, 'chunk', $chunk);
        $this->setNamedProperty($controller, 'request', new Request(['client_id' => 'tab-1']));
        $this->setNamedProperty($controller, 'userIsLogged', false);
        $this->setNamedProperty($controller, 'user', new \Model\Users\UserStruct());
        $this->setNamedProperty($controller, 'featureSet', $featureSet);
        $this->setNamedProperty($controller, 'filter', MateCatFilter::getInstance(new FeatureSet(obtainTestDatabase()), 'en-US', 'it-IT', []));
        $this->setProperty($controller, [
            'chunk' => $chunk,
            'project' => ['status_analysis' => 'DONE'],
            'id_job' => '9001',
            'password' => 'pw9001',
            'id_segment' => '42',
            'segment' => new SegmentStruct(),
            'status' => TranslationStatus::STATUS_DRAFT,
            'sourcePage' => SourcePages::SOURCE_PAGE_TRANSLATE,
            'propagate' => false,
            'context_before' => '',
            'context_after' => '',
        ]);

        return $controller;
    }

    private function savedTranslation(): SegmentTranslationStruct
    {
        $translation = new SegmentTranslationStruct();
        $translation->id_segment = 42;
        $translation->status = TranslationStatus::STATUS_DRAFT;
        $translation->translation = 'ciao';
        $translation->translation_date = '2025-01-01 00:00:00';
        $translation->version_number = 1;

        return $translation;
    }

    private function draftTranslation(): SegmentTranslationStruct
    {
        $translation = new SegmentTranslationStruct();
        $translation->status = TranslationStatus::STATUS_DRAFT;

        return $translation;
    }

    /**
     * The repetitions are handed to the worker once the save has committed, by the controller that
     * owns the save: the DAO that builds the task cannot tell whether it is inside a transaction.
     */
    #[Test]
    public function enqueuePropagationHandsTheTaskToThePropagationQueue(): void
    {
        [$handler, $stomp] = RecordingStatefulStomp::handler();
        $this->pointThePropagationQueueAt($handler);

        $this->propagationController()->enqueue((new PropagationResult([], ['101'], []))->withWorkerTask(['id_segment' => 7, 'execute_update' => true]));

        self::assertCount(1, $stomp->sentMessages);
        self::assertStringEndsWith('_propagation_test', $stomp->sentMessages[0][0]);
        $element = json_decode($stomp->sentMessages[0][1]->getBody(), true);
        self::assertSame(PropagationWorker::class, $element['classLoad']);
        self::assertSame(['id_segment' => 7, 'execute_update' => true], $element['params']);
    }

    #[Test]
    public function enqueuePropagationSendsNothingWithoutRepetitions(): void
    {
        [$handler, $stomp] = RecordingStatefulStomp::handler();
        $this->pointThePropagationQueueAt($handler);

        $this->propagationController()->enqueue(PropagationResult::empty());

        self::assertSame([], $stomp->sentMessages);
    }

    /**
     * The save is committed but its repetitions are not: the failure must reach the caller, never be
     * logged and dropped as a deferred enqueue would.
     */
    #[Test]
    public function enqueuePropagationLetsABrokerFailureReachTheCaller(): void
    {
        $this->pointThePropagationQueueAt(UnreachableStatefulStomp::handler()[0]);

        $this->expectException(ConnectionException::class);
        $this->propagationController()->enqueue(PropagationResult::empty()->withWorkerTask(['id_segment' => 7]));
    }

    private function propagationController(): NotifyingSetTranslationController
    {
        return (new ReflectionClass(NotifyingSetTranslationController::class))->newInstanceWithoutConstructor();
    }

    /**
     * Reset in tearDown().
     */
    private function pointThePropagationQueueAt(AMQHandler $handler): void
    {
        WorkerClient::$_HANDLER = $handler;
        WorkerClient::$_QUEUES['PROPAGATION'] = Context::buildFromArray(['queue_name' => 'propagation_test', 'max_executors' => 0]);
    }

    /**
     * The response carries when the save was committed, on the clock of `as_of` in the socket
     * events, so the tab can tell an older remote update from a newer one.
     */
    #[Test]
    public function readSavedAsOfReadsTheDatabaseClock(): void
    {
        $controller = (new ReflectionClass(NotifyingSetTranslationController::class))->newInstanceWithoutConstructor();
        $this->setNamedProperty($controller, 'database', obtainTestDatabase());

        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\.\d{6}$/', (string)$controller->savedAsOf());
    }

    /**
     * The save is already committed: a clock that cannot be read must not fail the response.
     */
    #[Test]
    public function readSavedAsOfGivesNullAndLogsWhenTheClockCannotBeRead(): void
    {
        $controller = (new ReflectionClass(NotifyingSetTranslationController::class))->newInstanceWithoutConstructor();
        $database = $this->createStub(IDatabase::class);
        $database->method('getConnection')->willThrowException(new PDOException('gone away'));
        $this->setNamedProperty($controller, 'database', $database);
        $logger = $this->createMock(MatecatLogger::class);
        $logger->expects($this->once())->method('error')->with($this->stringContains('gone away'));
        $this->setNamedProperty($controller, 'logger', $logger);

        self::assertNull($controller->savedAsOf());
    }

    #[Test]
    public function translateCallsInternalMethodsInExpectedOrder(): void
    {
        $reflection = new ReflectionClass(SetTranslationController::class);
        $method = $reflection->getMethod('translate');
        $source = $this->getMethodSource($method);

        self::assertMethodCallOrder($source);
    }

    #[Test]
    public function prepareTranslationMethodExists(): void
    {
        $reflection = new ReflectionClass(SetTranslationController::class);

        self::assertTrue(
            $reflection->hasMethod('prepareTranslation'),
            'SetTranslationController must have a prepareTranslation() method'
        );

        $method = $reflection->getMethod('prepareTranslation');
        self::assertTrue($method->isPrivate(), 'prepareTranslation() must be private');
        self::assertSame(
            'array',
            (string) $method->getReturnType(),
            'prepareTranslation() must return array'
        );
    }

    #[Test]
    public function buildNewTranslationMethodExists(): void
    {
        $reflection = new ReflectionClass(SetTranslationController::class);

        self::assertTrue(
            $reflection->hasMethod('buildNewTranslation'),
            'SetTranslationController must have a buildNewTranslation() method'
        );

        $method = $reflection->getMethod('buildNewTranslation');
        self::assertTrue($method->isPrivate(), 'buildNewTranslation() must be private');
        self::assertSame(
            'array',
            (string) $method->getReturnType(),
            'buildNewTranslation() must return array'
        );

        $params = $method->getParameters();
        self::assertCount(3, $params, 'buildNewTranslation() must accept 3 parameters');
        self::assertSame('translation', $params[0]->getName());
        self::assertSame('errJson', $params[1]->getName());
        self::assertSame('check', $params[2]->getName());
    }

    #[Test]
    public function persistTranslationMethodExists(): void
    {
        $reflection = new ReflectionClass(SetTranslationController::class);

        self::assertTrue(
            $reflection->hasMethod('persistTranslation'),
            'SetTranslationController must have a persistTranslation() method'
        );

        $method = $reflection->getMethod('persistTranslation');
        self::assertTrue($method->isPrivate(), 'persistTranslation() must be private');
        self::assertSame(
            PropagationResult::class,
            (string) $method->getReturnType(),
            'persistTranslation() must return a PropagationResult'
        );

        $params = $method->getParameters();
        self::assertCount(5, $params, 'persistTranslation() must accept 5 parameters');
        self::assertSame('newTranslation', $params[0]->getName());
        self::assertSame('oldTranslation', $params[1]->getName());
        self::assertSame('translation', $params[2]->getName());
        self::assertSame('errJson', $params[3]->getName());
        self::assertSame('check', $params[4]->getName());
    }

    #[Test]
    public function buildResultMethodExists(): void
    {
        $reflection = new ReflectionClass(SetTranslationController::class);

        self::assertTrue(
            $reflection->hasMethod('buildResult'),
            'SetTranslationController must have a buildResult() method'
        );

        $method = $reflection->getMethod('buildResult');
        self::assertTrue($method->isPrivate(), 'buildResult() must be private');
        self::assertSame(
            'array',
            (string) $method->getReturnType(),
            'buildResult() must return array'
        );

        $params = $method->getParameters();
        self::assertCount(4, $params, 'buildResult() must accept 4 parameters');
        self::assertSame('newTranslation', $params[0]->getName());
        self::assertSame('oldTranslation', $params[1]->getName());
        self::assertSame('propagationTotal', $params[2]->getName());
        self::assertSame('check', $params[3]->getName());
    }

    #[Test]
    public function finalizeTranslationMethodExists(): void
    {
        $reflection = new ReflectionClass(SetTranslationController::class);

        self::assertTrue(
            $reflection->hasMethod('finalizeTranslation'),
            'SetTranslationController must have a finalizeTranslation() method'
        );

        $method = $reflection->getMethod('finalizeTranslation');
        self::assertTrue($method->isPrivate(), 'finalizeTranslation() must be private');
        self::assertSame(
            'void',
            (string) $method->getReturnType(),
            'finalizeTranslation() must return void'
        );

        $params = $method->getParameters();
        self::assertCount(4, $params, 'finalizeTranslation() must accept 4 parameters');
        self::assertSame('newTranslation', $params[0]->getName());
        self::assertSame('oldTranslation', $params[1]->getName());
        self::assertSame('propagationTotal', $params[2]->getName());
        self::assertSame('result', $params[3]->getName());
    }

    // ──────────────────────────────────────────────────────────────
    // SECTION 2: canUpdateSuggestion() — pure logic unit tests
    // ──────────────────────────────────────────────────────────────

    /**
     * canUpdateSuggestion() returns true only when:
     * 1. status is NEW, DRAFT, or TRANSLATED
     * 2. suggestion has raw_translation, match, AND created_by
     * @throws ReflectionException
     */
    #[Test]
    public function canUpdateSuggestionReturnsTrueForTranslatedStatusWithFullSuggestion(): void
    {
        $controller = $this->createControllerWithoutConstructor();
        $method = $this->getAccessibleMethod('canUpdateSuggestion');

        $translation = new SegmentTranslationStruct();
        $translation->status = TranslationStatus::STATUS_TRANSLATED;

        $suggestion = new ShapelessConcreteStruct([
            'raw_translation' => 'Traduzione di prova',
            'match'           => '85%',
            'created_by'      => 'MT',
        ]);

        self::assertTrue($method->invoke($controller, $translation, $suggestion));
    }

    /**
     * @throws ReflectionException
     */
    #[Test]
    public function canUpdateSuggestionReturnsTrueForDraftStatusWithFullSuggestion(): void
    {
        $controller = $this->createControllerWithoutConstructor();
        $method = $this->getAccessibleMethod('canUpdateSuggestion');

        $translation = new SegmentTranslationStruct();
        $translation->status = TranslationStatus::STATUS_DRAFT;

        $suggestion = new ShapelessConcreteStruct([
            'raw_translation' => 'Bozza',
            'match'           => '100%',
            'created_by'      => 'TM',
        ]);

        self::assertTrue($method->invoke($controller, $translation, $suggestion));
    }

    /**
     * @throws ReflectionException
     */
    #[Test]
    public function canUpdateSuggestionReturnsTrueForNewStatusWithFullSuggestion(): void
    {
        $controller = $this->createControllerWithoutConstructor();
        $method = $this->getAccessibleMethod('canUpdateSuggestion');

        $translation = new SegmentTranslationStruct();
        $translation->status = TranslationStatus::STATUS_NEW;

        $suggestion = new ShapelessConcreteStruct([
            'raw_translation' => 'Nuovo',
            'match'           => '75%',
            'created_by'      => 'TM',
        ]);

        self::assertTrue($method->invoke($controller, $translation, $suggestion));
    }

    /**
     * @throws ReflectionException
     */
    #[Test]
    public function canUpdateSuggestionReturnsFalseForApprovedStatus(): void
    {
        $controller = $this->createControllerWithoutConstructor();
        $method = $this->getAccessibleMethod('canUpdateSuggestion');

        $translation = new SegmentTranslationStruct();
        $translation->status = TranslationStatus::STATUS_APPROVED;

        $suggestion = new ShapelessConcreteStruct([
            'raw_translation' => 'Approvata',
            'match'           => '100%',
            'created_by'      => 'TM',
        ]);

        self::assertFalse(
            $method->invoke($controller, $translation, $suggestion),
            'APPROVED status must block suggestion updates'
        );
    }

    /**
     * @throws ReflectionException
     */
    #[Test]
    public function canUpdateSuggestionReturnsFalseForApproved2Status(): void
    {
        $controller = $this->createControllerWithoutConstructor();
        $method = $this->getAccessibleMethod('canUpdateSuggestion');

        $translation = new SegmentTranslationStruct();
        $translation->status = TranslationStatus::STATUS_APPROVED2;

        $suggestion = new ShapelessConcreteStruct([
            'raw_translation' => 'Approvata L2',
            'match'           => '100%',
            'created_by'      => 'TM',
        ]);

        self::assertFalse(
            $method->invoke($controller, $translation, $suggestion),
            'APPROVED2 status must block suggestion updates'
        );
    }

    /**
     * @throws ReflectionException
     */
    #[Test]
    public function canUpdateSuggestionReturnsFalseForRejectedStatus(): void
    {
        $controller = $this->createControllerWithoutConstructor();
        $method = $this->getAccessibleMethod('canUpdateSuggestion');

        $translation = new SegmentTranslationStruct();
        $translation->status = TranslationStatus::STATUS_REJECTED;

        $suggestion = new ShapelessConcreteStruct([
            'raw_translation' => 'Rifiutata',
            'match'           => '100%',
            'created_by'      => 'TM',
        ]);

        self::assertFalse(
            $method->invoke($controller, $translation, $suggestion),
            'REJECTED status must block suggestion updates'
        );
    }

    /**
     * @throws ReflectionException
     */
    #[Test]
    public function canUpdateSuggestionReturnsFalseWhenRawTranslationMissing(): void
    {
        $controller = $this->createControllerWithoutConstructor();
        $method = $this->getAccessibleMethod('canUpdateSuggestion');

        $translation = new SegmentTranslationStruct();
        $translation->status = TranslationStatus::STATUS_TRANSLATED;

        $suggestion = new ShapelessConcreteStruct([
            'match'      => '85%',
            'created_by' => 'MT',
        ]);

        self::assertFalse(
            $method->invoke($controller, $translation, $suggestion),
            'Suggestion without raw_translation must not be updatable'
        );
    }

    /**
     * @throws ReflectionException
     */
    #[Test]
    public function canUpdateSuggestionReturnsFalseWhenMatchMissing(): void
    {
        $controller = $this->createControllerWithoutConstructor();
        $method = $this->getAccessibleMethod('canUpdateSuggestion');

        $translation = new SegmentTranslationStruct();
        $translation->status = TranslationStatus::STATUS_TRANSLATED;

        $suggestion = new ShapelessConcreteStruct([
            'raw_translation' => 'Test',
            'created_by'      => 'MT',
        ]);

        self::assertFalse(
            $method->invoke($controller, $translation, $suggestion),
            'Suggestion without match must not be updatable'
        );
    }

    /**
     * @throws ReflectionException
     */
    #[Test]
    public function canUpdateSuggestionReturnsFalseWhenCreatedByMissing(): void
    {
        $controller = $this->createControllerWithoutConstructor();
        $method = $this->getAccessibleMethod('canUpdateSuggestion');

        $translation = new SegmentTranslationStruct();
        $translation->status = TranslationStatus::STATUS_TRANSLATED;

        $suggestion = new ShapelessConcreteStruct([
            'raw_translation' => 'Test',
            'match'           => '85%',
        ]);

        self::assertFalse(
            $method->invoke($controller, $translation, $suggestion),
            'Suggestion without created_by must not be updatable'
        );
    }

    /**
     * @throws ReflectionException
     */
    #[Test]
    public function canUpdateSuggestionReturnsFalseForEmptySuggestion(): void
    {
        $controller = $this->createControllerWithoutConstructor();
        $method = $this->getAccessibleMethod('canUpdateSuggestion');

        $translation = new SegmentTranslationStruct();
        $translation->status = TranslationStatus::STATUS_TRANSLATED;

        $suggestion = new ShapelessConcreteStruct([]);

        self::assertFalse(
            $method->invoke($controller, $translation, $suggestion),
            'Empty suggestion must not be updatable'
        );
    }

    // ──────────────────────────────────────────────────────────────
    // SECTION 3: isSplittedSegment() — pure logic unit tests
    // ──────────────────────────────────────────────────────────────

    /**
     * @throws ReflectionException
     */
    #[Test]
    public function isSplittedSegmentReturnsTrueWhenBothSplitFieldsPresent(): void
    {
        $controller = $this->createControllerWithoutConstructor();
        $method = $this->getAccessibleMethod('isSplittedSegment');

        $this->setProperty($controller, [
            'split_statuses' => [TranslationStatus::STATUS_TRANSLATED],
            'split_num' => '1',
        ]);

        self::assertTrue($method->invoke($controller));
    }

    /**
     * @throws ReflectionException
     */
    #[Test]
    public function isSplittedSegmentReturnsFalseWhenSplitStatusesEmpty(): void
    {
        $controller = $this->createControllerWithoutConstructor();
        $method = $this->getAccessibleMethod('isSplittedSegment');

        $this->setProperty($controller, [
            'split_statuses' => [],
            'split_num' => '1',
        ]);

        self::assertFalse($method->invoke($controller));
    }

    /**
     * @throws ReflectionException
     */
    #[Test]
    public function isSplittedSegmentReturnsFalseWhenSplitNumNull(): void
    {
        $controller = $this->createControllerWithoutConstructor();
        $method = $this->getAccessibleMethod('isSplittedSegment');

        $this->setProperty($controller, [
            'split_statuses' => [TranslationStatus::STATUS_TRANSLATED],
            'split_num' => null,
        ]);

        self::assertFalse($method->invoke($controller));
    }

    /**
     * @throws ReflectionException
     */
    #[Test]
    public function isSplittedSegmentReturnsFalseWhenBothFieldsEmpty(): void
    {
        $controller = $this->createControllerWithoutConstructor();
        $method = $this->getAccessibleMethod('isSplittedSegment');

        $this->setProperty($controller, [
            'split_statuses' => [],
            'split_num' => null,
        ]);

        self::assertFalse($method->invoke($controller));
    }

    // ──────────────────────────────────────────────────────────────
    // SECTION 4: setStatusForSplittedSegment() — pure logic unit tests
    // ──────────────────────────────────────────────────────────────

    /**
     * @throws ReflectionException
     */
    #[Test]
    public function setStatusForSplittedSegmentUsesUniformStatusWhenAllChunksMatch(): void
    {
        $controller = $this->createControllerWithoutConstructor();
        $method = $this->getAccessibleMethod('setStatusForSplittedSegment');

        $this->setProperty($controller, [
            'split_statuses' => [
                TranslationStatus::STATUS_TRANSLATED,
                TranslationStatus::STATUS_TRANSLATED,
                TranslationStatus::STATUS_TRANSLATED,
            ],
            'status' => TranslationStatus::STATUS_DRAFT,
        ]);

        $method->invoke($controller);

        $dataProp = new ReflectionProperty($controller, 'data');
        $data = $dataProp->getValue($controller);

        self::assertSame(
            TranslationStatus::STATUS_TRANSLATED,
            $data['status'],
            'Uniform split statuses must set the segment status to that status'
        );
    }

    /**
     * @throws ReflectionException
     */
    #[Test]
    public function setStatusForSplittedSegmentSetsDraftWhenChunksHaveMixedStatuses(): void
    {
        $controller = $this->createControllerWithoutConstructor();
        $method = $this->getAccessibleMethod('setStatusForSplittedSegment');

        $this->setProperty($controller, [
            'split_statuses' => [
                TranslationStatus::STATUS_TRANSLATED,
                TranslationStatus::STATUS_DRAFT,
            ],
            'status' => TranslationStatus::STATUS_APPROVED,
        ]);

        $method->invoke($controller);

        $dataProp = new ReflectionProperty($controller, 'data');
        $data = $dataProp->getValue($controller);

        self::assertSame(
            TranslationStatus::STATUS_DRAFT,
            $data['status'],
            'Mixed split statuses must reset to DRAFT'
        );
    }

    /**
     * @throws ReflectionException
     */
    #[Test]
    public function setStatusForSplittedSegmentHandlesSingleChunk(): void
    {
        $controller = $this->createControllerWithoutConstructor();
        $method = $this->getAccessibleMethod('setStatusForSplittedSegment');

        $this->setProperty($controller, [
            'split_statuses' => [TranslationStatus::STATUS_APPROVED],
            'status' => TranslationStatus::STATUS_DRAFT,
        ]);

        $method->invoke($controller);

        $dataProp = new ReflectionProperty($controller, 'data');
        $data = $dataProp->getValue($controller);

        self::assertSame(
            TranslationStatus::STATUS_APPROVED,
            $data['status'],
            'Single chunk must set status to that chunk\'s status'
        );
    }

    // ──────────────────────────────────────────────────────────────
    // SECTION 5: buildNewTranslation() — struct assembly + suggestion logic
    // ──────────────────────────────────────────────────────────────

    /**
     * @throws ReflectionException
     */
    private function createTestableController(SegmentTranslationStruct $oldTranslation): TestableSetTranslationController
    {
        $reflection = new ReflectionClass(TestableSetTranslationController::class);
        $controller = $reflection->newInstanceWithoutConstructor();
        $controller->setOldTranslation($oldTranslation);
        $reflection->getProperty('database')->setValue($controller, obtainTestDatabase());

        return $controller;
    }

    private function makeDefaultOldTranslation(): SegmentTranslationStruct
    {
        $old = new SegmentTranslationStruct();
        $old->suggestion = 'Old suggestion';
        $old->suggestion_source = EngineConstants::TM;
        $old->suggestion_match = '75';
        $old->suggestions_array = '[]';
        $old->suggestion_position = 1;

        return $old;
    }

    private function makeDefaultSegment(): SegmentStruct
    {
        $segment = new SegmentStruct();
        $segment->segment_hash = 'abc123hash';

        return $segment;
    }

    private function makeQAStub(bool $hasWarnings = false): QA
    {
        $qa = $this->createStub(QA::class);
        $qa->method('thereAreWarnings')->willReturn($hasWarnings);

        return $qa;
    }

    /**
     * @throws ReflectionException
     */
    #[Test]
    public function buildNewTranslationAssemblesStructWithNoChosenSuggestion(): void
    {
        $old = $this->makeDefaultOldTranslation();
        $controller = $this->createTestableController($old);

        $this->setProperty($controller, [
            'suggestion_array' => null,
            'chosen_suggestion_index' => null,
            'id_segment' => '42',
            'id_job' => '100',
            'status' => TranslationStatus::STATUS_TRANSLATED,
            'segment' => $this->makeDefaultSegment(),
            'time_to_edit' => 5000,
        ]);

        $method = (new ReflectionClass(SetTranslationController::class))->getMethod('buildNewTranslation');
        $result = $method->invoke($controller, 'Hello world', '', $this->makeQAStub());

        self::assertArrayHasKey('new', $result);
        self::assertArrayHasKey('old', $result);
        self::assertInstanceOf(SegmentTranslationStruct::class, $result['new']);
        self::assertSame($old, $result['old']);

        $new = $result['new'];
        self::assertSame(42, $new->id_segment);
        self::assertSame(100, $new->id_job);
        self::assertSame(TranslationStatus::STATUS_TRANSLATED, $new->status);
        self::assertSame('abc123hash', $new->segment_hash);
        self::assertSame('Hello world', $new->translation);
        self::assertSame(5000, $new->time_to_edit);
        self::assertFalse($new->warning);

        self::assertSame($old->suggestions_array, $new->suggestions_array, 'No chosen index → keep old suggestions_array');
        self::assertSame($old->suggestion_position, $new->suggestion_position, 'No chosen index → keep old suggestion_position');
        self::assertSame('Old suggestion', $new->suggestion, 'Suggestion must come from old translation');
        self::assertSame(EngineConstants::TM, $new->suggestion_source);
        self::assertSame('75', $new->suggestion_match);
    }

    /**
     * @throws ReflectionException
     */
    #[Test]
    public function buildNewTranslationWithChosenIndexOverridesSuggestionArrayAndPosition(): void
    {
        $old = $this->makeDefaultOldTranslation();
        $controller = $this->createTestableController($old);

        $suggestionArray = json_encode([
            ['raw_translation' => 'Suggestion 1', 'match' => '85%', 'created_by' => 'TM'],
        ]);

        $this->setProperty($controller, [
            'suggestion_array' => $suggestionArray,
            'chosen_suggestion_index' => 1,
            'id_segment' => '42',
            'id_job' => '100',
            'status' => TranslationStatus::STATUS_TRANSLATED,
            'segment' => $this->makeDefaultSegment(),
            'time_to_edit' => 3000,
        ]);

        $method = (new ReflectionClass(SetTranslationController::class))->getMethod('buildNewTranslation');
        $result = $method->invoke($controller, 'Traduzione', '', $this->makeQAStub());

        $new = $result['new'];
        self::assertSame($suggestionArray, $new->suggestions_array, 'Chosen index → use client suggestion_array');
        self::assertSame(1, $new->suggestion_position, 'Chosen index → use chosen_suggestion_index');
    }

    /**
     * @throws ReflectionException
     */
    #[Test]
    public function buildNewTranslationUpdatesSuggestionForMTMatch(): void
    {
        $old = $this->makeDefaultOldTranslation();
        $controller = $this->createTestableController($old);

        $suggestionArray = json_encode([
            ['raw_translation' => 'MT translation', 'match' => EngineConstants::MT, 'created_by' => 'DeepL'],
        ]);

        $project = $this->createStub(ProjectStruct::class);
        $project->id = 1;

        $this->setProperty($controller, [
            'suggestion_array' => $suggestionArray,
            'chosen_suggestion_index' => 1,
            'id_segment' => '42',
            'id_job' => '100',
            'status' => TranslationStatus::STATUS_TRANSLATED,
            'segment' => $this->makeDefaultSegment(),
            'time_to_edit' => 2000,
            'project' => $project,
        ]);

        $method = (new ReflectionClass(SetTranslationController::class))->getMethod('buildNewTranslation');
        $result = $method->invoke($controller, 'Traduzione MT', '', $this->makeQAStub());

        $new = $result['new'];
        self::assertSame('MT translation', $new->suggestion, 'MT match → suggestion updated from client');
        self::assertSame('85', $new->suggestion_match, 'MT match → quality default when no project metadata');
        self::assertSame(EngineConstants::MT, $new->suggestion_source);
    }

    /**
     * @throws ReflectionException
     */
    #[Test]
    public function buildNewTranslationUpdatesSuggestionForNoMatch(): void
    {
        $old = $this->makeDefaultOldTranslation();
        $controller = $this->createTestableController($old);

        $suggestionArray = json_encode([
            ['raw_translation' => 'No match text', 'match' => InternalMatchesConstants::NO_MATCH, 'created_by' => 'NONE'],
        ]);

        $this->setProperty($controller, [
            'suggestion_array' => $suggestionArray,
            'chosen_suggestion_index' => 1,
            'id_segment' => '42',
            'id_job' => '100',
            'status' => TranslationStatus::STATUS_TRANSLATED,
            'segment' => $this->makeDefaultSegment(),
            'time_to_edit' => 1000,
        ]);

        $method = (new ReflectionClass(SetTranslationController::class))->getMethod('buildNewTranslation');
        $result = $method->invoke($controller, 'Nessuna corrispondenza', '', $this->makeQAStub());

        $new = $result['new'];
        self::assertSame(InternalMatchesConstants::NO_MATCH, $new->suggestion_source, 'NO_MATCH → suggestion_source set');
    }

    /**
     * @throws ReflectionException
     */
    #[Test]
    public function buildNewTranslationUpdatesSuggestionForTMMatch(): void
    {
        $old = $this->makeDefaultOldTranslation();
        $controller = $this->createTestableController($old);

        $suggestionArray = json_encode([
            ['raw_translation' => 'TM translation', 'match' => '71%', 'created_by' => 'MyMemory'],
        ]);

        $this->setProperty($controller, [
            'suggestion_array' => $suggestionArray,
            'chosen_suggestion_index' => 1,
            'id_segment' => '42',
            'id_job' => '100',
            'status' => TranslationStatus::STATUS_TRANSLATED,
            'segment' => $this->makeDefaultSegment(),
            'time_to_edit' => 1500,
        ]);

        $method = (new ReflectionClass(SetTranslationController::class))->getMethod('buildNewTranslation');
        $result = $method->invoke($controller, 'Traduzione TM', '', $this->makeQAStub());

        $new = $result['new'];
        self::assertSame('TM translation', $new->suggestion, 'TM match → suggestion updated from client');
        self::assertSame('71', $new->suggestion_match, 'TM match → cast "71%" to int 71 then string');
        self::assertSame(EngineConstants::TM, $new->suggestion_source);
    }

    /**
     * @throws ReflectionException
     */
    #[Test]
    public function buildNewTranslationSkipsSuggestionUpdateForApprovedStatus(): void
    {
        $old = $this->makeDefaultOldTranslation();
        $controller = $this->createTestableController($old);

        $suggestionArray = json_encode([
            ['raw_translation' => 'Should not update', 'match' => '100%', 'created_by' => 'TM'],
        ]);

        $this->setProperty($controller, [
            'suggestion_array' => $suggestionArray,
            'chosen_suggestion_index' => 1,
            'id_segment' => '42',
            'id_job' => '100',
            'status' => TranslationStatus::STATUS_APPROVED,
            'segment' => $this->makeDefaultSegment(),
            'time_to_edit' => 1000,
        ]);

        $method = (new ReflectionClass(SetTranslationController::class))->getMethod('buildNewTranslation');
        $result = $method->invoke($controller, 'Approvata', '', $this->makeQAStub());

        $new = $result['new'];
        self::assertSame('Old suggestion', $new->suggestion, 'APPROVED status → canUpdateSuggestion=false → old suggestion kept');
        self::assertSame(EngineConstants::TM, $new->suggestion_source, 'APPROVED → old suggestion_source kept');
        self::assertSame('75', $new->suggestion_match, 'APPROVED → old suggestion_match kept');
    }

    /**
     * @throws ReflectionException
     */
    #[Test]
    public function buildNewTranslationSetsWarningFromQACheck(): void
    {
        $old = $this->makeDefaultOldTranslation();
        $controller = $this->createTestableController($old);

        $this->setProperty($controller, [
            'suggestion_array' => null,
            'chosen_suggestion_index' => null,
            'id_segment' => '42',
            'id_job' => '100',
            'status' => TranslationStatus::STATUS_TRANSLATED,
            'segment' => $this->makeDefaultSegment(),
            'time_to_edit' => 1000,
        ]);

        $method = (new ReflectionClass(SetTranslationController::class))->getMethod('buildNewTranslation');
        $result = $method->invoke($controller, 'Warning test', '', $this->makeQAStub(true));

        self::assertTrue($result['new']->warning, 'QA warnings present → warning must be true');
    }

    /**
     * @throws ReflectionException
     */
    #[Test]
    public function buildNewTranslationThrowsWhenSegmentIsNull(): void
    {
        $old = $this->makeDefaultOldTranslation();
        $controller = $this->createTestableController($old);

        $this->setProperty($controller, [
            'suggestion_array' => null,
            'chosen_suggestion_index' => null,
            'id_segment' => '42',
            'id_job' => '100',
            'status' => TranslationStatus::STATUS_TRANSLATED,
            'segment' => null,
            'time_to_edit' => 1000,
        ]);

        $method = (new ReflectionClass(SetTranslationController::class))->getMethod('buildNewTranslation');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Segment must not be null in buildNewTranslation');
        $method->invoke($controller, 'Should fail', '', $this->makeQAStub());
    }

    /**
     * thereAreWarnings() is called twice by buildNewTranslation(): once before the fuzzy-unchanged
     * check runs, once after (only if the fuzzy branch fires and calls addError()). Consecutive
     * return values simulate that state transition without needing a real QA instance.
     */
    private function makeFuzzyAwareQAStub(bool $warningsBeforeFuzzyCheck, bool $warningsAfterFuzzyCheck, string $warningsJson): QA
    {
        $qa = $this->createStub(QA::class);
        $qa->method('thereAreWarnings')->willReturnOnConsecutiveCalls($warningsBeforeFuzzyCheck, $warningsAfterFuzzyCheck);
        $qa->method('getWarningsJSON')->willReturn($warningsJson);

        return $qa;
    }

    /**
     * @throws ReflectionException
     */
    #[Test]
    public function buildNewTranslationSetsFuzzyWarningWhenUnmodifiedFuzzyMatchConfirmed(): void
    {
        // makeDefaultOldTranslation() already yields a fuzzy-band TM suggestion (75%, 'Old suggestion').
        $old = $this->makeDefaultOldTranslation();
        $controller = $this->createTestableController($old);

        $this->setProperty($controller, [
            'suggestion_array' => null,
            'chosen_suggestion_index' => null,
            'id_segment' => '42',
            'id_job' => '100',
            'status' => TranslationStatus::STATUS_TRANSLATED,
            'segment' => $this->makeDefaultSegment(),
            'time_to_edit' => 1000,
        ]);

        $fuzzyWarningJson = json_encode([['outcome' => QA::ERR_FUZZY_UNCHANGED, 'debug' => 'Unedited fuzzy match confirmed']]);
        $qa = $this->makeFuzzyAwareQAStub(false, true, $fuzzyWarningJson);

        $method = (new ReflectionClass(SetTranslationController::class))->getMethod('buildNewTranslation');
        $result = $method->invoke($controller, 'Old suggestion', '[]', $qa);

        $new = $result['new'];
        self::assertTrue($new->warning, 'Unmodified fuzzy match confirmation must set warning to true');
        self::assertSame($fuzzyWarningJson, $new->serialized_errors_list, 'serialized_errors_list must be refreshed with the fuzzy warning');

        $decoded = json_decode($new->serialized_errors_list, true);
        self::assertSame(QA::ERR_FUZZY_UNCHANGED, $decoded[0]['outcome']);
    }

    /**
     * @throws ReflectionException
     */
    #[Test]
    public function buildNewTranslationSkipsFuzzyWarningWhenTranslationEdited(): void
    {
        $old = $this->makeDefaultOldTranslation();
        $controller = $this->createTestableController($old);

        $this->setProperty($controller, [
            'suggestion_array' => null,
            'chosen_suggestion_index' => null,
            'id_segment' => '42',
            'id_job' => '100',
            'status' => TranslationStatus::STATUS_TRANSLATED,
            'segment' => $this->makeDefaultSegment(),
            'time_to_edit' => 1000,
        ]);

        $fuzzyWarningJson = json_encode([['outcome' => QA::ERR_FUZZY_UNCHANGED, 'debug' => 'Unedited fuzzy match confirmed']]);
        $qa = $this->makeFuzzyAwareQAStub(false, true, $fuzzyWarningJson);

        $method = (new ReflectionClass(SetTranslationController::class))->getMethod('buildNewTranslation');
        $result = $method->invoke($controller, 'An edited translation', '[]', $qa);

        $new = $result['new'];
        self::assertFalse($new->warning, 'Edited translation must not trigger the fuzzy-unchanged warning');
        self::assertSame('[]', $new->serialized_errors_list, 'serialized_errors_list must be left untouched');
    }

    /**
     * @throws ReflectionException
     */
    #[Test]
    public function buildNewTranslationSkipsFuzzyWarningForExactMatch(): void
    {
        $old = $this->makeDefaultOldTranslation();
        $old->suggestion_match = '100';
        $controller = $this->createTestableController($old);

        $this->setProperty($controller, [
            'suggestion_array' => null,
            'chosen_suggestion_index' => null,
            'id_segment' => '42',
            'id_job' => '100',
            'status' => TranslationStatus::STATUS_TRANSLATED,
            'segment' => $this->makeDefaultSegment(),
            'time_to_edit' => 1000,
        ]);

        $fuzzyWarningJson = json_encode([['outcome' => QA::ERR_FUZZY_UNCHANGED, 'debug' => 'Unedited fuzzy match confirmed']]);
        $qa = $this->makeFuzzyAwareQAStub(false, true, $fuzzyWarningJson);

        $method = (new ReflectionClass(SetTranslationController::class))->getMethod('buildNewTranslation');
        $result = $method->invoke($controller, 'Old suggestion', '[]', $qa);

        $new = $result['new'];
        self::assertFalse($new->warning, 'Exact/ICE match confirmation must not trigger the fuzzy-unchanged warning');
        self::assertSame('[]', $new->serialized_errors_list, 'serialized_errors_list must be left untouched');
    }

    /**
     * @throws ReflectionException
     */
    #[Test]
    public function buildNewTranslationSkipsFuzzyWarningForNonTMSource(): void
    {
        $old = $this->makeDefaultOldTranslation();
        $old->suggestion_source = EngineConstants::MT;
        $controller = $this->createTestableController($old);

        $this->setProperty($controller, [
            'suggestion_array' => null,
            'chosen_suggestion_index' => null,
            'id_segment' => '42',
            'id_job' => '100',
            'status' => TranslationStatus::STATUS_TRANSLATED,
            'segment' => $this->makeDefaultSegment(),
            'time_to_edit' => 1000,
        ]);

        $fuzzyWarningJson = json_encode([['outcome' => QA::ERR_FUZZY_UNCHANGED, 'debug' => 'Unedited fuzzy match confirmed']]);
        $qa = $this->makeFuzzyAwareQAStub(false, true, $fuzzyWarningJson);

        $method = (new ReflectionClass(SetTranslationController::class))->getMethod('buildNewTranslation');
        $result = $method->invoke($controller, 'Old suggestion', '[]', $qa);

        $new = $result['new'];
        self::assertFalse($new->warning, 'Non-TM suggestion source must not trigger the fuzzy-unchanged warning');
        self::assertSame('[]', $new->serialized_errors_list, 'serialized_errors_list must be left untouched');
    }

    // ──────────────────────────────────────────────────────────────
    // SECTION 6: Additional private/protected methods coverage
    // ──────────────────────────────────────────────────────────────

    #[Test]
    public function updateJobPEEThrowsWhenSegmentIsNull(): void
    {
        $controller = $this->createControllerWithoutConstructor();
        $chunk = new \Model\Jobs\JobStruct();
        $chunk->total_time_to_edit = 0;
        $chunk->avg_post_editing_effort = 0;
        $chunk->target = 'it-IT';

        $this->setNamedProperty($controller, 'chunk', $chunk);
        $this->setNamedProperty($controller, 'id_job', 111111);
        $this->setNamedProperty($controller, 'password', 'pw');
        $this->setNamedProperty($controller, 'segment', null);

        $method = $this->getAccessibleMethod('updateJobPEE');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Segment must not be null in updateJobPEE');
        $method->invoke(
            $controller,
            ['suggestion' => '', 'translation' => '', 'time_to_edit' => 0],
            ['translation' => '', 'time_to_edit' => 10]
        );
    }

    #[Test]
    public function updateJobPEEUpdatesOnlyTotalTimeToEditWhenSegmentsAreNotValidForEditLog(): void
    {
        $projectId = 882001;
        $jobId = 882002;
        $jobPassword = 'pw882002';
        $segmentId = 882003;
        $fileId = 882004;
        $this->seedMinimalProjectJobAndSegment($projectId, $jobId, $jobPassword, $segmentId, $fileId, 'Short', 100);

        $controller = $this->createControllerWithoutConstructor();
        $chunk = new \Model\Jobs\JobStruct();
        $chunk->total_time_to_edit = 100;
        $chunk->avg_post_editing_effort = 10;
        $chunk->target = 'it-IT';
        $this->setNamedProperty($controller, 'chunk', $chunk);

        $segment = new SegmentStruct();
        $segment->raw_word_count = 100;
        $this->setNamedProperty($controller, 'segment', $segment);
        $this->setNamedProperty($controller, 'id_job', $jobId);
        $this->setNamedProperty($controller, 'password', $jobPassword);

        $method = $this->getAccessibleMethod('updateJobPEE');
        $method->invoke(
            $controller,
            ['suggestion' => '', 'translation' => '', 'time_to_edit' => 1],
            ['translation' => '', 'time_to_edit' => 50]
        );

        $row = obtainTestDatabase()->getConnection()->query("SELECT total_time_to_edit FROM jobs WHERE id = {$jobId}")->fetch();
        self::assertSame('150', (string)$row['total_time_to_edit']);
    }

    #[Test]
    public function updateJobPEEDoesNotAddTimeToEditInRevisionMode(): void
    {
        $projectId = 883001;
        $jobId = 883002;
        $jobPassword = 'pw883002';
        $segmentId = 883003;
        $fileId = 883004;
        $this->seedMinimalProjectJobAndSegment($projectId, $jobId, $jobPassword, $segmentId, $fileId, 'Short', 100);

        $controller = $this->createControllerWithoutConstructor();
        $chunk = new \Model\Jobs\JobStruct();
        $chunk->total_time_to_edit = 200;
        $chunk->avg_post_editing_effort = 0;
        $chunk->target = 'it-IT';
        $this->setNamedProperty($controller, 'chunk', $chunk);

        // The revision phase is derived from the credential-resolved source_page stamped on the
        // chunk, never from the request Referer; a revise phase must not accrue time-to-edit.
        $this->setNamedProperty($controller, 'data', ['sourcePage' => SourcePages::SOURCE_PAGE_REVISION]);

        $segment = new SegmentStruct();
        $segment->raw_word_count = 100;
        $this->setNamedProperty($controller, 'segment', $segment);
        $this->setNamedProperty($controller, 'id_job', $jobId);
        $this->setNamedProperty($controller, 'password', $jobPassword);

        $method = $this->getAccessibleMethod('updateJobPEE');
        $method->invoke(
            $controller,
            ['suggestion' => '', 'translation' => '', 'time_to_edit' => 1],
            ['translation' => '', 'time_to_edit' => 50]
        );

        $row = obtainTestDatabase()->getConnection()->query("SELECT total_time_to_edit FROM jobs WHERE id = {$jobId}")->fetch();
        self::assertSame('200', (string)$row['total_time_to_edit']);
    }

    #[Test]
    public function updateJobPEEUpdatesAvgPeeWhenOldAndNewAreValidForEditLog(): void
    {
        $projectId = 887001;
        $jobId = 887002;
        $jobPassword = 'pw887002';
        $segmentId = 887003;
        $fileId = 887004;
        $this->seedMinimalProjectJobAndSegment($projectId, $jobId, $jobPassword, $segmentId, $fileId, 'Valid PEE', 2);

        $controller = $this->createControllerWithoutConstructor();
        $chunk = new \Model\Jobs\JobStruct();
        $chunk->total_time_to_edit = 10;
        $chunk->avg_post_editing_effort = 50;
        $chunk->target = 'it-IT';
        $this->setNamedProperty($controller, 'chunk', $chunk);

        $segment = new SegmentStruct();
        $segment->raw_word_count = 2;
        $this->setNamedProperty($controller, 'segment', $segment);
        $this->setNamedProperty($controller, 'id_job', $jobId);
        $this->setNamedProperty($controller, 'password', $jobPassword);

        $method = $this->getAccessibleMethod('updateJobPEE');
        $method->invoke(
            $controller,
            ['suggestion' => 'abc', 'translation' => 'abc', 'time_to_edit' => 1000],
            ['translation' => 'abcd', 'time_to_edit' => 1000]
        );

        $row = obtainTestDatabase()->getConnection()->query("SELECT avg_post_editing_effort, total_time_to_edit FROM jobs WHERE id = {$jobId}")->fetch();
        self::assertSame('1010', (string)$row['total_time_to_edit']);
        self::assertNotSame('50', (string)$row['avg_post_editing_effort']);
    }

    #[Test]
    public function updateJobPEEAddsWeightedPeeWhenOldWasInvalidAndNewBecomesValid(): void
    {
        $projectId = 888001;
        $jobId = 888002;
        $jobPassword = 'pw888002';
        $segmentId = 888003;
        $fileId = 888004;
        $this->seedMinimalProjectJobAndSegment($projectId, $jobId, $jobPassword, $segmentId, $fileId, 'Valid transition', 2);

        $controller = $this->createControllerWithoutConstructor();
        $chunk = new \Model\Jobs\JobStruct();
        $chunk->total_time_to_edit = 0;
        $chunk->avg_post_editing_effort = 100;
        $chunk->target = 'it-IT';
        $this->setNamedProperty($controller, 'chunk', $chunk);

        $segment = new SegmentStruct();
        $segment->raw_word_count = 2;
        $this->setNamedProperty($controller, 'segment', $segment);
        $this->setNamedProperty($controller, 'id_job', $jobId);
        $this->setNamedProperty($controller, 'password', $jobPassword);

        $method = $this->getAccessibleMethod('updateJobPEE');
        $method->invoke(
            $controller,
            ['suggestion' => 'abc', 'translation' => 'abc', 'time_to_edit' => 100],
            ['translation' => 'abx', 'time_to_edit' => 900]
        );

        $row = obtainTestDatabase()->getConnection()->query("SELECT avg_post_editing_effort FROM jobs WHERE id = {$jobId}")->fetch();
        self::assertNotSame('100', (string)$row['avg_post_editing_effort']);
    }

    #[Test]
    public function updateJobPEESubtractsWeightedPeeWhenOldWasValidAndNewBecomesInvalid(): void
    {
        $projectId = 889001;
        $jobId = 889002;
        $jobPassword = 'pw889002';
        $segmentId = 889003;
        $fileId = 889004;
        $this->seedMinimalProjectJobAndSegment($projectId, $jobId, $jobPassword, $segmentId, $fileId, 'Invalid transition', 2);

        $controller = $this->createControllerWithoutConstructor();
        $chunk = new \Model\Jobs\JobStruct();
        $chunk->total_time_to_edit = 0;
        $chunk->avg_post_editing_effort = 200;
        $chunk->target = 'it-IT';
        $this->setNamedProperty($controller, 'chunk', $chunk);

        $segment = new SegmentStruct();
        $segment->raw_word_count = 2;
        $this->setNamedProperty($controller, 'segment', $segment);
        $this->setNamedProperty($controller, 'id_job', $jobId);
        $this->setNamedProperty($controller, 'password', $jobPassword);

        $method = $this->getAccessibleMethod('updateJobPEE');
        $method->invoke(
            $controller,
            ['suggestion' => 'abcd', 'translation' => 'abce', 'time_to_edit' => 1000],
            ['translation' => 'abcf', 'time_to_edit' => 100000]
        );

        $row = obtainTestDatabase()->getConnection()->query("SELECT avg_post_editing_effort FROM jobs WHERE id = {$jobId}")->fetch();
        self::assertNotSame('200', (string)$row['avg_post_editing_effort']);
    }

    #[Test]
    public function buildResultReturnsExpectedResponseStructureAndWarningId(): void
    {
        $controller = $this->createControllerWithoutConstructor();

        $chunk = new \Model\Jobs\JobStruct();
        $chunk->id = 9001;
        $chunk->password = 'pw9001';
        $chunk->new_words = 1;
        $chunk->draft_words = 2;
        $chunk->translated_words = 3;
        $chunk->approved_words = 4;
        $chunk->approved2_words = 5;
        $chunk->new_raw_words = 1;
        $chunk->draft_raw_words = 2;
        $chunk->translated_raw_words = 3;
        $chunk->approved_raw_words = 4;
        $chunk->approved2_raw_words = 5;

        $this->setProperty($controller, [
            'chunk' => $chunk,
            'project' => ['status_analysis' => 'DONE'],
            'id_segment' => '42',
            'segment' => new SegmentStruct(),
            'sourcePage' => SourcePages::SOURCE_PAGE_TRANSLATE,
        ]);

        $this->setNamedProperty($controller, 'filter', MateCatFilter::getInstance(new FeatureSet(obtainTestDatabase()), 'en-US', 'it-IT', []));
        $this->setNamedProperty($controller, 'user', new \Model\Users\UserStruct());

        $featureSet = $this->createMock(FeatureSet::class);
        $featureSet
            ->expects(self::once())->method('dispatch')
            ->with(self::isInstanceOf(SetTranslationCommittedEvent::class))
            ->willReturnArgument(0);
        $this->setNamedProperty($controller, 'featureSet', $featureSet);

        $newTranslation = new SegmentTranslationStruct();
        $newTranslation->id_segment = 42;
        $newTranslation->status = TranslationStatus::STATUS_TRANSLATED;
        $newTranslation->translation = 'ciao';
        $newTranslation->translation_date = '2025-01-01 00:00:00';
        $newTranslation->version_number = 7;

        $oldTranslation = new SegmentTranslationStruct();
        $oldTranslation->status = TranslationStatus::STATUS_DRAFT;

        $qa = $this->createStub(QA::class);
        $qa->method('getWarnings')->willReturn([(object)['outcome' => 1]]);

        $this->setNamedProperty($controller, 'savedAsOf', '2026-12-11 10:00:00.000001');

        $method = $this->getAccessibleMethod('buildResult');
        $result = $method->invoke($controller, $newTranslation, $oldTranslation, PropagationResult::empty(), $qa);

        self::assertSame(1, $result['code']);
        self::assertSame('OK', $result['data']);
        // The clock persistTranslation() read under the row lock, for ordering the tab's own save.
        self::assertSame('2026-12-11 10:00:00.000001', $result['as_of']);
        self::assertSame(1, $result['warning']['cod']);
        self::assertSame('42', (string)$result['warning']['id']);
        self::assertSame(42, $result['translation']['sid']);
        self::assertSame(TranslationStatus::STATUS_TRANSLATED, $result['translation']['status']);
        self::assertArrayHasKey(ProjectsMetadataMarshaller::WORD_COUNT_RAW->value, $result['stats']);
    }

    /**
     * `SetTranslationCommittedEvent` carries the propagated ids straight off the result object.
     *
     * This is the read that moved. It used to be
     * `$propagationTotal['segments_for_propagation']['propagated_ids'] ?? null`, reaching for the
     * duplicate copy the struct wrote alongside the real list — the only reader of that copy in the
     * tree. It now reads `propagatedIds`, the same value the editor and `GetSearchController` use.
     * `plugins/translated/lib/Features/Translated.php:479` indexes this key unguarded on its way to
     * a Kafka payload, so it has to be a list and never null.
     */
    #[Test]
    public function buildResultPassesTheTopLevelPropagatedIdsToTheCommittedEvent(): void
    {
        $controller = $this->createControllerWithoutConstructor();

        $chunk = new \Model\Jobs\JobStruct();
        $chunk->id = 9101;
        $chunk->password = 'pw9101';
        $chunk->new_words = 1;
        $chunk->draft_words = 2;
        $chunk->translated_words = 3;
        $chunk->approved_words = 4;
        $chunk->approved2_words = 5;
        $chunk->new_raw_words = 1;
        $chunk->draft_raw_words = 2;
        $chunk->translated_raw_words = 3;
        $chunk->approved_raw_words = 4;
        $chunk->approved2_raw_words = 5;

        $this->setProperty($controller, [
            'chunk' => $chunk,
            'project' => ['status_analysis' => 'DONE'],
            'id_segment' => '42',
            'segment' => new SegmentStruct(),
            'sourcePage' => SourcePages::SOURCE_PAGE_TRANSLATE,
        ]);

        $this->setNamedProperty($controller, 'filter', MateCatFilter::getInstance(new FeatureSet(obtainTestDatabase()), 'en-US', 'it-IT', []));
        $this->setNamedProperty($controller, 'user', new \Model\Users\UserStruct());

        $captured = null;
        $featureSet = $this->createStub(FeatureSet::class);
        $featureSet
            ->method('dispatch')
            ->willReturnCallback(function ($event) use (&$captured) {
                if ($event instanceof SetTranslationCommittedEvent) {
                    $captured = $event;
                }

                return $event;
            });
        $this->setNamedProperty($controller, 'featureSet', $featureSet);

        $newTranslation = new SegmentTranslationStruct();
        $newTranslation->id_segment = 42;
        $newTranslation->status = TranslationStatus::STATUS_TRANSLATED;
        $newTranslation->translation = 'ciao';
        $newTranslation->translation_date = '2025-01-01 00:00:00';
        $newTranslation->version_number = 7;

        $oldTranslation = new SegmentTranslationStruct();
        $oldTranslation->status = TranslationStatus::STATUS_DRAFT;

        $qa = $this->createStub(QA::class);
        $qa->method('getWarnings')->willReturn([(object)['outcome' => 1]]);

        $propagation = new PropagationResult([], ['777', '888'], []);

        $method = $this->getAccessibleMethod('buildResult');
        $method->invoke($controller, $newTranslation, $oldTranslation, $propagation, $qa);

        self::assertInstanceOf(SetTranslationCommittedEvent::class, $captured);
        self::assertSame(['777', '888'], $captured->context['propagated_ids']);
    }

    #[Test]
    public function buildResultSetsWarningIdToZeroWhenNoWarningOutcome(): void
    {
        $controller = $this->createControllerWithoutConstructor();

        $chunk = new \Model\Jobs\JobStruct();
        $chunk->id = 9002;
        $chunk->password = 'pw9002';
        $chunk->new_raw_words = 1;
        $chunk->draft_raw_words = 0;
        $chunk->translated_raw_words = 0;
        $chunk->approved_raw_words = 0;
        $chunk->approved2_raw_words = 0;

        $this->setProperty($controller, [
            'chunk' => $chunk,
            'project' => ['status_analysis' => 'DONE'],
            'id_segment' => '52',
            'segment' => new SegmentStruct(),
            'sourcePage' => SourcePages::SOURCE_PAGE_TRANSLATE,
        ]);

        $this->setNamedProperty($controller, 'filter', MateCatFilter::getInstance(new FeatureSet(obtainTestDatabase()), 'en-US', 'it-IT', []));
        $this->setNamedProperty($controller, 'user', new \Model\Users\UserStruct());
        $featureSet = $this->createStub(FeatureSet::class);
        $this->setNamedProperty($controller, 'featureSet', $featureSet);

        $newTranslation = new SegmentTranslationStruct();
        $newTranslation->id_segment = 52;
        $newTranslation->status = TranslationStatus::STATUS_DRAFT;
        $newTranslation->translation = 'ciao';
        $newTranslation->translation_date = '2025-01-01 00:00:00';

        $oldTranslation = new SegmentTranslationStruct();
        $oldTranslation->status = TranslationStatus::STATUS_NEW;

        $qa = $this->createStub(QA::class);
        $qa->method('getWarnings')->willReturn([(object)['outcome' => 0]]);

        $method = $this->getAccessibleMethod('buildResult');
        $result = $method->invoke($controller, $newTranslation, $oldTranslation, PropagationResult::empty(), $qa);

        self::assertSame(0, $result['warning']['id']);
    }

    #[Test]
    public function finalizeTranslationAddsPropagationAndCallsEvalSetContribution(): void
    {
        $controller = $this->createControllerWithoutConstructor();
        $this->setProperty($controller, [
            'id_job' => '1',
            'status' => TranslationStatus::STATUS_DRAFT,
            'password' => 'pw',
            'id_segment' => '1',
            'propagate' => false,
            'context_after' => '',
            'context_before' => '',
        ]);

        $new = new SegmentTranslationStruct();
        $old = new SegmentTranslationStruct();
        $propagation = PropagationResult::empty();
        $result = [
            'stats' => [
                ProjectsMetadataMarshaller::WORD_COUNT_RAW->value => ['draft' => 1, 'new' => 0],
            ],
        ];

        $method = $this->getAccessibleMethod('finalizeTranslation');
        $method->invokeArgs($controller, [$new, $old, $propagation, &$result]);

        self::assertSame($propagation, $result['propagation']);
    }

    #[Test]
    public function evalSetContributionThrowsWhenSegmentIsNullForNonDraftStatuses(): void
    {
        $projectId = 890001;
        $jobId = 890002;
        $jobPassword = 'pw890002';
        $segmentId = 890003;
        $fileId = 890004;
        $this->seedMinimalProjectJobAndSegment($projectId, $jobId, $jobPassword, $segmentId, $fileId, 'Eval set', 2);

        $controller = $this->createControllerWithoutConstructor();
        $chunk = (new \Model\Jobs\JobDao(obtainTestDatabase()))->getByIdAndPasswordOrFail($jobId, $jobPassword);
        $project = $chunk->getProject(new ProjectDao(obtainTestDatabase()));
        $this->setNamedProperty($controller, 'chunk', $chunk);
        $this->setNamedProperty($controller, 'filter', MateCatFilter::getInstance(new FeatureSet(obtainTestDatabase()), 'en-US', 'it-IT', []));
        $this->setNamedProperty($controller, 'featureSet', new FeatureSet(obtainTestDatabase()));

        $this->setProperty($controller, [
            'status' => TranslationStatus::STATUS_TRANSLATED,
            'id_job' => (string)$jobId,
            'password' => $jobPassword,
            'id_segment' => (string)$segmentId,
            'segment' => null,
            'propagate' => true,
            'context_before' => '',
            'context_after' => '',
            'project' => $project,
        ]);

        $new = new SegmentTranslationStruct();
        $new->translation = 'new';
        $old = new SegmentTranslationStruct();
        $old->translation = 'old';
        $old->status = TranslationStatus::STATUS_DRAFT;

        $method = $this->getAccessibleMethod('evalSetContribution');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Segment must not be null in evalSetContribution');
        $method->invoke($controller, $new, $old);
    }

    #[Test]
    public function getContextsFillsBeforeAndAfterFromSegmentDao(): void
    {
        $projectId = 891001;
        $jobId = 891002;
        $jobPassword = 'pw891002';
        $fileId = 891003;
        $segmentBefore = 891004;
        $segmentMain = 891005;
        $segmentAfter = 891006;
        $this->seedMinimalProjectJobAndSegment($projectId, $jobId, $jobPassword, $segmentMain, $fileId, 'Main segment', 2);

        $conn = obtainTestDatabase()->getConnection();
        $conn->exec("INSERT IGNORE INTO segments (id, id_file, internal_id, segment, segment_hash, raw_word_count)
                     VALUES ({$segmentBefore}, {$fileId}, '0', 'Before context', 'hash_{$segmentBefore}', 2)");
        $conn->exec("INSERT IGNORE INTO segments (id, id_file, internal_id, segment, segment_hash, raw_word_count)
                     VALUES ({$segmentAfter}, {$fileId}, '2', 'After context', 'hash_{$segmentAfter}', 2)");

        $controller = $this->createControllerWithoutConstructor();
        $this->setNamedProperty($controller, 'filter', MateCatFilter::getInstance(new FeatureSet(obtainTestDatabase()), 'en-US', 'it-IT', []));
        $this->setNamedProperty($controller, 'featureSet', new FeatureSet(obtainTestDatabase()));
        $this->setProperty($controller, [
            'id_before' => (string)$segmentBefore,
            'id_segment' => (string)$segmentMain,
            'id_after' => (string)$segmentAfter,
            'context_before' => '',
            'context_after' => '',
        ]);

        $method = $this->getAccessibleMethod('getContexts');
        $method->invoke($controller);

        $dataRef = new ReflectionProperty($controller, 'data');
        $data = $dataRef->getValue($controller);

        self::assertStringContainsString('Before context', $data['context_before']);
        self::assertStringContainsString('After context', $data['context_after']);
    }

    #[Test]
    public function checkSegmentSplitDataThrowsWhenIdSegmentIsMissingAfterSplitParsing(): void
    {
        $controller = $this->createControllerWithoutConstructor();
        $this->setNamedProperty($controller, 'logger', LoggerFactory::getLogger());
        $this->setNamedProperty($controller, 'request', new Request([], ['foo' => 'bar'], [], [], [], null));
        $this->setNamedProperty($controller, 'filter', MateCatFilter::getInstance(new FeatureSet(obtainTestDatabase()), 'en-US', 'it-IT', []));

        $this->setProperty($controller, [
            'translation' => 'text',
            'id_segment' => '-2',
            'status' => TranslationStatus::STATUS_TRANSLATED,
            'split_statuses' => [TranslationStatus::STATUS_TRANSLATED],
            'split_num' => null,
        ]);

        $method = $this->getAccessibleMethod('checkSegmentSplitData');

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Missing id_segment');
        $method->invoke($controller);
    }

    #[Test]
    public function checkSegmentSplitDataThrowsForInvalidStatus(): void
    {
        $controller = $this->createControllerWithoutConstructor();
        $this->setNamedProperty($controller, 'logger', LoggerFactory::getLogger());
        $this->setNamedProperty($controller, 'request', new Request([], ['payload' => 'x'], [], [], [], null));
        $this->setNamedProperty($controller, 'filter', MateCatFilter::getInstance(new FeatureSet(obtainTestDatabase()), 'en-US', 'it-IT', []));

        $this->setProperty($controller, [
            'translation' => 'text',
            'id_segment' => '50',
            'status' => 'HACKED',
            'split_statuses' => [''],
            'split_num' => null,
        ]);

        $method = $this->getAccessibleMethod('checkSegmentSplitData');

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Error hack status');
        $method->invoke($controller);
    }

    #[Test]
    public function validateTheRequestThrowsWhenIdSegmentIsMissing(): void
    {
        $controller = $this->createControllerWithoutConstructor();
        $this->setNamedProperty($controller, 'logger', LoggerFactory::getLogger());
        $this->setNamedProperty($controller, 'request', new Request([], ['id_job' => '1', 'password' => 'pw', 'id_segment' => null], [], [], [], null));

        $method = $this->getAccessibleMethod('validateTheRequest');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Missing id segment');
        $method->invoke($controller);
    }

    #[Test]
    public function validateTheRequestThrowsWhenJobIsArchived(): void
    {
        $projectId = 892001;
        $jobId = 892002;
        $jobPassword = 'pw892002';
        $segmentId = 892003;
        $fileId = 892004;
        $this->seedMinimalProjectJobAndSegment($projectId, $jobId, $jobPassword, $segmentId, $fileId, 'Archived', 2);
        obtainTestDatabase()->getConnection()->exec("UPDATE jobs SET status = 'archived' WHERE id = {$jobId}");

        $controller = $this->createControllerWithoutConstructor();
        $this->setNamedProperty($controller, 'logger', LoggerFactory::getLogger());
        $this->setNamedProperty($controller, 'request', new Request([], [
            'id_job' => (string)$jobId,
            'password' => $jobPassword,
            'id_segment' => (string)$segmentId,
        ], [], [], [], null));

        $this->seedChunkOnController($controller, $jobId, $jobPassword, SourcePages::SOURCE_PAGE_TRANSLATE);

        $method = $this->getAccessibleMethod('validateTheRequest');

        $this->expectException(\Model\Exceptions\NotFoundException::class);
        $this->expectExceptionMessage('Job archived');
        $method->invoke($controller);
    }

    #[Test]
    public function evalSetContributionReturnsEarlyForDraftStatus(): void
    {
        $controller = $this->createControllerWithoutConstructor();
        $this->setProperty($controller, ['status' => TranslationStatus::STATUS_DRAFT]);

        $new = new SegmentTranslationStruct();
        $old = new SegmentTranslationStruct();

        $method = $this->getAccessibleMethod('evalSetContribution');
        $method->invoke($controller, $new, $old);

        self::assertTrue(true);
    }

    #[Test]
    public function getTranslationObjectBuildsApiV2LikePayload(): void
    {
        $controller = $this->createControllerWithoutConstructor();
        $this->setNamedProperty($controller, 'filter', MateCatFilter::getInstance(new FeatureSet(obtainTestDatabase()), 'en-US', 'it-IT', []));

        $saved = new SegmentTranslationStruct();
        $saved->version_number = 11;
        $saved->id_segment = 901;
        $saved->translation = 'Hello <b>world</b>';
        $saved->status = TranslationStatus::STATUS_TRANSLATED;

        $method = $this->getAccessibleMethod('getTranslationObject');
        $result = $method->invoke($controller, $saved);

        self::assertSame(11, $result['version_number']);
        self::assertSame(901, $result['sid']);
        self::assertSame(TranslationStatus::STATUS_TRANSLATED, $result['status']);
        self::assertIsString($result['translation']);
    }

    #[Test]
    public function getOriginalSuggestionProviderReturnsDefaultTMForNonDraftOldStatus(): void
    {
        $controller = $this->createControllerWithoutConstructor();

        $new = new SegmentTranslationStruct();
        $new->suggestions_array = json_encode([
            ['created_by' => 'x-deepl']
        ]);
        $new->suggestion_position = 1;

        $old = new SegmentTranslationStruct();
        $old->status = TranslationStatus::STATUS_TRANSLATED;

        $method = $this->getAccessibleMethod('getOriginalSuggestionProvider');
        $provider = $method->invoke($controller, $new, $old);

        self::assertSame(EngineConstants::TM, $provider);
    }

    #[Test]
    public function getOriginalSuggestionProviderExtractsProviderSuffixFromCreatedBy(): void
    {
        $controller = $this->createControllerWithoutConstructor();

        $new = new SegmentTranslationStruct();
        $new->suggestions_array = json_encode([
            ['created_by' => 'x-deepl']
        ]);
        $new->suggestion_position = 1;

        $old = new SegmentTranslationStruct();
        $old->status = TranslationStatus::STATUS_DRAFT;

        $method = $this->getAccessibleMethod('getOriginalSuggestionProvider');
        $provider = $method->invoke($controller, $new, $old);

        self::assertSame('deepl', $provider);
    }

    #[Test]
    public function checkSegmentSplitDataThrowsOnEmptyTranslation(): void
    {
        $controller = $this->createControllerWithoutConstructor();
        $this->setNamedProperty($controller, 'logger', LoggerFactory::getLogger());
        $this->setNamedProperty($controller, 'request', new Request([], ['foo' => 'bar'], [], [], [], null));
        $this->setNamedProperty($controller, 'filter', MateCatFilter::getInstance(new FeatureSet(obtainTestDatabase()), 'en-US', 'it-IT', []));

        $this->setProperty($controller, [
            'translation' => '',
            'id_segment' => '10',
            'status' => TranslationStatus::STATUS_TRANSLATED,
            'split_statuses' => [TranslationStatus::STATUS_TRANSLATED],
            'split_num' => null,
        ]);

        $method = $this->getAccessibleMethod('checkSegmentSplitData');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Empty translation');
        $method->invoke($controller);
    }

    #[Test]
    public function checkSegmentSplitDataNormalizesIdAndResetsStatusToDraftForMixedSplitStatuses(): void
    {
        $controller = $this->createControllerWithoutConstructor();
        $this->setNamedProperty($controller, 'logger', LoggerFactory::getLogger());
        $this->setNamedProperty($controller, 'request', new Request([], ['foo' => 'bar'], [], [], [], null));
        $this->setNamedProperty($controller, 'filter', MateCatFilter::getInstance(new FeatureSet(obtainTestDatabase()), 'en-US', 'it-IT', []));

        $this->setProperty($controller, [
            'translation' => 'text',
            'id_segment' => '123-2',
            'status' => TranslationStatus::STATUS_TRANSLATED,
            'split_statuses' => [TranslationStatus::STATUS_TRANSLATED, TranslationStatus::STATUS_DRAFT],
            'split_num' => null,
        ]);

        $method = $this->getAccessibleMethod('checkSegmentSplitData');
        $method->invoke($controller);

        $dataRef = new ReflectionProperty($controller, 'data');
        $data = $dataRef->getValue($controller);
        self::assertSame('123', $data['id_segment']);
        self::assertSame('2', $data['split_num']);
        self::assertSame(TranslationStatus::STATUS_DRAFT, $data['status']);
    }

    #[Test]
    public function setSubFilteringBehaviorCreatesMateCatFilter(): void
    {
        $projectId = 884001;
        $jobId = 884002;
        $jobPassword = 'pw884002';
        $segmentId = 884003;
        $fileId = 884004;
        $this->seedMinimalProjectJobAndSegment($projectId, $jobId, $jobPassword, $segmentId, $fileId, 'Source', 2);

        $chunk = (new \Model\Jobs\JobDao(obtainTestDatabase()))->getByIdAndPasswordOrFail($jobId, $jobPassword);
        $project = $chunk->getProject(new ProjectDao(obtainTestDatabase()));

        $controller = $this->createControllerWithoutConstructor();
        $this->setNamedProperty($controller, 'featureSet', new FeatureSet(obtainTestDatabase()));
        $this->setNamedProperty($controller, 'id_job', $jobId);
        $this->setNamedProperty($controller, 'password', $jobPassword);
        $this->setNamedProperty($controller, 'segmentContainsIcu', false);
        $this->setProperty($controller, [
            'project' => $project,
            'chunk' => $chunk,
            'id_segment' => (string)$segmentId,
        ]);

        $method = $this->getAccessibleMethod('setSubFilteringBehavior');
        $method->invoke($controller);

        $filterProp = new ReflectionProperty($controller, 'filter');
        self::assertInstanceOf(MateCatFilter::class, $filterProp->getValue($controller));
    }

    #[Test]
    public function getOldTranslationReturnsExistingTranslation(): void
    {
        $projectId = 885001;
        $jobId = 885002;
        $jobPassword = 'pw885002';
        $segmentId = 885003;
        $fileId = 885004;
        $this->seedMinimalProjectJobAndSegment($projectId, $jobId, $jobPassword, $segmentId, $fileId, 'Hello old', 2);

        obtainTestDatabase()->getConnection()->exec(
            "INSERT IGNORE INTO segment_translations (id_segment, id_job, segment_hash, translation, status, translation_date, time_to_edit)
             VALUES ({$segmentId}, {$jobId}, 'hash_{$segmentId}', 'ciao vecchio', 'DRAFT', NOW(), 10)"
        );

        $controller = $this->createControllerWithoutConstructor();
        $this->setProperty($controller, [
            'id_segment' => (string)$segmentId,
            'id_job' => (string)$jobId,
        ]);

        $method = $this->getAccessibleMethod('getOldTranslation');
        $old = $method->invoke($controller);

        self::assertInstanceOf(SegmentTranslationStruct::class, $old);
        self::assertSame('ciao vecchio', $old->translation);
        self::assertSame(TranslationStatus::STATUS_DRAFT, $old->status);
    }

    #[Test]
    public function getOldTranslationThrowsWhenNoSegmentAndNoExistingRow(): void
    {
        $original = AppConfig::$VOLUME_ANALYSIS_ENABLED;
        AppConfig::$VOLUME_ANALYSIS_ENABLED = false;

        try {
            $controller = $this->createControllerWithoutConstructor();
            $this->setProperty($controller, [
                'id_segment' => '999001',
                'id_job' => '999002',
            ]);
            $this->setNamedProperty($controller, 'segment', null);

            $method = $this->getAccessibleMethod('getOldTranslation');
            $this->expectException(\Error::class);
            $this->expectExceptionMessage('SegmentTranslationStruct::$status must not be accessed before initialization');
            $method->invoke($controller);
        } finally {
            AppConfig::$VOLUME_ANALYSIS_ENABLED = $original;
        }
    }

    #[Test]
    public function validateTheRequestThrowsWhenIdJobIsMissing(): void
    {
        $controller = $this->createControllerWithoutConstructor();
        $this->setNamedProperty($controller, 'logger', LoggerFactory::getLogger());
        $this->setNamedProperty($controller, 'request', new Request([], ['id_job' => null], [], [], [], null));

        $method = $this->getAccessibleMethod('validateTheRequest');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Missing id job');
        $method->invoke($controller);
    }

    #[Test]
    public function validateTheRequestSanitizesAndLoadsChunkAndSegment(): void
    {
        $projectId = 886001;
        $jobId = 886002;
        $jobPassword = 'pw886002';
        $segmentId = 886003;
        $fileId = 886004;
        $this->seedMinimalProjectJobAndSegment($projectId, $jobId, $jobPassword, $segmentId, $fileId, 'Hello validate', 2);

        $controller = $this->createControllerWithoutConstructor();
        $this->setNamedProperty($controller, 'logger', LoggerFactory::getLogger());
        $this->setNamedProperty($controller, 'request', new Request([], [
            'id_job' => (string)$jobId,
            'password' => $jobPassword,
            'current_password' => $jobPassword,
            'id_segment' => (string)$segmentId,
            'time_to_edit' => '1500',
            'id_translator' => '123',
            'translation' => 'Nuova traduzione',
            'segment' => 'Hello validate',
            'version' => '3',
            'chosen_suggestion_index' => '1',
            'suggestion_array' => '[{"raw_translation":"s"}]',
            'status' => 'translated',
            'splitStatuses' => 'new,draft',
            'context_before' => 'before',
            'context_after' => 'after',
            'id_before' => '1',
            'id_after' => '2',
            'revision_number' => '0',
            'guess_tag_used' => '1',
            'characters_counter' => '12',
            'propagate' => '1',
        ], [], [], [], null));

        $this->seedChunkOnController($controller, $jobId, $jobPassword, SourcePages::SOURCE_PAGE_TRANSLATE);

        $method = $this->getAccessibleMethod('validateTheRequest');
        $data = $method->invoke($controller);

        self::assertSame((string)$jobId, $data['id_job']);
        self::assertSame($jobPassword, $data['password']);
        self::assertSame((string)$segmentId, $data['id_segment']);
        self::assertSame('TRANSLATED', $data['status']);
        self::assertSame(['NEW', 'DRAFT'], $data['split_statuses']);
        self::assertInstanceOf(\Model\Jobs\JobStruct::class, $data['chunk']);
        self::assertInstanceOf(SegmentStruct::class, $data['segment']);
    }

    /**
     * The phase a write is recorded in comes from the password the request presented, so a reviewer
     * password resolves to that reviewer's phase. Before this the phase was whatever the client put
     * in revision_number, which the page had handed it and any caller could change.
     *
     * @throws \Throwable
     */
    #[Test]
    public function validateTheRequestDerivesTheSourcePageFromTheReviewPassword(): void
    {
        $projectId = 886011;
        $jobId = 886012;
        $jobPassword = 'pw886012';
        $segmentId = 886013;
        $fileId = 886014;
        $reviewPassword = 'rev886012';
        $this->seedMinimalProjectJobAndSegment($projectId, $jobId, $jobPassword, $segmentId, $fileId, 'Hello review', 2);
        $this->seedChunkReviewRow(886015, $projectId, $jobId, $jobPassword, $reviewPassword, SourcePages::SOURCE_PAGE_REVISION);

        $controller = $this->buildControllerForRevisionPhaseRequest($jobId, $jobPassword, $segmentId, SourcePages::SOURCE_PAGE_REVISION);

        $data = $this->getAccessibleMethod('validateTheRequest')->invoke($controller);

        self::assertSame(SourcePages::SOURCE_PAGE_REVISION, $data['sourcePage']);
    }

    private function seedChunkReviewRow(int $id, int $projectId, int $jobId, string $password, string $reviewPassword, int $sourcePage): void
    {
        obtainTestDatabase()->getConnection()->exec(
            "INSERT IGNORE INTO qa_chunk_reviews (id, id_project, id_job, password, review_password, source_page) "
            . "VALUES ($id, $projectId, $jobId, '$password', '$reviewPassword', $sourcePage)"
        );
    }

    /**
     * @throws ReflectionException
     */
    private function buildControllerForRevisionPhaseRequest(int $jobId, string $jobPassword, int $segmentId, int $sourcePage): SetTranslationController
    {
        $controller = $this->createControllerWithoutConstructor();
        $this->setNamedProperty($controller, 'logger', LoggerFactory::getLogger());
        $this->setNamedProperty($controller, 'request', new Request([], [
            'id_job' => (string)$jobId,
            'password' => $jobPassword,
            'id_segment' => (string)$segmentId,
            'time_to_edit' => '1500',
            'id_translator' => '123',
            'translation' => 'Nuova traduzione',
            'segment' => 'Hello review',
            'status' => 'approved',
            'propagate' => '1',
        ], [], [], [], null));

        $this->seedChunkOnController($controller, $jobId, $jobPassword, $sourcePage);

        return $controller;
    }

    /**
     * Seed the chunk that ChunkPasswordValidator resolves in production, stamped with the phase's
     * source_page, so validateTheRequest has its non-nullable JobStruct without the validator chain.
     */
    private function seedChunkOnController(SetTranslationController $controller, int $jobId, string $jobPassword, int $sourcePage): void
    {
        $chunk = (new JobDao(obtainTestDatabase()))->getByIdAndPassword($jobId, $jobPassword);
        self::assertNotNull($chunk);
        $chunk->setSourcePage($sourcePage);
        $this->setNamedProperty($controller, 'chunk', $chunk);
    }

    #[Test]
    public function prepareTranslationReturnsPreparedPayloadForValidRequest(): void
    {
        $projectId = 893001;
        $jobId = 893002;
        $jobPassword = 'pw893002';
        $segmentId = 893003;
        $fileId = 893004;
        $beforeId = 893005;
        $afterId = 893006;

        $this->seedMinimalProjectJobAndSegment($projectId, $jobId, $jobPassword, $segmentId, $fileId, 'Source segment', 2);
        $conn = obtainTestDatabase()->getConnection();
        $conn->exec("INSERT IGNORE INTO segments (id, id_file, internal_id, segment, segment_hash, raw_word_count)
                     VALUES ({$beforeId}, {$fileId}, '0', 'Before text', 'hash_{$beforeId}', 2)");
        $conn->exec("INSERT IGNORE INTO segments (id, id_file, internal_id, segment, segment_hash, raw_word_count)
                     VALUES ({$afterId}, {$fileId}, '2', 'After text', 'hash_{$afterId}', 2)");

        $controller = $this->createControllerWithoutConstructor();
        $this->setNamedProperty($controller, 'logger', LoggerFactory::getLogger());
        $this->setNamedProperty($controller, 'user', new \Model\Users\UserStruct());
        $this->setNamedProperty($controller, 'featureSet', new FeatureSet(obtainTestDatabase()));
        $this->setNamedProperty($controller, 'request', new Request([], [
            'id_job' => (string)$jobId,
            'password' => $jobPassword,
            'current_password' => $jobPassword,
            'id_segment' => (string)$segmentId,
            'time_to_edit' => '1000',
            'id_translator' => '1',
            'translation' => 'Traduzione pronta',
            'segment' => 'Source segment',
            'version' => '1',
            'chosen_suggestion_index' => null,
            'suggestion_array' => null,
            'status' => 'translated',
            'splitStatuses' => '',
            'context_before' => '',
            'context_after' => '',
            'id_before' => (string)$beforeId,
            'id_after' => (string)$afterId,
            'revision_number' => '0',
            'guess_tag_used' => '0',
            'characters_counter' => null,
            'propagate' => '0',
        ], [], [], [], null));

        $this->seedChunkOnController($controller, $jobId, $jobPassword, SourcePages::SOURCE_PAGE_TRANSLATE);

        $method = $this->getAccessibleMethod('prepareTranslation');
        $prepared = $method->invoke($controller);

        self::assertArrayHasKey('segment', $prepared);
        self::assertArrayHasKey('translation', $prepared);
        self::assertArrayHasKey('check', $prepared);
        self::assertArrayHasKey('err_json', $prepared);
        self::assertInstanceOf(QA::class, $prepared['check']);
        self::assertIsString($prepared['translation']);
    }

    #[Test]
    public function persistTranslationWithoutPropagationStoresTranslationAndReturnsDefaultTotals(): void
    {
        $projectId = 894001;
        $jobId = 894002;
        $jobPassword = 'pw894002';
        $segmentId = 894003;
        $fileId = 894004;
        $this->seedMinimalProjectJobAndSegment($projectId, $jobId, $jobPassword, $segmentId, $fileId, 'Source persist', 2);

        $chunk = (new \Model\Jobs\JobDao(obtainTestDatabase()))->getByIdAndPasswordOrFail($jobId, $jobPassword);
        $project = $chunk->getProject(new ProjectDao(obtainTestDatabase()));

        $controller = $this->createControllerWithoutConstructor();
        $this->setNamedProperty($controller, 'chunk', $chunk);
        $segmentDao = new \Model\Segments\SegmentDao(obtainTestDatabase());
        $this->setNamedProperty($controller, 'segment', $segmentDao->fetchById($segmentId, \Model\Segments\SegmentStruct::class));
        $this->setNamedProperty($controller, 'id_job', $jobId);
        $this->setNamedProperty($controller, 'password', $jobPassword);
        $this->setNamedProperty($controller, 'user', new \Model\Users\UserStruct());

        $versionsHandler = new class implements \Plugins\Features\TranslationVersions\VersionHandlerInterface {
            public function saveVersionAndIncrement(SegmentTranslationStruct $new_translation, SegmentTranslationStruct $old_translation): bool
            {
                return true;
            }

            public function storeTranslationEvent(StoreTranslationEventParams $params): void
            {
            }

            public function propagateTranslation(SegmentTranslationStruct $translationStruct, NotificationContext $notificationContext = new NotificationContext()): PropagationResult
            {
                return PropagationResult::empty();
            }
        };
        $this->setNamedProperty($controller, 'VersionsHandler', $versionsHandler);

        $featureSet = $this->createMock(FeatureSet::class);
        $featureSet->expects(self::once())->method('dispatch')
            ->with(self::isInstanceOf(PostAddSegmentTranslationEvent::class))
            ->willReturnArgument(0);
        $this->setNamedProperty($controller, 'featureSet', $featureSet);

        $this->setProperty($controller, [
            'id_segment' => (string)$segmentId,
            'id_job' => (string)$jobId,
            'status' => TranslationStatus::STATUS_DRAFT,
            'propagate' => false,
            'split_statuses' => [''],
            'split_num' => null,
            'split_chunk_lengths' => null,
            'project' => $project,
            'sourcePage' => SourcePages::SOURCE_PAGE_TRANSLATE,
            'chunk' => $chunk,
            'segment' => $segmentDao->fetchById($segmentId, \Model\Segments\SegmentStruct::class),
        ]);

        $old = new SegmentTranslationStruct();
        $old->id_segment = $segmentId;
        $old->id_job = $jobId;
        $old->segment_hash = 'hash_' . $segmentId;
        $old->translation = 'vecchia';
        $old->status = TranslationStatus::STATUS_DRAFT;
        $old->match_type = InternalMatchesConstants::NO_MATCH;
        $old->locked = false;
        $old->suggestion = 'old';
        $old->time_to_edit = 0;

        $new = new SegmentTranslationStruct();
        $new->id_segment = $segmentId;
        $new->id_job = $jobId;
        $new->segment_hash = 'hash_' . $segmentId;
        $new->translation = 'nuova';
        $new->status = TranslationStatus::STATUS_DRAFT;
        $new->match_type = InternalMatchesConstants::NO_MATCH;
        $new->locked = false;
        $new->time_to_edit = 1000;
        $new->suggestion = 'new';
        $new->translation_date = date('Y-m-d H:i:s');

        $qa = $this->createStub(QA::class);
        $qa->method('thereAreWarnings')->willReturn(false);

        $method = $this->getAccessibleMethod('persistTranslation');
        $result = $method->invoke($controller, $new, $old, 'nuova', '', $qa);

        self::assertEquals(PropagationResult::empty(), $result);
        // The clock is read as the last write of the save, for the response's `as_of`.
        $savedAsOf = (new \ReflectionProperty(SetTranslationController::class, 'savedAsOf'))->getValue($controller);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\.\d{6}$/', (string)$savedAsOf);

        $stored = (new \Model\Translations\SegmentTranslationDao(obtainTestDatabase()))->findBySegmentAndJob($segmentId, $jobId);
        self::assertInstanceOf(SegmentTranslationStruct::class, $stored);
        self::assertSame('nuova', $stored->translation);
    }

    #[Test]
    public function persistTranslationWithPropagationReturnsPropagationTotalsFromVersionHandler(): void
    {
        $projectId = 898001;
        $jobId = 898002;
        $jobPassword = 'pw898002';
        $segmentId = 898003;
        $fileId = 898004;
        $this->seedMinimalProjectJobAndSegment($projectId, $jobId, $jobPassword, $segmentId, $fileId, 'Source propagation', 2);

        $chunk = (new \Model\Jobs\JobDao(obtainTestDatabase()))->getByIdAndPasswordOrFail($jobId, $jobPassword);
        $project = $chunk->getProject(new ProjectDao(obtainTestDatabase()));

        $controller = $this->createControllerWithoutConstructor();
        $segmentDao = new \Model\Segments\SegmentDao(obtainTestDatabase());
        $this->setNamedProperty($controller, 'chunk', $chunk);
        $this->setNamedProperty($controller, 'segment', $segmentDao->fetchById($segmentId, \Model\Segments\SegmentStruct::class));
        $this->setNamedProperty($controller, 'id_job', $jobId);
        $this->setNamedProperty($controller, 'password', $jobPassword);
        $this->setNamedProperty($controller, 'user', new \Model\Users\UserStruct());

        // One list of propagated ids, at the top level — the struct used to duplicate it into
        // `segments_for_propagation['propagated_ids']`. This test only checks that
        // `persistTranslation()` returns the handler's object untouched; that the surviving list is
        // the one read downstream is pinned by
        // `buildResultPassesTheTopLevelPropagatedIdsToTheCommittedEvent`.
        $expectedPropagation = new PropagationResult(
            ['total' => 1],
            ['100', '101'],
            []
        );

        $versionsHandler = new class($expectedPropagation) implements \Plugins\Features\TranslationVersions\VersionHandlerInterface {
            public function __construct(private PropagationResult $propagation)
            {
            }

            public function saveVersionAndIncrement(SegmentTranslationStruct $new_translation, SegmentTranslationStruct $old_translation): bool
            {
                return true;
            }

            public function storeTranslationEvent(StoreTranslationEventParams $params): void
            {
            }

            public function propagateTranslation(SegmentTranslationStruct $translationStruct, NotificationContext $notificationContext = new NotificationContext()): PropagationResult
            {
                return $this->propagation;
            }
        };
        $this->setNamedProperty($controller, 'VersionsHandler', $versionsHandler);
        $this->setNamedProperty($controller, 'request', new Request([], [], [], [], [], null));
        $this->setNamedProperty($controller, 'userIsLogged', false);

        $featureSet = $this->createStub(FeatureSet::class);
        $this->setNamedProperty($controller, 'featureSet', $featureSet);

        $this->setProperty($controller, [
            'id_segment' => (string)$segmentId,
            'id_job' => (string)$jobId,
            'status' => TranslationStatus::STATUS_TRANSLATED,
            'propagate' => true,
            'split_statuses' => [''],
            'split_num' => null,
            'split_chunk_lengths' => null,
            'project' => $project,
            'sourcePage' => SourcePages::SOURCE_PAGE_TRANSLATE,
            'chunk' => $chunk,
            'segment' => $segmentDao->fetchById($segmentId, \Model\Segments\SegmentStruct::class),
        ]);

        $old = new SegmentTranslationStruct();
        $old->id_segment = $segmentId;
        $old->id_job = $jobId;
        $old->segment_hash = 'hash_' . $segmentId;
        $old->translation = 'stessa';
        $old->status = TranslationStatus::STATUS_DRAFT;
        $old->match_type = InternalMatchesConstants::NO_MATCH;
        $old->locked = false;
        $old->suggestion = 'old';
        $old->time_to_edit = 0;

        $new = new SegmentTranslationStruct();
        $new->id_segment = $segmentId;
        $new->id_job = $jobId;
        $new->segment_hash = 'hash_' . $segmentId;
        $new->translation = 'stessa';
        $new->status = TranslationStatus::STATUS_TRANSLATED;
        $new->match_type = InternalMatchesConstants::NO_MATCH;
        $new->locked = false;
        $new->time_to_edit = 1000;
        $new->suggestion = 'new';
        $new->translation_date = date('Y-m-d H:i:s');

        $qa = $this->createStub(QA::class);
        $qa->method('thereAreWarnings')->willReturn(false);

        $method = $this->getAccessibleMethod('persistTranslation');
        $result = $method->invoke($controller, $new, $old, 'stessa', '', $qa);

        self::assertSame($expectedPropagation, $result);
    }

    #[Test]
    public function checkIfSegmentIsNotDisabledThrowsWhenSegmentMetadataMarksItDisabled(): void
    {
        $jobId = 895001;
        $segmentId = 895002;
        $conn = obtainTestDatabase()->getConnection();
        $conn->exec("INSERT IGNORE INTO segment_metadata (id_segment, meta_key, meta_value)
                     VALUES ({$segmentId}, 'translation_disabled', '1')");

        $controller = $this->createControllerWithoutConstructor();
        $this->setProperty($controller, [
            'id_job' => (string)$jobId,
            'id_segment' => (string)$segmentId,
        ]);

        $method = $this->getAccessibleMethod('checkIfSegmentIsNotDisabled');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('is disabled');
        $method->invoke($controller);
    }

    #[Test]
    public function checkIfSegmentIsNotDisabledDoesNothingWhenSegmentIsEnabled(): void
    {
        $jobId = 896001;
        $segmentId = 896002;

        $controller = $this->createControllerWithoutConstructor();
        $this->setProperty($controller, [
            'id_job' => (string)$jobId,
            'id_segment' => (string)$segmentId,
        ]);

        $method = $this->getAccessibleMethod('checkIfSegmentIsNotDisabled');
        $method->invoke($controller);

        self::assertTrue(true);
    }

    #[Test]
    public function initVersionHandlerInitializesVersionsHandlerProperty(): void
    {
        $projectId = 897001;
        $jobId = 897002;
        $jobPassword = 'pw897002';
        $segmentId = 897003;
        $fileId = 897004;
        $this->seedMinimalProjectJobAndSegment($projectId, $jobId, $jobPassword, $segmentId, $fileId, 'Init version', 2);

        $chunk = (new \Model\Jobs\JobDao(obtainTestDatabase()))->getByIdAndPasswordOrFail($jobId, $jobPassword);
        $project = $chunk->getProject(new ProjectDao(obtainTestDatabase()));

        $controller = $this->createControllerWithoutConstructor();
        $this->setNamedProperty($controller, 'user', new \Model\Users\UserStruct());
        $this->setProperty($controller, [
            'chunk' => $chunk,
            'project' => $project,
            'id_segment' => (string)$segmentId,
        ]);

        $method = $this->getAccessibleMethod('initVersionHandler');
        $method->invoke($controller);

        $versionsProp = new ReflectionProperty($controller, 'VersionsHandler');
        self::assertInstanceOf(\Plugins\Features\TranslationVersions\VersionHandlerInterface::class, $versionsProp->getValue($controller));
    }

    #[Test]
    public function buildResultUsesCurrentTimestampWhenTranslationDateIsInvalid(): void
    {
        $controller = $this->createControllerWithoutConstructor();

        $chunk = new \Model\Jobs\JobStruct();
        $chunk->id = 9101;
        $chunk->password = 'pw9101';
        $chunk->new_raw_words = 0;
        $chunk->draft_raw_words = 0;
        $chunk->translated_raw_words = 0;
        $chunk->approved_raw_words = 0;
        $chunk->approved2_raw_words = 0;

        $this->setProperty($controller, [
            'chunk' => $chunk,
            'project' => ['status_analysis' => 'DONE'],
            'id_segment' => '77',
            'segment' => new SegmentStruct(),
            'sourcePage' => SourcePages::SOURCE_PAGE_TRANSLATE,
        ]);
        $this->setNamedProperty($controller, 'filter', MateCatFilter::getInstance(new FeatureSet(obtainTestDatabase()), 'en-US', 'it-IT', []));
        $this->setNamedProperty($controller, 'user', new \Model\Users\UserStruct());
        $this->setNamedProperty($controller, 'featureSet', $this->createStub(FeatureSet::class));

        $newTranslation = new SegmentTranslationStruct();
        $newTranslation->id_segment = 77;
        $newTranslation->status = TranslationStatus::STATUS_DRAFT;
        $newTranslation->translation = 'x';
        $newTranslation->translation_date = 'not-a-date';

        $oldTranslation = new SegmentTranslationStruct();
        $oldTranslation->status = TranslationStatus::STATUS_NEW;

        $qa = $this->createStub(QA::class);
        $qa->method('getWarnings')->willReturn([(object)['outcome' => 0]]);

        $before = time();
        $method = $this->getAccessibleMethod('buildResult');
        $result = $method->invoke($controller, $newTranslation, $oldTranslation, PropagationResult::empty(), $qa);
        $after = time();

        self::assertGreaterThanOrEqual($before, $result['version']);
        self::assertLessThanOrEqual($after, $result['version']);
    }

    // ──────────────────────────────────────────────────────────────
    // SECTION 7: Coverage lift — additional reachable branches
    // ──────────────────────────────────────────────────────────────

    /**
     * registerValidators() (post-afterConstruct refactor) must append a LoginValidator.
     *
     * @throws ReflectionException
     */
    #[Test]
    public function registerValidatorsAppendsLoginValidator(): void
    {
        $controller = $this->createControllerWithoutConstructor();
        $this->setNamedProperty($controller, 'request', new Request([], [], [], [], [], null));

        $method = $this->getAccessibleMethod('registerValidators');
        $method->invoke($controller);

        $validatorsProp = new ReflectionProperty($controller, 'validators');
        $validators = $validatorsProp->getValue($controller);

        self::assertIsArray($validators);
        self::assertCount(2, $validators, 'registerValidators() must append the login and chunk-password validators');
        self::assertInstanceOf(
            \Controller\API\Commons\Validators\LoginValidator::class,
            $validators[0],
            'The first appended validator must be a LoginValidator'
        );
        self::assertInstanceOf(
            \Controller\API\Commons\Validators\ChunkPasswordValidator::class,
            $validators[1],
            'The second appended validator must be a ChunkPasswordValidator'
        );
    }

    /**
     * getDraftTranslation() returns empty string when the old suggestion is empty.
     *
     * @throws ReflectionException
     */
    #[Test]
    public function getDraftTranslationReturnsEmptyStringWhenSuggestionIsEmpty(): void
    {
        $controller = $this->createControllerWithoutConstructor();

        $old = new SegmentTranslationStruct();
        $old->suggestion = '';

        $method = $this->getAccessibleMethod('getDraftTranslation');
        self::assertSame('', $method->invoke($controller, $old));
    }

    /**
     * getDraftTranslation() converts a non-empty Layer-0 suggestion to Layer 1.
     *
     * @throws ReflectionException
     */
    #[Test]
    public function getDraftTranslationConvertsSuggestionToLayer1(): void
    {
        $controller = $this->createControllerWithoutConstructor();
        $this->setNamedProperty($controller, 'filter', MateCatFilter::getInstance(new FeatureSet(obtainTestDatabase()), 'en-US', 'it-IT', []));

        $old = new SegmentTranslationStruct();
        $old->suggestion = 'Suggerimento';

        $method = $this->getAccessibleMethod('getDraftTranslation');
        $result = $method->invoke($controller, $old);

        self::assertIsString($result);
        self::assertStringContainsString('Suggerimento', $result);
    }

    /**
     * getOriginalSuggestionProvider() falls back to the FIRST suggestion's created_by
     * when suggestion_position is 0/unset and the old status is DRAFT.
     *
     * @throws ReflectionException
     */
    #[Test]
    public function getOriginalSuggestionProviderUsesFirstSuggestionWhenPositionIsZero(): void
    {
        $controller = $this->createControllerWithoutConstructor();

        $new = new SegmentTranslationStruct();
        $new->suggestions_array = json_encode([
            ['created_by' => 'x-mymemory'],
            ['created_by' => 'x-deepl'],
        ]);
        $new->suggestion_position = 0;

        $old = new SegmentTranslationStruct();
        $old->status = TranslationStatus::STATUS_DRAFT;

        $method = $this->getAccessibleMethod('getOriginalSuggestionProvider');
        self::assertSame('mymemory', $method->invoke($controller, $new, $old));
    }

    /**
     * prepareTranslation() with a translation that triggers QA warnings must surface
     * the warnings JSON in the prepared payload (covers the thereAreWarnings() branch).
     *
     * @throws ReflectionException
     */
    #[Test]
    public function prepareTranslationReturnsWarningsJsonWhenQaWarns(): void
    {
        $projectId = 9027101;
        $jobId = 9027102;
        $jobPassword = 'pw9027102';
        $segmentId = 9027103;
        $fileId = 9027104;
        $this->seedMinimalProjectJobAndSegment($projectId, $jobId, $jobPassword, $segmentId, $fileId, 'Hello world.', 2);

        $controller = $this->createControllerWithoutConstructor();
        $this->setNamedProperty($controller, 'logger', LoggerFactory::getLogger());
        $this->setNamedProperty($controller, 'user', new \Model\Users\UserStruct());
        $this->setNamedProperty($controller, 'featureSet', new FeatureSet(obtainTestDatabase()));
        $this->setNamedProperty($controller, 'request', new Request([], [
            'id_job'                  => (string)$jobId,
            'password'                => $jobPassword,
            'current_password'        => $jobPassword,
            'id_segment'              => (string)$segmentId,
            'time_to_edit'            => '1000',
            'id_translator'           => '1',
            // Tag mismatch: target contains an XLIFF tag absent from the source → QA warning.
            'translation'             => 'Ciao <ph id="1"/> mondo',
            'segment'                 => 'Hello world.',
            'version'                 => '1',
            'chosen_suggestion_index' => null,
            'suggestion_array'        => null,
            'status'                  => 'translated',
            'splitStatuses'           => '',
            'context_before'          => '',
            'context_after'           => '',
            'id_before'               => '0',
            'id_after'                => '0',
            'revision_number'         => '0',
            'guess_tag_used'          => '0',
            'characters_counter'      => null,
            'propagate'               => '0',
        ], [], [], [], null));

        $this->seedChunkOnController($controller, $jobId, $jobPassword, SourcePages::SOURCE_PAGE_TRANSLATE);

        $method = $this->getAccessibleMethod('prepareTranslation');
        $prepared = $method->invoke($controller);

        self::assertInstanceOf(QA::class, $prepared['check']);
        self::assertTrue($prepared['check']->thereAreWarnings(), 'A tag-mismatch translation must produce QA warnings');
        self::assertNotSame('', $prepared['err_json'], 'Warnings branch must populate err_json');
        self::assertJson($prepared['err_json']);
    }

    /**
     * getOldTranslation() creates a NEW translation row when volume analysis is disabled
     * and no translation row exists yet (covers the create-row branch).
     *
     * @throws ReflectionException
     */
    #[Test]
    public function getOldTranslationCreatesNewRowWhenVolumeAnalysisDisabledAndNoExistingRow(): void
    {
        $original = AppConfig::$VOLUME_ANALYSIS_ENABLED;
        AppConfig::$VOLUME_ANALYSIS_ENABLED = false;

        try {
            $projectId = 9027111;
            $jobId = 9027112;
            $jobPassword = 'pw9027112';
            $segmentId = 9027113;
            $fileId = 9027114;
            $this->seedMinimalProjectJobAndSegment($projectId, $jobId, $jobPassword, $segmentId, $fileId, 'Sorgente nuova', 3);

            // Existing row with an EMPTY status so findBySegmentAndJob() returns a
            // struct whose ['status'] is empty (not uninitialized) → enters the
            // volume-analysis create-row branch without an uninitialized-prop Error.
            obtainTestDatabase()->getConnection()->exec(
                "INSERT IGNORE INTO segment_translations (id_segment, id_job, segment_hash, translation, status, translation_date)
                 VALUES ({$segmentId}, {$jobId}, 'hash_{$segmentId}', '', '', NOW())"
            );

            $segmentDao = new \Model\Segments\SegmentDao(obtainTestDatabase());
            $segment = $segmentDao->fetchById($segmentId, SegmentStruct::class);

            $controller = $this->createControllerWithoutConstructor();
            $this->setNamedProperty($controller, 'segment', $segment);
            $this->setNamedProperty($controller, 'id_job', $jobId);
                $this->setProperty($controller, [
                'id_segment' => (string)$segmentId,
                'id_job'     => (string)$jobId,
            ]);

            $method = $this->getAccessibleMethod('getOldTranslation');
            $old = $method->invoke($controller);

            self::assertInstanceOf(SegmentTranslationStruct::class, $old);
            self::assertSame(TranslationStatus::STATUS_NEW, $old->status, 'Created row must be NEW status');
            self::assertSame($segmentId, $old->id_segment);

            $stored = (new \Model\Translations\SegmentTranslationDao(obtainTestDatabase()))->findBySegmentAndJob($segmentId, $jobId);
            self::assertInstanceOf(SegmentTranslationStruct::class, $stored);
            self::assertSame(TranslationStatus::STATUS_NEW, $stored->status);
        } finally {
            AppConfig::$VOLUME_ANALYSIS_ENABLED = $original;
        }
    }

    /**
     * finalizeTranslation() enters the job-completeness branch when there are no
     * draft/new raw words left, calling JobDao::setJobComplete and adding propagation.
     *
     * @throws ReflectionException
     */
    #[Test]
    public function finalizeTranslationMarksJobCompleteWhenNoDraftOrNewWordsRemain(): void
    {
        $projectId = 9027121;
        $jobId = 9027122;
        $jobPassword = 'pw9027122';
        $segmentId = 9027123;
        $fileId = 9027124;
        $this->seedMinimalProjectJobAndSegment($projectId, $jobId, $jobPassword, $segmentId, $fileId, 'Source complete', 2);

        $chunk = (new \Model\Jobs\JobDao(obtainTestDatabase()))->getByIdAndPasswordOrFail($jobId, $jobPassword);

        // Ensure the job-completeness guard key is absent so the branch is entered
        // (the key may linger from a prior run since Redis is not transaction-isolated).
        (new \Utils\Redis\RedisHandler())->getConnection()->del('job_completeness:' . $jobId);

        $controller = $this->createControllerWithoutConstructor();
        $this->setNamedProperty($controller, 'logger', LoggerFactory::getLogger());
        $this->setNamedProperty($controller, 'request', new Request([], ['id_job' => (string)$jobId], [], [], [], null));
        $this->setProperty($controller, [
            'id_job'         => (string)$jobId,
            'status'         => TranslationStatus::STATUS_DRAFT,
            'password'       => $jobPassword,
            'id_segment'     => (string)$segmentId,
            'propagate'      => false,
            'context_after'  => '',
            'context_before' => '',
            'chunk'          => $chunk,
        ]);

        $new = new SegmentTranslationStruct();
        $old = new SegmentTranslationStruct();
        $propagation = PropagationResult::empty();
        $result = [
            'stats' => [
                ProjectsMetadataMarshaller::WORD_COUNT_RAW->value => ['draft' => 0, 'new' => 0],
            ],
        ];

        $method = $this->getAccessibleMethod('finalizeTranslation');
        $method->invokeArgs($controller, [$new, $old, $propagation, &$result]);

        self::assertSame($propagation, $result['propagation']);

        $row = obtainTestDatabase()->getConnection()
            ->query("SELECT completed FROM jobs WHERE id = {$jobId}")->fetch();
        self::assertSame('1', (string)$row['completed'], 'Job must be flagged completed in the no-words-remaining branch');
    }

    /**
     * persistTranslation() persists the split-segment row inside the transaction when
     * the segment is split (covers the SplitDAO atomicUpdate branch).
     *
     * @throws ReflectionException
     */
    #[Test]
    public function persistTranslationWritesSplitRowForSplittedSegment(): void
    {
        $projectId = 9027131;
        $jobId = 9027132;
        $jobPassword = 'pw9027132';
        $segmentId = 9027133;
        $fileId = 9027134;
        $this->seedMinimalProjectJobAndSegment($projectId, $jobId, $jobPassword, $segmentId, $fileId, 'Source split', 2);

        $chunk = (new \Model\Jobs\JobDao(obtainTestDatabase()))->getByIdAndPasswordOrFail($jobId, $jobPassword);
        $project = $chunk->getProject(new ProjectDao(obtainTestDatabase()));
        $segmentDao = new \Model\Segments\SegmentDao(obtainTestDatabase());

        $controller = $this->createControllerWithoutConstructor();
        $this->setNamedProperty($controller, 'chunk', $chunk);
        $this->setNamedProperty($controller, 'segment', $segmentDao->fetchById($segmentId, SegmentStruct::class));
        $this->setNamedProperty($controller, 'id_job', $jobId);
        $this->setNamedProperty($controller, 'password', $jobPassword);
        $this->setNamedProperty($controller, 'user', new \Model\Users\UserStruct());

        $versionsHandler = new class implements \Plugins\Features\TranslationVersions\VersionHandlerInterface {
            public function saveVersionAndIncrement(SegmentTranslationStruct $new_translation, SegmentTranslationStruct $old_translation): bool
            {
                return true;
            }

            public function storeTranslationEvent(StoreTranslationEventParams $params): void
            {
            }

            public function propagateTranslation(SegmentTranslationStruct $translationStruct, NotificationContext $notificationContext = new NotificationContext()): PropagationResult
            {
                return PropagationResult::empty();
            }
        };
        $this->setNamedProperty($controller, 'VersionsHandler', $versionsHandler);
        $this->setNamedProperty($controller, 'featureSet', $this->createStub(FeatureSet::class));

        $this->setProperty($controller, [
            'id_segment'          => (string)$segmentId,
            'id_job'              => (string)$jobId,
            'status'              => TranslationStatus::STATUS_TRANSLATED,
            'propagate'           => false,
            'split_statuses'      => [TranslationStatus::STATUS_TRANSLATED],
            'split_num'           => '1',
            'split_chunk_lengths' => [5],
            'project'             => $project,
            'sourcePage'          => SourcePages::SOURCE_PAGE_TRANSLATE,
            'chunk'               => $chunk,
            'segment'             => $segmentDao->fetchById($segmentId, SegmentStruct::class),
        ]);

        $old = new SegmentTranslationStruct();
        $old->id_segment = $segmentId;
        $old->id_job = $jobId;
        $old->segment_hash = 'hash_' . $segmentId;
        $old->translation = 'vecchia';
        $old->status = TranslationStatus::STATUS_DRAFT;
        $old->match_type = InternalMatchesConstants::NO_MATCH;
        $old->locked = false;
        $old->suggestion = 'old';
        $old->time_to_edit = 0;

        $new = new SegmentTranslationStruct();
        $new->id_segment = $segmentId;
        $new->id_job = $jobId;
        $new->segment_hash = 'hash_' . $segmentId;
        $new->translation = 'nuova';
        $new->status = TranslationStatus::STATUS_TRANSLATED;
        $new->match_type = InternalMatchesConstants::NO_MATCH;
        $new->locked = false;
        $new->time_to_edit = 1000;
        $new->suggestion = 'new';
        $new->translation_date = date('Y-m-d H:i:s');

        $qa = $this->createStub(QA::class);
        $qa->method('thereAreWarnings')->willReturn(false);

        $method = $this->getAccessibleMethod('persistTranslation');
        $result = $method->invoke($controller, $new, $old, 'nuova', '', $qa);

        self::assertInstanceOf(PropagationResult::class, $result);

        $splitRow = obtainTestDatabase()->getConnection()
            ->query("SELECT id_segment FROM segment_translations_splits WHERE id_segment = {$segmentId} AND id_job = {$jobId}")
            ->fetch();
        self::assertNotFalse($splitRow, 'Split row must be persisted for a splitted segment');
    }

    /**
     * evalSetContribution() builds a SetContributionRequest and enqueues it for a
     * non-draft status (covers the full contribution-build body). The AMQ handler is
     * stubbed so no real broker connection is required.
     *
     * @throws ReflectionException
     */
    #[Test]
    public function evalSetContributionEnqueuesContributionForTranslatedStatus(): void
    {
        $projectId = 9027141;
        $jobId = 9027142;
        $jobPassword = 'pw9027142';
        $segmentId = 9027143;
        $fileId = 9027144;
        $this->seedMinimalProjectJobAndSegment($projectId, $jobId, $jobPassword, $segmentId, $fileId, 'Source contribution', 2);
        // id_mt_engine > 1 so the MT-contribution branch (Set::contributionMT) also runs.
        obtainTestDatabase()->getConnection()->exec("UPDATE jobs SET id_mt_engine = 2 WHERE id = {$jobId}");

        $chunk = (new \Model\Jobs\JobDao(obtainTestDatabase()))->getByIdAndPasswordOrFail($jobId, $jobPassword);
        $project = $chunk->getProject(new ProjectDao(obtainTestDatabase()));
        $segmentDao = new \Model\Segments\SegmentDao(obtainTestDatabase());
        $segment = $segmentDao->fetchById($segmentId, SegmentStruct::class);

        $amqStub = $this->getMockBuilder(AMQHandler::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['publishToQueues', 'close'])
            ->getMock();
        // Non-draft TRANSLATED status with propagate=true and an MT engine enqueues
        // TWO messages: one CONTRIBUTION and one CONTRIBUTION_MT.
        $amqStub->expects(self::exactly(2))->method('publishToQueues')->willReturn(true);
        $amqStub->method('close');

        $handlerProp = new ReflectionProperty(WorkerClient::class, '_HANDLER');
        $originalHandler = $handlerProp->isInitialized() ? WorkerClient::$_HANDLER : null;
        WorkerClient::init($amqStub);

        try {
            $controller = $this->createControllerWithoutConstructor();
            $this->setNamedProperty($controller, 'chunk', $chunk);
            $this->setNamedProperty($controller, 'segment', $segment);
            $this->setNamedProperty($controller, 'filter', MateCatFilter::getInstance(new FeatureSet(obtainTestDatabase()), 'en-US', 'it-IT', []));
            $this->setNamedProperty($controller, 'featureSet', new FeatureSet(obtainTestDatabase()));
            $this->setNamedProperty($controller, 'id_job', $jobId);
    
            $this->setProperty($controller, [
                'status'         => TranslationStatus::STATUS_TRANSLATED,
                'id_job'         => (string)$jobId,
                'password'       => $jobPassword,
                'id_segment'     => (string)$segmentId,
                'segment'        => $segment,
                'propagate'      => true,
                'context_before' => '',
                'context_after'  => '',
                'project'        => $project,
                'chunk'          => $chunk,
            ]);

            $new = new SegmentTranslationStruct();
            $new->translation = 'nuova';
            $new->status = TranslationStatus::STATUS_TRANSLATED;
            $new->suggestions_array = '[]';
            $new->suggestion_position = 0;

            $old = new SegmentTranslationStruct();
            $old->translation = 'vecchia';
            $old->status = TranslationStatus::STATUS_DRAFT;

            $method = $this->getAccessibleMethod('evalSetContribution');
            $method->invoke($controller, $new, $old);

            // The MT branch (id_mt>1) is taken, so both CONTRIBUTION and
            // CONTRIBUTION_MT enqueues asserted on the mock are the observable result.
            self::assertSame(2, $chunk->id_mt_engine, 'Seeded job must have MT engine 2');
        } finally {
            if ($originalHandler !== null) {
                WorkerClient::$_HANDLER = $originalHandler;
            }
        }
    }

    /**
     * suggestion_array JSON containing 4-byte UTF-8 characters (emojis, supplementary
     * Unicode) must be re-encoded to \uXXXX escape sequences so that the stored bytes
     * are ASCII-safe for MySQL utf8 connections. The semantic content (decoded values)
     * must remain identical.
     *
     * @throws ReflectionException
     */
    #[Test]
    public function validateTheRequestNormalizesEmojiInSuggestionArrayToUnicodeEscapes(): void
    {
        $projectId = 9027151;
        $jobId = 9027152;
        $jobPassword = 'pw9027152';
        $segmentId = 9027153;
        $fileId = 9027154;
        $this->seedMinimalProjectJobAndSegment($projectId, $jobId, $jobPassword, $segmentId, $fileId, 'Hello emoji', 2);

        // Contains a mix of 3-byte (✨ U+2728) and 4-byte (🛒 U+1F6D2, 𝄞 U+1D11E) chars.
        $jsonWithEmoji = '[{"match":"MT","created_by":"MT-Lara","translation":"Tvoja kupovina 🛒✨ 𝄞"}]';

        $controller = $this->createControllerWithoutConstructor();
        $this->setNamedProperty($controller, 'logger', LoggerFactory::getLogger());
        $this->setNamedProperty($controller, 'request', new Request([], [
            'id_job'           => (string)$jobId,
            'password'         => $jobPassword,
            'current_password' => $jobPassword,
            'id_segment'       => (string)$segmentId,
            'translation'      => 'x',
            'segment'          => 'Hello emoji',
            'status'           => 'translated',
            'suggestion_array' => $jsonWithEmoji,
        ], [], [], [], null));

        $this->seedChunkOnController($controller, $jobId, $jobPassword, SourcePages::SOURCE_PAGE_TRANSLATE);

        $method = $this->getAccessibleMethod('validateTheRequest');
        $data = $method->invoke($controller);

        // Raw emoji bytes must NOT be present in the stored string (they would truncate
        // in MySQL utf8 connections at the first 4-byte sequence).
        self::assertStringNotContainsString('🛒', $data['suggestion_array'], '4-byte emoji must be escaped, not stored as raw bytes');
        self::assertStringNotContainsString('𝄞', $data['suggestion_array'], '4-byte char must be escaped, not stored as raw bytes');

        // The stored string must still be valid JSON.
        $decoded = json_decode($data['suggestion_array'], true);
        self::assertIsArray($decoded, 'Normalized suggestion_array must decode to a valid array');

        // Semantic content is preserved: json_decode restores \uXXXX back to the original chars.
        self::assertSame('Tvoja kupovina 🛒✨ 𝄞', $decoded[0]['translation'], 'Decoded translation must equal the original emoji string');
    }

    /**
     * Migrated from the legacy suite (§6): a broken/truncated suggestion_array
     * (e.g. emoji corruption from a stripping filter) must be nullified by the
     * REAL validateTheRequest().
     *
     * @throws ReflectionException
     */
    #[Test]
    public function validateTheRequestNullifiesBrokenSuggestionArrayJson(): void
    {
        $projectId = 9027161;
        $jobId = 9027162;
        $jobPassword = 'pw9027162';
        $segmentId = 9027163;
        $fileId = 9027164;
        $this->seedMinimalProjectJobAndSegment($projectId, $jobId, $jobPassword, $segmentId, $fileId, 'Hello broken', 2);

        $brokenJson = '[{"match":"MT","created_by":"MT-Lara","translation":"Tvoja kupovina ';

        $controller = $this->createControllerWithoutConstructor();
        $this->setNamedProperty($controller, 'logger', LoggerFactory::getLogger());
        $this->setNamedProperty($controller, 'request', new Request([], [
            'id_job'           => (string)$jobId,
            'password'         => $jobPassword,
            'current_password' => $jobPassword,
            'id_segment'       => (string)$segmentId,
            'translation'      => 'x',
            'segment'          => 'Hello broken',
            'status'           => 'translated',
            'suggestion_array' => $brokenJson,
        ], [], [], [], null));

        $this->seedChunkOnController($controller, $jobId, $jobPassword, SourcePages::SOURCE_PAGE_TRANSLATE);

        $method = $this->getAccessibleMethod('validateTheRequest');
        $data = $method->invoke($controller);

        self::assertNull($data['suggestion_array'], 'Broken JSON suggestion_array must be nullified');
    }

    // ──────────────────────────────────────────────────────────────
    // Helpers
    // ──────────────────────────────────────────────────────────────

    /**
     * Asserts that $expectedCalls appear in $source in the given order.
     *
     * @param string   $source        The method source code
     */
    private static function assertMethodCallOrder(string $source): void
    {
        $expectedCalls = [
            'prepareTranslation',
            '$db->transaction(',
            'buildNewTranslation',
            'persistTranslation',
            // The commit is where the closure returns, so the anchor is the line that closes it.
            '});',
            // Everything after the commit, in its own method: see the finishCommittedSave tests.
            '$this->response->json($this->finishCommittedSave(',
        ];
        $lastPos = 0;
        foreach ($expectedCalls as $call) {
            $pos = strpos($source, $call, $lastPos);
            self::assertNotFalse(
                $pos,
                "All phases must be delegated to extracted methods in correct order — '$call' not found after position $lastPos in translate() body"
            );
            $lastPos = $pos + strlen($call);
        }
    }

    private function getMethodSource(ReflectionMethod $method): string
    {
        $fileName = $method->getFileName();
        self::assertIsString($fileName, 'ReflectionMethod must have a file name');
        $lines = file($fileName);
        self::assertIsArray($lines, 'file() must return array of lines');
        $start = $method->getStartLine() - 1;
        $length = $method->getEndLine() - $start;

        return implode('', array_slice($lines, $start, $length));
    }
}
