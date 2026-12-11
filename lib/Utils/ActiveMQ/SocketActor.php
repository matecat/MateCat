<?php

namespace Utils\ActiveMQ;

use Model\Users\UserStruct;

/**
 * The user who made a change, as a live notification names them to every tab on the job, so the
 * editor can tell "someone else changed this" from "I changed this in another tab".
 *
 * Name only, never the email. A null actor means the system made the change (TM analysis).
 */
final readonly class SocketActor
{
    public function __construct(
        public int $uid,
        public string $fullName,
    ) {
    }

    public static function fromUser(?UserStruct $user): ?self
    {
        if ($user === null || empty($user->uid)) {
            return null;
        }

        // The uid is checked non-empty above; the cast only narrows ?int.
        // @infection-ignore CastInt
        return new self((int)$user->uid, $user->fullName());
    }

    /**
     * @return array{uid: int, full_name: string}
     */
    public function toArray(): array
    {
        return ['uid' => $this->uid, 'full_name' => $this->fullName];
    }
}
