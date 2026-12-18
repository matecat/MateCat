<?php

namespace Matecat\Core\Utils\ActiveMQ;

use Closure;
use Matecat\TestHelpers\AbstractTest;
use Model\DataAccess\IDatabase;
use Model\Jobs\JobStruct;
use Model\Segments\SegmentRenderer;
use Model\Segments\SegmentUIStruct;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Utils\ActiveMQ\NotificationContext;
use Utils\ActiveMQ\SegmentsUpdatedMessage;
use Utils\ActiveMQ\SegmentsUpdatedNotifier;
use Utils\ActiveMQ\SocketActor;
use Utils\ActiveMQ\SocketRooms;
use Utils\Logger\MatecatLogger;

/**
 * A notifier whose reads are served from memory: the database read and the renderer are covered by
 * their own tests, this one covers what the notifier does with them.
 */
class InMemorySegmentsUpdatedNotifier extends SegmentsUpdatedNotifier
{
    /** @var list<JobStruct> */
    public array $chunks = [];

    /** @var list<array{0: int, 1: list<int>}> what readCommitted() was asked for: chunk id, segment ids */
    public array $reads = [];

    public ?SegmentRenderer $renderer = null;

    protected function loadChunks(int $idJob): array
    {
        return $this->chunks;
    }

    protected function readCommitted(JobStruct $chunk, array $ids): array
    {
        $this->reads[] = [(int)$chunk->job_first_segment, $ids];

        return [
            '2026-12-03 10:00:00.000001',
            array_map(static fn(int $id): SegmentUIStruct => new SegmentUIStruct([
                'sid' => (string)$id,
                'segment' => 'source',
                'translation' => 'target ' . $id,
                'status' => 'TRANSLATED',
                'locked' => false,
                'warning' => false,
                'version_number' => 3,
                'revision_number' => $id === 7 ? 2 : null,
                'autopropagated_from' => 0,
                'target_chunk_lengths' => ['len' => [0], 'statuses' => ['TRANSLATED']],
            ]), $ids),
        ];
    }

    protected function createRenderer(JobStruct $chunk): SegmentRenderer
    {
        return $this->renderer ?? throw new RuntimeException('no renderer');
    }
}

class SegmentsUpdatedNotifierTest extends AbstractTest
{
    /** @var list<array<string, mixed>> */
    private array $published = [];

    private MatecatLogger $logger;

    private IDatabase $database;

    protected function setUp(): void
    {
        parent::setUp();
        $this->published = [];
        $this->logger = $this->createStub(MatecatLogger::class);
        $database = $this->createStub(IDatabase::class);
        // No transaction open: onCommit() runs the callback at once, as Database does.
        $database->method('onCommit')->willReturnCallback(static fn(callable $callback) => $callback());
        $this->database = $database;
    }

    private function expectOneError(string $fragment): MatecatLogger
    {
        $logger = $this->createMock(MatecatLogger::class);
        $logger->expects($this->once())->method('error')->with($this->stringContains($fragment));

        return $logger;
    }

    private function notifier(?Closure $publish = null): InMemorySegmentsUpdatedNotifier
    {
        $notifier = new InMemorySegmentsUpdatedNotifier(
            $this->database,
            $publish ?? function (array $message): void {
                $this->published[] = $message;
            },
            $this->logger
        );

        $renderer = $this->createStub(SegmentRenderer::class);
        $renderer->method('render')->willReturnArgument(0);
        $notifier->renderer = $renderer;

        $notifier->chunks = [
            new JobStruct(['id' => 42, 'password' => 'first', 'job_first_segment' => 1, 'job_last_segment' => 500]),
            new JobStruct(['id' => 42, 'password' => 'second', 'job_first_segment' => 501, 'job_last_segment' => 1000]),
        ];

        return $notifier;
    }

    #[Test]
    public function publishesTheCommittedStateOfTheSegment(): void
    {
        $this->notifier()->notify(42, SegmentsUpdatedMessage::ACTION_SET_TRANSLATION, [7], new NotificationContext('tab-1', new SocketActor(5, 'Mario Rossi')));

        $this->assertCount(1, $this->published);
        $message = $this->published[0];
        $this->assertSame('segments_updated', $message['_type']);
        $this->assertSame(SocketRooms::job(42), $message['data']['room']);

        $payload = $message['data']['payload'];
        $this->assertSame('set_translation', $payload['action']);
        $this->assertSame([1, 500], [$payload['job_first_segment'], $payload['job_last_segment']]);
        $this->assertArrayNotHasKey('password', $payload);
        $this->assertSame(hash('sha256', 'tab-1'), $payload['origin']);
        $this->assertSame(['uid' => 5, 'full_name' => 'Mario Rossi'], $payload['actor']);
        $this->assertSame('2026-12-03 10:00:00.000001', $payload['as_of']);
        $this->assertSame(['index' => 1, 'total' => 1], $payload['batch']);
        $this->assertSame([[
            'sid' => '7',
            'status' => 'TRANSLATED',
            'translation' => 'target 7',
            'version_number' => 3,
            'revision_number' => 2,
            'locked' => false,
            'warning' => false,
            'autopropagated_from' => 0,
            'target_chunk_lengths' => ['len' => [0], 'statuses' => ['TRANSLATED']],
        ]], $payload['segments']);
    }

