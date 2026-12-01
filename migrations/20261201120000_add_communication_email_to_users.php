<?php

use migrations\AbstractMatecatMigration;

/**
 * Adds `users.communication_email` and fills it with the login email for every existing account.
 *
 * The ALTER names no ALGORITHM or LOCK, so the server picks the cheapest method it supports:
 * INSTANT (metadata only) on MySQL 8.0.12+, where the column goes last with no AFTER clause for
 * that reason; an online INPLACE rebuild that keeps reads and writes going on older servers, which
 * reject the word INSTANT outright. Naming either would break one of the two.
 *
 * The backfill walks the primary key in fixed ranges, one autocommitted UPDATE per range, so each
 * statement holds row locks on at most BATCH_SIZE rows, writes a small undo log and replicates as
 * a short event. One UPDATE over the whole table would lock every user row for its duration —
 * logins write to `users` — and lag the replicas by the time it takes. Rows already filled are
 * skipped, so a migration interrupted halfway can simply be run again.
 */
class AddCommunicationEmailToUsers extends AbstractMatecatMigration
{
    private const int BATCH_SIZE = 5000;

    /** Pause between batches, in microseconds, to leave the replicas room to keep up. */
    private const int BATCH_PAUSE_US = 50000;

    public $sql_up = [
        'ALTER TABLE `users` ADD COLUMN `communication_email` VARCHAR(255) DEFAULT NULL;',
    ];

    public $sql_down = [
        'ALTER TABLE `users` DROP COLUMN `communication_email`;',
    ];

    public function up(): void
    {
        parent::up();

        $row = $this->fetchRow('SELECT COALESCE(MAX(`uid`), 0) AS max_uid FROM `users`');
        $maxUid = (int)($row['max_uid'] ?? 0);

        for ($from = 0; $from < $maxUid; $from += self::BATCH_SIZE) {
            $to = $from + self::BATCH_SIZE;
            $this->execute(
                "UPDATE `users` SET `communication_email` = `email`" .
                " WHERE `uid` > $from AND `uid` <= $to AND `communication_email` IS NULL"
            );

            if ($to < $maxUid) {
                usleep(self::BATCH_PAUSE_US);
            }
        }
    }
}
