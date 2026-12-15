<?php

namespace Matecat\Core\Utils\ActiveMQ;

use Matecat\TestHelpers\AbstractTest;
use Model\DataAccess\IDatabase;
use Model\Jobs\JobStruct;
use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Utils\ActiveMQ\NotificationContext;
use Utils\ActiveMQ\SegmentIssuesUpdatedMessage;
use Utils\ActiveMQ\SegmentIssuesUpdatedPublisher;
use Utils\ActiveMQ\SocketActor;
use Utils\ActiveMQ\SocketRooms;
use Utils\Logger\MatecatLogger;

class SegmentIssuesUpdatedPublisherTest extends AbstractTest
{
    /** @var list<bool> for each clock read, whether a transaction was open */
    private array $clockReadsInTransaction = [];

    private function database(): IDatabase
    {
        $inTransaction = false;
        $stmt = $this->createStub(PDOStatement::class);
        $stmt->method('fetchColumn')->willReturnCallback(function () use (&$inTransaction): string {
            $this->clockReadsInTransaction[] = $inTransaction;

            return '2026-12-03 10:00:00.000002';
        });
        $pdo = $this->createStub(PDO::class);
        $pdo->method('query')->willReturn($stmt);
        $database = $this->createStub(IDatabase::class);
        $database->method('getConnection')->willReturn($pdo);
        $database->method('transaction')->willReturnCallback(static function (callable $work) use (&$inTransaction): mixed {
            $inTransaction = true;
            try {
                return $work();
            } finally {
                $inTransaction = false;
            }
        });
        // No transaction open: onCommit() runs the callback at once, as Database does.
        $database->method('onCommit')->willReturnCallback(static fn(callable $callback) => $callback());

        return $database;
    }

    private function chunk(): JobStruct
    {
        return new JobStruct(['id' => 42, 'password' => 'chunkpw', 'job_first_segment' => 1000, 'job_last_segment' => 1999]);
    }

    /**
     * A status change can delete several issues of a segment at once: one message each, under one
     * action_id, stamped with the database clock.
     */
    #[Test]
    public function sendsOneMessagePerIssueUnderOneActionId(): void
    {
        $published = [];
        $publisher = new SegmentIssuesUpdatedPublisher(
            $this->database(),
            function (array $message) use (&$published): void {
                $published[] = $message;
            },
            $this->createStub(MatecatLogger::class)
        );

        $publisher->publish($this->chunk(), SegmentIssuesUpdatedMessage::ACTION_DELETED_BY_STATUS, 1001, [7, 8], new NotificationContext('tab-1', new SocketActor(5, 'Mario Rossi')));

        $this->assertCount(2, $published);
        $payloads = array_column(array_column($published, 'data'), 'payload');
        $this->assertSame([7, 8], array_column($payloads, 'id_issue'));
        $this->assertCount(1, array_unique(array_column($payloads, 'action_id')));
        $this->assertSame('2026-12-03 10:00:00.000002', $payloads[0]['as_of']);
        // Read once, on the primary: only a transaction is routed there.
        $this->assertSame([true], $this->clockReadsInTransaction);
        $this->assertSame(hash('sha256', 'tab-1'), $payloads[0]['origin']);
        $this->assertSame(SocketRooms::job(42), $published[0]['data']['room']);
        $this->assertSame(42, $published[0]['data']['id_job']);
    }

    /**
     * The deleting write owns the transaction; the tabs hear about it only once it commits.
     */
    #[Test]
    public function waitsForTheCommitOfTheWriteItReportsOn(): void
    {
        $deferred = [];
        $database = $this->createStub(IDatabase::class);
        $database->method('onCommit')->willReturnCallback(static function (callable $callback) use (&$deferred): void {
            $deferred[] = $callback;
        });

        $published = [];
        (new SegmentIssuesUpdatedPublisher(
            $database,
            function (array $message) use (&$published): void {
                $published[] = $message;
            },
            $this->createStub(MatecatLogger::class)
        ))->publish($this->chunk(), SegmentIssuesUpdatedMessage::ACTION_DELETE, 1001, [7]);

        $this->assertSame([], $published);
        $this->assertCount(1, $deferred);
    }

    #[Test]
    public function aBrokerFailureIsLoggedNotThrown(): void
    {
        $logger = $this->createMock(MatecatLogger::class);
        $logger->expects($this->once())->method('error');

        (new SegmentIssuesUpdatedPublisher(
            $this->database(),
            static function (): void {
                throw new RuntimeException('broker down');
            },
            $logger
        ))->publish($this->chunk(), SegmentIssuesUpdatedMessage::ACTION_ADD, 1001, [7]);
    }

    #[Test]
    public function sendsNothingWithoutIssues(): void
    {
        $database = $this->createMock(IDatabase::class);
        $database->expects($this->never())->method('onCommit');

        $published = [];
        (new SegmentIssuesUpdatedPublisher(
            $database,
            function (array $message) use (&$published): void {
                $published[] = $message;
            },
            $this->createStub(MatecatLogger::class)
        ))->publish($this->chunk(), SegmentIssuesUpdatedMessage::ACTION_DELETED_BY_STATUS, 1001, []);

        $this->assertSame([], $published);
    }
}
