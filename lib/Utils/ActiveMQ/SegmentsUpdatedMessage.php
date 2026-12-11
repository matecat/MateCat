<?php

namespace Utils\ActiveMQ;

use Model\Jobs\JobStruct;

/**
 * Builds the socket notification that carries the committed state of segments whose status or
 * content just changed, so every tab open on the chunk shows them without a reload.
 *
 * One save sends one segment; an action that writes many sends them in batches. The node server
 * routes it to the room of the job (`data.room`) and forwards only `data.payload`. Every chunk of the
 * job hears it, so the payload carries the chunk's segment range and never its password.
 *
 * Messages are not delivered in order: the node server runs several consumers on one queue. The
 * browser groups batches by `action_id`, and applies a segment only when `as_of` is newer than the
 * state it holds for it.
 */
final class SegmentsUpdatedMessage
{
    public const string TYPE = 'segments_updated';

    // The bulk actions share their names with BulkActionCompletedMessage, which marks them finished.
    public const string ACTION_SET_TRANSLATION = 'set_translation';
    public const string ACTION_PROPAGATION = BulkActionCompletedMessage::ACTION_PROPAGATION;
    public const string ACTION_BULK_STATUS_CHANGE = BulkActionCompletedMessage::ACTION_BULK_STATUS_CHANGE;
    public const string ACTION_COPY_SOURCE_TO_TARGET = BulkActionCompletedMessage::ACTION_COPY_SOURCE_TO_TARGET;
    public const string ACTION_REPLACE_ALL = BulkActionCompletedMessage::ACTION_REPLACE_ALL;
    public const string ACTION_UNDO_REPLACE_ALL = BulkActionCompletedMessage::ACTION_UNDO_REPLACE_ALL;
    public const string ACTION_TM_ANALYSIS = 'tm_analysis';

    /**
     * @param JobStruct $chunk the chunk the segments belong to
     * @param string $action one of the ACTION_* constants
     * @param string $actionId the same for every batch of one action
     * @param int $batchIndex 1-based
     * @param int $batchTotal how many batches the action sends to this chunk
     * @param string|null $origin ClientOrigin of the tab that made the change
     * @param SocketActor|null $actor who made it; null for the system
     * @param string $asOf when the segments were read, as MySQL NOW(6)
     * @param list<array<string, mixed>> $segments the rendered segments
     *
     * @return array{_type: string, data: array{id_job: int, room: string, payload: array<string, mixed>}}
     */
    public static function build(
        JobStruct $chunk,
        string $action,
        string $actionId,
        int $batchIndex,
        int $batchTotal,
        ?string $origin,
        ?SocketActor $actor,
        string $asOf,
        array $segments,
    ): array {
        // A chunk always has its id; the cast only narrows ?int to the documented shape.
        // @infection-ignore CastInt
        return [
            '_type' => self::TYPE,
            'data' => [
                'id_job' => (int)$chunk->id,
                'room' => SocketRooms::job((int)$chunk->id),
                'payload' => [
                    'action' => $action,
                    'action_id' => $actionId,
                    'batch' => ['index' => $batchIndex, 'total' => $batchTotal],
                    'id_job' => (int)$chunk->id,
                    // The chunk of the segments, by its range: every chunk of the job shares the room.
                    'job_first_segment' => $chunk->job_first_segment,
                    'job_last_segment' => $chunk->job_last_segment,
                    'origin' => $origin,
                    'actor' => $actor?->toArray(),
                    'as_of' => $asOf,
                    'segments' => $segments,
                ],
            ],
        ];
    }
}
