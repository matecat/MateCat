<?php

namespace Utils\ActiveMQ;

use Closure;
use Throwable;
use Utils\Logger\LoggerFactory;
use Utils\Logger\MatecatLogger;

/**
 * Drops every socket from a job's room once a password of the job has been rotated (see
 * JobRoomRevokedMessage). JobCredentialCacheInvalidator calls it at the end of each sweep, so every
 * path that rotates a job password revokes the room: the change-password endpoint, outsourcing and
 * the merge.
 *
 * The rotation is committed by the time it runs, so it never throws: a broker failure is logged, and
 * a tab on the old link keeps the room until it reconnects.
 */
final readonly class JobRoomRevoker
{
    /**
     * @param Closure(array<string, mixed>): void $publish puts a message on the socket queue
     */
    public function __construct(
        private Closure $publish,
        private MatecatLogger $logger,
    ) {
    }

    /**
     * The revoker the application uses: one message on the socket queue, through the shared broker
     * connection.
     */
    public static function onSocketQueue(): self
    {
        return new self(
            static fn(array $message) => SocketQueue::publish(new AMQHandler(), $message),
            LoggerFactory::getLogger('socket_notifications'),
        );
    }

    public function revoke(int $idJob): void
    {
        try {
            // Taken after the evictions, so a token minted on the rotated password, even from a read
            // cached before them, was issued before it.
            ($this->publish)(JobRoomRevokedMessage::build($idJob, SocketClock::nowMs()));
        } catch (Throwable $e) {
            $this->logger->error('Failed to revoke the socket job room after a password change: ' . $e->getMessage(), ['id_job' => $idJob]);
        }
    }
}
