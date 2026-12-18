<?php

namespace Matecat\Core\Utils\ActiveMQ;

use Matecat\TestHelpers\AbstractTest;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Utils\ActiveMQ\JobRoomRevokedMessage;
use Utils\ActiveMQ\JobRoomRevoker;
use Utils\Logger\MatecatLogger;

class JobRoomRevokerTest extends AbstractTest
{
    #[Test]
    public function publishesTheRevocationOfTheJobRoom(): void
    {
        $published = [];
        $revoker = new JobRoomRevoker(function (array $message) use (&$published): void {
            $published[] = $message;
        }, $this->createStub(MatecatLogger::class));

        $before = (int)floor(microtime(true) * 1000);
        $revoker->revoke(42);
        $after = (int)floor(microtime(true) * 1000);

        $this->assertCount(1, $published);
        // Stamped when it is published, to the millisecond: node compares it with the tokens' room_issued_at.
        $revokedAt = $published[0]['data']['revoked_at'];
        $this->assertGreaterThanOrEqual($before, $revokedAt);
        $this->assertLessThanOrEqual($after, $revokedAt);
        $this->assertSame([JobRoomRevokedMessage::build(42, $revokedAt)], $published);
    }

    /**
     * The rotation is committed when it runs: a broker failure is logged, never thrown, so the sweep
     * around it still completes.
     */
    #[Test]
    public function logsABrokerFailureInsteadOfThrowing(): void
    {
        $logger = $this->createMock(MatecatLogger::class);
        $logger->expects($this->once())
            ->method('error')
            ->with('Failed to revoke the socket job room after a password change: broker down', ['id_job' => 42]);

        $revoker = new JobRoomRevoker(static function (): void {
            throw new RuntimeException('broker down');
        }, $logger);

        $revoker->revoke(42);
    }
}
