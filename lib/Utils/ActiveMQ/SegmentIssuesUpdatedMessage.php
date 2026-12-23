<?php

namespace Utils\ActiveMQ;

use Model\Jobs\JobStruct;

/**
 * Builds the socket notification sent when an issue of a segment is added, edited, deleted or
 * commented, so every tab open on the chunk shows the segment's issues without a reload.
 *
 * Routed like segments_updated, to the room of the job (`data.room`); the segment range tells the
 * tabs of the other chunks to ignore it.
 */
final class SegmentIssuesUpdatedMessage
{
    public const string TYPE = 'segment_issues_updated';

    public const string ACTION_ADD = 'add';
    /** An edit replaces the issue with a new one: `id_issue` is the new id, `old_id_issue` the one it replaced. */
    public const string ACTION_UPDATE = 'update';
    public const string ACTION_DELETE = 'delete';
    public const string ACTION_COMMENT = 'comment';
    /** A status change that discards the revision deleted the issue, without anyone deleting it by hand. */
    public const string ACTION_DELETED_BY_STATUS = 'deleted_by_status';

    /**
     * @param JobStruct $chunk the chunk the segment belongs to
     * @param string $action one of the ACTION_* constants
     * @param array<string, mixed>|null $issue the issue as GET /translation-issues renders it; null when deleted
     *
     * @return array{_type: string, data: array{id_job: int, room: string, payload: array<string, mixed>}}
     */
    public static function build(
        JobStruct $chunk,
        string $action,
        string $actionId,
        ?string $origin,
        ?SocketActor $actor,
        string $asOf,
        int $idSegment,
        int $idIssue,
        ?int $oldIdIssue = null,
        ?array $issue = null,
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
                    'id_job' => (int)$chunk->id,
                    // The chunk of the segments, by its range: every chunk of the job shares the room.
                    'job_first_segment' => $chunk->job_first_segment,
                    'job_last_segment' => $chunk->job_last_segment,
                    'origin' => $origin,
                    'actor' => $actor?->toArray(),
                    'as_of' => $asOf,
                    // A string, like `sid` in segments_updated: the editor keys split segments as "<sid>-<n>".
                    'id_segment' => (string)$idSegment,
                    'id_issue' => $idIssue,
                    'old_id_issue' => $oldIdIssue,
                    'issue' => $issue,
                ],
            ],
        ];
    }
}
