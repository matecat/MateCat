<?php

namespace Matecat\TestHelpers;

use Model\DataAccess\IDatabase;
use Utils\ActiveMQ\NotificationContext;
use Utils\ActiveMQ\SegmentsUpdatedNotifier;
use Utils\ActiveMQ\SocketActor;
use Utils\Logger\MatecatLogger;

/**
 * A notifier that records what a producer asked it to send, and reads nothing: the reading and the
 * message are covered by SegmentsUpdatedNotifierTest, a producer test covers what it asks for.
 */
class RecordingSegmentsUpdatedNotifier extends SegmentsUpdatedNotifier
{
    /** @var list<array{id_job: int, action: string, segment_ids: list<int|string>, client_id: ?string, actor: ?SocketActor}> */
    public array $calls = [];

    public function __construct(IDatabase $database, MatecatLogger $logger)
    {
        parent::__construct($database, static function (): void {
        }, $logger);
    }

    public function notify(int $idJob, string $action, array $segmentIds, NotificationContext $context = new NotificationContext()): void
    {
        $this->calls[] = [
            'id_job' => $idJob,
            'action' => $action,
            'segment_ids' => array_values($segmentIds),
            'client_id' => $context->clientId,
            'actor' => $context->actor,
        ];
    }
}
