<?php

namespace Matecat\Core\Utils\ActiveMQ;

use Matecat\TestHelpers\AbstractTest;
use Model\Users\UserStruct;
use PHPUnit\Framework\Attributes\Test;
use Utils\ActiveMQ\NotificationContext;
use Utils\ActiveMQ\SocketActor;

class NotificationContextTest extends AbstractTest
{
    /**
     * The context crosses the queue as an array and must come back as it left.
     */
    #[Test]
    public function survivesTheTripThroughTheQueue(): void
    {
        $context = new NotificationContext('tab-1', new SocketActor(5, 'Mario Rossi'));

        $back = NotificationContext::fromArray(json_decode((string)json_encode($context->toArray()), true));

        $this->assertSame('tab-1', $back->clientId);
        $this->assertNotNull($back->actor);
        $this->assertSame(5, $back->actor->uid);
        $this->assertSame('Mario Rossi', $back->actor->fullName);
    }

    /**
     * A message enqueued before the context existed carries none.
     */
    #[Test]
    public function readsAMissingContextAsUnknownTabAndUser(): void
    {
        foreach ([null, 'garbage', [], ['client_id' => '', 'actor' => null]] as $data) {
            $context = NotificationContext::fromArray($data);
            $this->assertNull($context->clientId);
            $this->assertNull($context->actor);
        }
    }

    /**
     * Name only: the email of the user must never reach the other tabs on the job.
     */
    #[Test]
    public function anActorCarriesTheNameButNeverTheEmail(): void
    {
        $user = new UserStruct(['uid' => 5, 'first_name' => 'Mario', 'last_name' => 'Rossi', 'email' => 'mario@example.org']);

        $actor = SocketActor::fromUser($user);

        $this->assertNotNull($actor);
        $this->assertSame(['uid' => 5, 'full_name' => 'Mario Rossi'], $actor->toArray());
        $this->assertNull(SocketActor::fromUser(null));
        $this->assertNull(SocketActor::fromUser(new UserStruct()));
    }
}
