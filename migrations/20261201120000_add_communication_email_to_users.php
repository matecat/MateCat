<?php

use migrations\AbstractMatecatMigration;

/**
 * Adds `users.communication_email`, null for every account until the user sets one; while it is
 * null the login email is used.
 *
 * The ALTER names no ALGORITHM or LOCK, so the server picks the cheapest method it supports:
 * INSTANT (metadata only) on MySQL 8.0.12+, where the column goes last with no AFTER clause for
 * that reason; an online INPLACE rebuild that keeps reads and writes going on older servers, which
 * reject the word INSTANT outright. Naming either would break one of the two.
 */
class AddCommunicationEmailToUsers extends AbstractMatecatMigration
{
    public $sql_up = [
        'ALTER TABLE `users` ADD COLUMN `communication_email` VARCHAR(255) DEFAULT NULL;',
    ];

    public $sql_down = [
        'ALTER TABLE `users` DROP COLUMN `communication_email`;',
    ];
}
