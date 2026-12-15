<?php

namespace Utils\ActiveMQ;

/**
 * Builds the socket notification sent when a password of a job changes.
 *
 * A socket joins the job room once, at its handshake, after proving a password of the job, and the
 * room is keyed by the job id alone, so a rotation does not move it. On this message the node server
 * tells the room, then disconnects every socket in it: a tab holding a password that still works
 * reconnects and is let back in, one holding the rotated password gets a token without the room.
 */
final class JobRoomRevokedMessage
{
    public const string TYPE = 'job_room_revoked';

    /**
     * @param int $revokedAt milliseconds since the epoch: node refuses the job rooms of a socket token
     *                       issued before it (its `room_issued_at`, on the same clock)
     *
     * @return array{_type: string, data: array{room: string, revoked_at: int, payload: array{id_job: int}}}
     */
    public static function build(int $idJob, int $revokedAt): array
    {
        return [
            '_type' => self::TYPE,
            'data' => [
                'room' => SocketRooms::job($idJob),
                'revoked_at' => $revokedAt,
                'payload' => [
                    'id_job' => $idJob,
                ],
            ],
        ];
    }
}