    /**
     * A replace all on the whole job and its undo write across chunks. Every chunk shares the job
     * room, so each message names the chunk its segments belong to.
     */
    #[Test]
    public function sendsEachSegmentToTheRoomOfTheChunkThatOwnsIt(): void
    {
        $notifier = $this->notifier();

        $notifier->notify(42, SegmentsUpdatedMessage::ACTION_REPLACE_ALL, [600, 3, 501, 500, 2000]);

        $this->assertSame([[1, [3, 500]], [501, [600, 501]]], $notifier->reads);
        $this->assertSame([SocketRooms::job(42), SocketRooms::job(42)], array_map(static fn(array $m): string => $m['data']['room'], $this->published));
        $this->assertSame(
            [[1, 500], [501, 1000]],
            array_map(static fn(array $m): array => [$m['data']['payload']['job_first_segment'], $m['data']['payload']['job_last_segment']], $this->published)
        );
        $this->assertSame(
            $this->published[0]['data']['payload']['action_id'],
            $this->published[1]['data']['payload']['action_id'],
            'One action keeps one action_id across chunks'
        );
    }

    #[Test]
    public function splitsALargeActionIntoBatchesThatShareOneActionId(): void
    {
        $this->notifier()->notify(42, SegmentsUpdatedMessage::ACTION_COPY_SOURCE_TO_TARGET, range(1, 250));

        $this->assertCount(3, $this->published);
        $payloads = array_column(array_column($this->published, 'data'), 'payload');
        $this->assertSame([100, 100, 50], array_map(static fn(array $p): int => count($p['segments']), $payloads));
        $this->assertSame(
            [['index' => 1, 'total' => 3], ['index' => 2, 'total' => 3], ['index' => 3, 'total' => 3]],
            array_column($payloads, 'batch')
        );
        $this->assertCount(1, array_unique(array_column($payloads, 'action_id')));
    }

    #[Test]
    public function readsEachSegmentOnce(): void
    {
        $notifier = $this->notifier();

        $notifier->notify(42, SegmentsUpdatedMessage::ACTION_BULK_STATUS_CHANGE, ['7', 7, 8]);
        $this->assertSame([[1, [7, 8]]], $notifier->reads);
    }

    /**
     * An action that wrote nothing schedules nothing: not even a callback on the commit.
     */
    #[Test]
    public function skipsAnEmptyActionWithoutSchedulingAnything(): void
    {
        $database = $this->createMock(IDatabase::class);
        $database->expects($this->never())->method('onCommit');
        $this->database = $database;

        $this->notifier()->notify(42, SegmentsUpdatedMessage::ACTION_BULK_STATUS_CHANGE, []);

        $this->assertSame([], $this->published);
    }

    /**
     * Inside a transaction the rows are not committed: the notification waits for the commit, so a
     * rollback never leaves a tab showing a state that never existed.
     */
    #[Test]
    public function waitsForTheCommitBeforeReadingTheRows(): void
    {
        $deferred = [];
        $database = $this->createStub(IDatabase::class);
        $database->method('onCommit')->willReturnCallback(static function (callable $callback) use (&$deferred): void {
            $deferred[] = $callback;
        });
        $this->database = $database;

        $notifier = $this->notifier();
        $notifier->notify(42, SegmentsUpdatedMessage::ACTION_SET_TRANSLATION, [7]);

        $this->assertSame([], $notifier->reads);
        $this->assertSame([], $this->published);

        $deferred[0]();

        $this->assertSame([[1, [7]]], $notifier->reads);
        $this->assertCount(1, $this->published);
    }

    /**
     * The write is committed: a broker failure is logged, never thrown, and the other batches still go.
     */
    #[Test]
    public function aFailedBatchIsLoggedAndTheOthersStillGo(): void
    {
        $calls = 0;
        $this->logger = $this->expectOneError('broker down');
        $notifier = $this->notifier(function (array $message) use (&$calls): void {
            if (++$calls === 1) {
                throw new RuntimeException('broker down');
            }
            $this->published[] = $message;
        });

        $notifier->notify(42, SegmentsUpdatedMessage::ACTION_REPLACE_ALL, range(1, 150));

        $this->assertCount(1, $this->published);
        $this->assertSame(2, $this->published[0]['data']['payload']['batch']['index']);
    }

    #[Test]
    public function aReadFailureIsLoggedNotThrown(): void
    {
        $this->logger = $this->expectOneError('no renderer');
        $notifier = $this->notifier();
        $notifier->renderer = null;

        $notifier->notify(42, SegmentsUpdatedMessage::ACTION_SET_TRANSLATION, [7]);

        $this->assertSame([], $this->published);
    }
}
