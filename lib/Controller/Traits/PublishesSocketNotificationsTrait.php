<?php

namespace Controller\Traits;

use Model\Jobs\JobStruct;
use Stomp\Exception\ConnectionException;
use JsonException;
use Throwable;
use Utils\ActiveMQ\AMQHandler;
use Utils\ActiveMQ\BulkActionCompletedMessage;
use Utils\ActiveMQ\NotificationContext;
use Utils\ActiveMQ\SegmentIssuesUpdatedPublisher;
use Utils\ActiveMQ\SegmentsUpdatedNotifier;
use Utils\ActiveMQ\SocketActor;
use Utils\ActiveMQ\SocketQueue;

/**
 * Lets a controller that writes segments of a job tell every tab open on that job:
 *
 * - publishSegmentsUpdated(): the committed state of the segments it wrote (SegmentsUpdatedNotifier);
 * - publishBulkActionCompleted(): that an action writing many segments has finished
 *   (BulkActionCompletedMessage);
 * - publishBulkWrite(): both, for a bulk action;
 * - publishSegmentIssuesUpdated(): that an issue of a segment changed (SegmentIssuesUpdatedMessage).
 *
 * None of them throws: the write is saved, and a tab that misses a message reads the right state on
 * its next load.
 */
trait PublishesSocketNotificationsTrait
{
    private ?AMQHandler $socketQueueHandler = null;

    /**
     * The segments are already saved when this runs, so a broker failure must not fail the request.
     *
     * @param array<int|string> $segmentIds
     */
    private function publishBulkActionCompleted(JobStruct $chunk, string $action, array $segmentIds, ?string $status = null): void
    {
        $message = BulkActionCompletedMessage::build(
            $chunk,
            $action,
            $segmentIds,
            $status,
            $this->requestClientId(),
        );

        try {
            $this->publishToSocketQueue($message);
        } catch (Throwable $e) {
            $this->logger->error('Failed to publish the bulk action completion to the socket queue: ' . $e->getMessage(), ['action' => $action, 'id_job' => $chunk->id]);
        }
    }

    /**
     * Sends the committed state of the segments to every tab on their chunks.
     *
     * @param JobStruct $chunk the chunk the request was made on; the segments may span its job
     * @param string $action one of the SegmentsUpdatedMessage::ACTION_* constants
     * @param array<int|string> $segmentIds the segments the request wrote
     */
    private function publishSegmentsUpdated(JobStruct $chunk, string $action, array $segmentIds): void
    {
        // A chunk resolved from the request always has its id; the cast only narrows ?int.
        // @infection-ignore CastInt
        $this->createSegmentsUpdatedNotifier()->notify((int)$chunk->id, $action, $segmentIds, $this->requestNotificationContext());
    }

    /**
     * A bulk action sends its segments, then marks itself finished. The action names are shared by
     * both messages.
     *
     * @param array<int|string> $segmentIds
     */
    private function publishBulkWrite(JobStruct $chunk, string $action, array $segmentIds): void
    {
        $this->publishSegmentsUpdated($chunk, $action, $segmentIds);
        $this->publishBulkActionCompleted($chunk, $action, $segmentIds);
    }

    /**
     * Test seam: a Testable subclass returns a notifier that records the calls. The tests that
     * override it never run this body, so they cannot see it turn private.
     *
     * @infection-ignore ProtectedVisibility
     */
    protected function createSegmentsUpdatedNotifier(): SegmentsUpdatedNotifier
    {
        return new SegmentsUpdatedNotifier($this->getDatabase(), $this->publishToSocketQueue(...), $this->logger);
    }

    /**
     * Sends the issue change to every tab on the chunk.
     *
     * @param JobStruct $chunk the chunk, as resolved by its translate password
     * @param string $action one of the SegmentIssuesUpdatedMessage::ACTION_* constants
     * @param array<string, mixed>|null $issue the rendered issue, null when it was deleted
     */
    private function publishSegmentIssuesUpdated(
        JobStruct $chunk,
        string $action,
        int $idSegment,
        int $idIssue,
        ?int $oldIdIssue = null,
        ?array $issue = null,
    ): void {
        $this->createSegmentIssuesUpdatedPublisher()->publish(
            $chunk,
            $action,
            $idSegment,
            [$idIssue],
            $this->requestNotificationContext(),
            $oldIdIssue,
            $issue,
        );
    }

    /**
     * Test seam: a Testable subclass returns a publisher that records the calls.
     */
    protected function createSegmentIssuesUpdatedPublisher(): SegmentIssuesUpdatedPublisher
    {
        return new SegmentIssuesUpdatedPublisher($this->getDatabase(), $this->publishToSocketQueue(...), $this->logger);
    }

    /**
     * The tab and the logged-in user that made the request.
     */
    private function requestNotificationContext(): NotificationContext
    {
        return new NotificationContext(
            $this->requestClientId(),
            $this->isLoggedIn() ? SocketActor::fromUser($this->getUser()) : null,
        );
    }

    /**
     * The id the editor tab sends with its request, so it can tell its own notifications apart.
     */
    private function requestClientId(): ?string
    {
        $clientId = $this->request->param('client_id');

        return is_string($clientId) && $clientId !== '' ? $clientId : null;
    }

    /**
     * One broker handler per request: each new one pays a STOMP handshake.
     *
     * @param array<string, mixed> $message
     *
     * @throws ConnectionException
     * @throws JsonException
     */
    private function publishToSocketQueue(array $message): void
    {
        SocketQueue::publish($this->socketQueueHandler ??= $this->getQueueHandler(), $message);
    }

    /**
     * Test seam: a Testable subclass injects a queue handler backed by a stubbed transport, so unit
     * tests never open a broker connection.
     *
     * @throws ConnectionException
     */
    protected function getQueueHandler(): AMQHandler
    {
        return new AMQHandler();
    }
}
