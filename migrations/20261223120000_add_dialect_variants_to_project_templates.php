<?php

use migrations\AbstractMatecatMigration;

class AddDialectVariantsToProjectTemplates extends AbstractMatecatMigration {

    public $sql_up = [
        "ALTER TABLE `project_templates` ADD COLUMN `dialect_variants` TEXT DEFAULT NULL, ALGORITHM=INPLACE, LOCK=NONE;",
    ];

    public $sql_down = [
        "ALTER TABLE `project_templates` DROP COLUMN `dialect_variants`;",
    ];

}
