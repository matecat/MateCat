<?php

namespace Utils\ActiveMQ;

/**
 * The clock a socket token's `room_issued_at` and a room revocation's `revoked_at` are compared on:
 * the PHP host's, to the millisecond. Node compares the two and never reads its own clock, so the
 * hosts' clocks only need to agree with each other.
 */
final class SocketClock
{
    public static function nowMs(): int
    {
        return (int)floor(microtime(true) * 1000);
    }
}
