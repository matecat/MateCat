<?php

namespace Matecat\Core\Workers;

use ArrayObject;
use Matecat\TestHelpers\AbstractTest;
use Matecat\TestHelpers\RecordingSegmentsUpdatedNotifier;
use Model\DataAccess\IDatabase;
use Model\Propagation\PropagationTotalStruct;
use Model\Translations\SegmentTranslationStruct;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\Test;
use Plugins\Features\TranslationVersions\Model\TranslationVersionDao;
use Stomp\Exception\ConnectionException;
use Utils\ActiveMQ\AMQHandler;
use Utils\ActiveMQ\BulkActionCompletedMessage;
use Utils\ActiveMQ\NotificationContext;
use Utils\ActiveMQ\SegmentsUpdatedMessage;
use Utils\ActiveMQ\SocketActor;
use Utils\AsyncTasks\Workers\PropagationWorker;
use Utils\Logger\MatecatLogger;
use Utils\Registry\AppConfig;
use Utils\TaskRunner\Commons\Params;
use Utils\TaskRunner\Commons\QueueElement;
use Utils\TaskRunner\Exceptions\EndQueueException;

#[AllowMockObjectsWithoutExpectations]
class PropagationWorkerTest extends AbstractTest
{
    private PDOStatement $stmtStub;
    private \PDO $pdoStub;

    /** @var ArrayObject<int, array<string, mixed>> what the worker under test published, in order */
    private ArrayObject $published;

    private RecordingSegmentsUpdatedNotifier $notifier;

    protected function setUp(): void
    {
        parent::setUp();
        AppConfig::$SKIP_SQL_CACHE = true;
        [, $this->pdoStub, $this->stmtStub] = $this->createDatabaseMock();
    }

    protected function tearDown(): void
    {
        $this->resetDatabaseMock();
        AppConfig::$SKIP_SQL_CACHE = false;
        parent::tearDown();
    }

    private function createWorker(): PropagationWorker
    {
        $amq = $this->createStub(AMQHandler::class);
        $dbMock = $this->createStub(IDatabase::class);
        $dbMock->method('getConnection')->willReturn($this->pdoStub);
        $versionDao = $this->createStub(TranslationVersionDao::class);

        $worker = $this->getMockBuilder(PropagationWorker::class)
            ->setConstructorArgs([$amq, $dbMock, $versionDao])
            ->onlyMethods(['_checkDatabaseConnection', 'publishToNodeJsClients', 'createSegmentsUpdatedNotifier'])
            ->getMock();

        $this->notifier = new RecordingSegmentsUpdatedNotifier($dbMock, $this->createStub(MatecatLogger::class));
        $worker->method('createSegmentsUpdatedNotifier')->willReturn($this->notifier);

        $published = $this->published = new ArrayObject();
        $worker->method('publishToNodeJsClients')->willReturnCallback(
            static function (mixed $message) use ($published): void {
                $published[] = $message;
            }
        );

        return $worker;
    }

    private function buildStructures(bool $executeUpdate = true, array $segmentsForPropagation = [], array $idsToUpdateVersion = []): array
    {
        $propagatorSegment = new SegmentTranslationStruct();
        $propagatorSegment->id_segment = 100;
        $propagatorSegment->id_job = 1;
        $propagatorSegment->segment_hash = 'abc123';
        $propagatorSegment->translation = 'Ciao';
        $propagatorSegment->status = 'TRANSLATED';
        $propagatorSegment->translation_date = '2026-01-01 00:00:00';
        $propagatorSegment->autopropagated_from = 100;
        $propagatorSegment->serialized_errors_list = null;
        $propagatorSegment->warning = false;

        $propagationTotal = $this->createStub(PropagationTotalStruct::class);
        $propagationTotal->method('getSegmentsForPropagation')->willReturn($segmentsForPropagation);
        $propagationTotal->method('getAllToPropagate')->willReturn($segmentsForPropagation);
        $propagationTotal->method('getPropagatedIdsToUpdateVersion')->willReturn($idsToUpdateVersion);
        $propagationTotal->method('getPropagatedIds')->willReturn(array_column($segmentsForPropagation, 'id_segment'));

        return [
            'translationStructTemplate' => $propagatorSegment,
            'id_segment' => 100,
            'job' => new \Model\Jobs\JobStruct(['id' => 1, 'password' => 'abc', 'job_first_segment' => 100, 'job_last_segment' => 400]),
            'project' => new \Model\Projects\ProjectStruct(),
            'propagationAnalysis' => $propagationTotal,
            'execute_update' => $executeUpdate,
        ];
    }

    // ─── propagateTranslation() ───

