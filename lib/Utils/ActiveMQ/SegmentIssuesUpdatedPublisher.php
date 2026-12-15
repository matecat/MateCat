<?php

namespace Utils\ActiveMQ;

use Closure;
use Model\DataAccess\IDatabase;
use Model\Jobs\JobStruct;
use PDOException;
use Throwable;
use Utils\Logger\MatecatLogger;
use Utils\Tools\Utils;

/**
 * Sends segment_issues_updated messages. A failure is logged, never thrown: the issue is saved, and
 * a tab that misses the message reads it on reload.
 */
class SegmentIssuesUpdatedPublisher
{
    /**
     * @param Closure(array<string, mixed>): void $publish sends one message to the socket queue
     */
    public function __construct(
        private readonly IDatabase $database,
        private readonly Closure $publish,
        private readonly MatecatLogger $logger,
    ) {
    }

    /**
     * One message per issue, all sharing one action_id. Inside a transaction it waits for the
     * commit and is dropped on rollback, so callers never schedule it themselves.
     *
     * @param list<int> $idIssues
     * @param NotificationContext $context the tab and the user that made the change
     * @param array<string, mixed>|null $issue the rendered issue, for a single add, update or comment
     */
    public function publish(
        JobStruct $chunk,
        string $action,
        int $idSegment,
        array $idIssues,
        NotificationContext $context = new NotificationContext(),
        ?int $oldIdIssue = null,
        ?array $issue = null,
    ): void {
        if ($idIssues === []) {
            return;
        }

        try {
            $this->database->onCommit(fn() => $this->send($chunk, $action, $idSegment, $idIssues, $context, $oldIdIssue, $issue));
        } catch (PDOException $e) {
            $this->logger->error('Failed to schedule the segment issues update: ' . $e->getMessage(), ['action' => $action, 'id_job' => $chunk->id]);
        }
    }

    /**
     * @param list<int> $idIssues
     * @param array<string, mixed>|null $issue
     */
    private function send(
        JobStruct $chunk,
        string $action,
        int $idSegment,
        array $idIssues,
        NotificationContext $context,
        ?int $oldIdIssue,
        ?array $issue,
    ): void {
        try {
            // Inside a transaction, as SegmentsUpdatedNotifier reads it: only a transaction is sent to
            // the primary, so every as_of a tab compares comes from the same clock, not a replica's.
            $asOf = $this->database->transaction(fn(): string => DatabaseClock::now($this->database));
            $actionId = Utils::uuid4();
            $origin = ClientOrigin::fromClientId($context->clientId);

            foreach ($idIssues as $idIssue) {
                ($this->publish)(SegmentIssuesUpdatedMessage::build(
                    $chunk,
                    $action,
                    $actionId,
                    $origin,
                    $context->actor,
                    $asOf,
                    $idSegment,
                    $idIssue,
                    $oldIdIssue,
                    $issue,
                ));
            }
        } catch (Throwable $e) {
            $this->logger->error('Failed to publish the segment issues update: ' . $e->getMessage(), ['action' => $action, 'id_job' => $chunk->id, 'id_segment' => $idSegment]);
        }
    }
}
