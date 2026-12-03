<?php

namespace Utils\ActiveMQ;

use Model\DataAccess\IDatabase;
use RuntimeException;

/**
 * The database clock, to the microsecond. Every socket notification stamps its `as_of` from it, so
 * the values a tab compares all come from one clock.
 */
final class DatabaseClock
{
    /**
     * @throws RuntimeException
     */
    public static function now(IDatabase $database): string
    {
        $stmt = $database->getConnection()->query('SELECT NOW(6)');
        $now = $stmt === false ? false : $stmt->fetchColumn();
        if (!is_string($now)) {
            throw new RuntimeException('Cannot read the database clock');
        }

        return $now;
    }
}
