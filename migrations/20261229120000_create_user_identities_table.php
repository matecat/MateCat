<?php

use migrations\AbstractMatecatMigration;

class CreateUserIdentitiesTable extends AbstractMatecatMigration
{
    public $sql_up = <<<EOF
CREATE TABLE `user_identities` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
  `uid` bigint(20) NOT NULL,
  `provider` varchar(30) NOT NULL,
  `issuer` varchar(64) NOT NULL DEFAULT '',
  `subject` varchar(255) NOT NULL,
  `identity_key` char(64) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `identity_key` (`identity_key`),
  KEY `uid` (`uid`)
) ENGINE=InnoDB;
EOF;

    public $sql_down = <<<EOF
DROP TABLE `user_identities`;
EOF;
}