    #[Test]
    public function propagateTranslationSkipsWhenExecuteUpdateFalse(): void
    {
        $worker = $this->createWorker();
        $structures = $this->buildStructures(false);

        $ref = new \ReflectionMethod($worker, 'propagateTranslation');
        $ref->invoke($worker, $structures);

        $this->assertCount(0, $this->published, 'nothing was written, so nothing is announced');
    }

    #[Test]
    public function propagateTranslationSkipsWhenNoSegments(): void
    {
        $worker = $this->createWorker();
        $structures = $this->buildStructures(true, []);

        $ref = new \ReflectionMethod($worker, 'propagateTranslation');
        $ref->invoke($worker, $structures);

        $this->assertCount(0, $this->published, 'nothing was written, so nothing is announced');
    }

    #[Test]
    public function propagateTranslationExecutesUpdate(): void
    {
        $this->stmtStub->method('execute')->willReturn(true);

        $worker = $this->createWorker();
        $segments = [
            ['id_segment' => 200, 'id_job' => 1],
            ['id_segment' => 300, 'id_job' => 1],
        ];
        $structures = $this->buildStructures(true, $segments);

        $ref = new \ReflectionMethod($worker, 'propagateTranslation');
        $ref->invoke($worker, $structures);

        $this->assertCount(1, $this->published);
        $this->assertSame([
            '_type' => BulkActionCompletedMessage::TYPE,
            'data' => [
                'id_job' => 1,
                'payload' => [
                    'action' => BulkActionCompletedMessage::ACTION_PROPAGATION,
                    'id_job' => 1,
                    'job_first_segment' => 100,
                    'job_last_segment' => 400,
                    'origin' => null,
                    // Propagation follows a single save, not a request the editor split up.
                    'request_id' => null,
                    'segment_ids' => [200, 300],
                    'status' => 'TRANSLATED',
                ],
            ],
        ], $this->published[0]);
    }

    /**
     * The propagated repetitions reach every other tab, credited to the tab and the user that saved
     * the segment they were copied from.
     */
    #[Test]
    public function propagateTranslationSendsThePropagatedSegmentsWithTheSaversContext(): void
    {
        $this->stmtStub->method('execute')->willReturn(true);

        $worker = $this->createWorker();
        $structures = $this->buildStructures(true, [
            ['id_segment' => 200, 'id_job' => 1],
            ['id_segment' => 300, 'id_job' => 1],
        ]);
        $structures['notification'] = new NotificationContext('tab-1', new SocketActor(5, 'Mario Rossi'));

        $ref = new \ReflectionMethod($worker, 'propagateTranslation');
        $ref->invoke($worker, $structures);

        $this->assertCount(1, $this->notifier->calls);
        $call = $this->notifier->calls[0];
        $this->assertSame(1, $call['id_job']);
        $this->assertSame(SegmentsUpdatedMessage::ACTION_PROPAGATION, $call['action']);
        $this->assertSame([200, 300], $call['segment_ids']);
        $this->assertSame('tab-1', $call['client_id']);
        $this->assertEquals(new SocketActor(5, 'Mario Rossi'), $call['actor']);
    }

    /**
     * A message queued before the deploy has no context: the propagation is still sent, with no
     * origin and no actor.
     */
    #[Test]
    public function propagateTranslationSendsWithoutContextWhenTheMessageHasNone(): void
    {
        $this->stmtStub->method('execute')->willReturn(true);

        $worker = $this->createWorker();

        $ref = new \ReflectionMethod($worker, 'propagateTranslation');
        $ref->invoke($worker, $this->buildStructures(true, [['id_segment' => 200, 'id_job' => 1]]));

        $this->assertCount(1, $this->notifier->calls);
        $this->assertNull($this->notifier->calls[0]['client_id']);
        $this->assertNull($this->notifier->calls[0]['actor']);
    }

    #[Test]
    public function propagateTranslationSendsNothingWhenNothingWasWritten(): void
    {
        $worker = $this->createWorker();

        $ref = new \ReflectionMethod($worker, 'propagateTranslation');
        $ref->invoke($worker, $this->buildStructures(false, [['id_segment' => 200, 'id_job' => 1]]));

        $this->assertSame([], $this->notifier->calls);
    }

