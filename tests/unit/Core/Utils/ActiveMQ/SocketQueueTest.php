<?php

namespace Matecat\Core\Utils\ActiveMQ;

use Matecat\TestHelpers\AbstractTest;
use Matecat\TestHelpers\RecordingStatefulStomp;
use PHPUnit\Framework\Attributes\Test;
use Utils\ActiveMQ\SocketQueue;
use Utils\Registry\AppConfig;

class SocketQueueTest extends AbstractTest
{
    /**
     * A notification is a live update: the broker must not keep it for a consumer that comes back
     * later and would replay a stale state.
     */
    #[Test]
    public function publishesTheMessageAsNonPersistentJsonOnTheSocketQueue(): void
    {
        [$handler, $stomp] = RecordingStatefulStomp::handler();

        SocketQueue::publish($handler, ['_type' => 'segments_updated', 'data' => ['id_job' => 42]]);

        $this->assertCount(1, $stomp->sentMessages);
        [$destination, $message] = $stomp->sentMessages[0];
        $this->assertSame(AppConfig::$SOCKET_NOTIFICATIONS_QUEUE_NAME, $destination);
        $this->assertSame('{"_type":"segments_updated","data":{"id_job":42}}', $message->getBody());
        $this->assertSame('false', $message->getHeaders()['persistent']);
    }
}
