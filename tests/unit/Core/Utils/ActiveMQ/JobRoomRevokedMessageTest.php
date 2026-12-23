<?php

namespace Matecat\Core\Utils\ActiveMQ;

use Matecat\TestHelpers\AbstractTest;
use PHPUnit\Framework\Attributes\Test;
use Utils\ActiveMQ\JobRoomRevokedMessage;
use Utils\ActiveMQ\SocketRooms;

class JobRoomRevokedMessageTest extends AbstractTest
{
    /**
     * The node server reads the room from `data.room` and accepts only the hashed job room: the
     * message names no password, old or new.
     */
    #[Test]
    public function namesTheHashedRoomOfTheJob(): void
    {
        $this->assertSame([
            '_type' => 'job_room_revoked',
            'data' => [
                'room' => SocketRooms::job(42),
                'revoked_at' => 1765800000123,
                'payload' => ['id_job' => 42],
            ],
        ], JobRoomRevokedMessage::build(42, 1765800000123));
    }
}