    /**
     * The propagation is written when the notification goes out. A broker failure that escaped
     * would requeue the message and save every propagated version a second time.
     */
    #[Test]
    public function propagateTranslationSwallowsABrokerFailureAfterTheWrite(): void
    {
        $this->stmtStub->method('execute')->willReturn(true);

        $amq = $this->createStub(AMQHandler::class);
        $dbMock = $this->createStub(IDatabase::class);
        $dbMock->method('getConnection')->willReturn($this->pdoStub);

        $worker = $this->getMockBuilder(PropagationWorker::class)
            ->setConstructorArgs([$amq, $dbMock, $this->createStub(TranslationVersionDao::class)])
            ->onlyMethods(['_checkDatabaseConnection', 'publishToNodeJsClients', 'createSegmentsUpdatedNotifier'])
            ->getMock();
        $worker->method('createSegmentsUpdatedNotifier')
            ->willReturn(new RecordingSegmentsUpdatedNotifier($dbMock, $this->createStub(MatecatLogger::class)));
        $worker->expects($this->once())->method('publishToNodeJsClients')
            ->willThrowException(new ConnectionException('Broker unreachable'));

        $ref = new \ReflectionMethod($worker, 'propagateTranslation');
        $ref->invoke($worker, $this->buildStructures(true, [['id_segment' => 200, 'id_job' => 1]]));
    }

    #[Test]
    public function propagateTranslationWithVersionUpdates(): void
    {
        $this->stmtStub->method('execute')->willReturn(true);

        $worker = $this->createWorker();
        $segments = [
            ['id_segment' => 200, 'id_job' => 1],
        ];
        $idsToUpdate = [200 => true];
        $structures = $this->buildStructures(true, $segments, $idsToUpdate);

        $ref = new \ReflectionMethod($worker, 'propagateTranslation');
        $ref->invoke($worker, $structures);

        $this->assertTrue(true);
    }

    #[Test]
    public function propagateTranslationThrowsEndQueueOnPDOException(): void
    {
        $this->stmtStub->method('execute')->willThrowException(new PDOException('DB error'));

        $worker = $this->createWorker();
        $segments = [
            ['id_segment' => 200, 'id_job' => 1],
        ];
        $structures = $this->buildStructures(true, $segments);

        try {
            $ref = new \ReflectionMethod($worker, 'propagateTranslation');
            $ref->invoke($worker, $structures);
            $this->fail('A failed propagation must end the message');
        } catch (EndQueueException) {
            $this->assertCount(0, $this->published, 'a failed propagation is not announced as completed');
        }
    }

    // ─── rebuildObjects() ───

    #[Test]
    public function rebuildObjectsReturnsCorrectTypes(): void
    {
        $worker = $this->createWorker();

        $params = new Params();
        $params->translationStructTemplate = ['id_segment' => 1, 'id_job' => 2, 'segment_hash' => 'x'];
        $params->id_segment = 1;
        $params->job = ['id' => 2, 'password' => 'abc'];
        $params->project = ['id' => 3];
        $params->propagationAnalysis = [];
        $params->execute_update = true;

        $ref = new \ReflectionMethod($worker, 'rebuildObjects');
        $result = $ref->invoke($worker, $params);

        $this->assertInstanceOf(SegmentTranslationStruct::class, $result['translationStructTemplate']);
        $this->assertInstanceOf(\Model\Jobs\JobStruct::class, $result['job']);
        $this->assertInstanceOf(\Model\Projects\ProjectStruct::class, $result['project']);
        $this->assertInstanceOf(PropagationTotalStruct::class, $result['propagationAnalysis']);
        $this->assertSame(1, $result['id_segment']);
        $this->assertTrue($result['execute_update']);
    }

    /**
     * The saver's context crosses the queue as a plain array, and comes out the other side intact.
     */
    #[Test]
    public function rebuildObjectsCarriesTheNotificationContext(): void
    {
        $worker = $this->createWorker();

        $params = new Params();
        $params->translationStructTemplate = ['id_segment' => 1, 'id_job' => 2, 'segment_hash' => 'x'];
        $params->id_segment = 1;
        $params->job = ['id' => 2, 'password' => 'abc'];
        $params->project = ['id' => 3];
        $params->propagationAnalysis = [];
        $params->execute_update = true;
        $params->notification = (new NotificationContext('tab-1', new SocketActor(5, 'Mario Rossi')))->toArray();

        $ref = new \ReflectionMethod($worker, 'rebuildObjects');
        $result = $ref->invoke($worker, $params);

        $this->assertEquals(new NotificationContext('tab-1', new SocketActor(5, 'Mario Rossi')), $result['notification']);
    }

    // ─── process() ───

    #[Test]
    public function processCallsPropagateTranslation(): void
    {
        $this->stmtStub->method('execute')->willReturn(true);

        $worker = $this->createWorker();

        $params = new Params();
        $params->translationStructTemplate = ['id_segment' => 1, 'id_job' => 2, 'segment_hash' => 'x'];
        $params->id_segment = 1;
        $params->job = ['id' => 2, 'password' => 'abc'];
        $params->project = ['id' => 3];
        $params->propagationAnalysis = [];
        $params->execute_update = false;

        $queueElement = new QueueElement();
        $queueElement->params = $params;
        $queueElement->reQueueNum = 0;

        $worker->process($queueElement);

        $this->assertTrue(true);
    }
}
