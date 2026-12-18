<?php

namespace Matecat\TestHelpers;

use Model\DataAccess\IDatabase;
use Model\Jobs\JobStruct;
use Utils\ActiveMQ\NotificationContext;
use Utils\ActiveMQ\SegmentIssuesUpdatedPublisher;
use Utils\ActiveMQ\SocketActor;
use Utils\Logger\MatecatLogger;

/**
 * A publisher that records what a producer asked it to send: the message itself is covered by
 * SegmentIssuesUpdatedPublisherTest, a producer test covers what it asks for.
 */
class RecordingSegmentIssuesUpdatedPublisher extends SegmentIssuesUpdatedPublisher
{
    /** @var list<array{chunk: JobStruct, action: string, id_segment: int, id_issues: list<int>, client_id: ?string, actor: ?SocketActor, old_id_issue: ?int, issue: ?array<string, mixed>}> */
    public array $calls = [];

    public function __construct(IDatabase $database, MatecatLogger $logger)
    {
        parent::__construct($database, static function (): void {
        }, $logger);
    }

    public function publish(
        JobStruct $chunk,
        string $action,
        int $idSegment,
        array $idIssues,
        NotificationContext $context = new NotificationContext(),
        ?int $oldIdIssue = null,
        ?array $issue = null,
    ): void {
        $this->calls[] = [
            'chunk' => $chunk,
            'action' => $action,
            'id_segment' => $idSegment,
            'id_issues' => $idIssues,
            'client_id' => $context->clientId,
            'actor' => $context->actor,
            'old_id_issue' => $oldIdIssue,
            'issue' => $issue,
        ];
    }
}
