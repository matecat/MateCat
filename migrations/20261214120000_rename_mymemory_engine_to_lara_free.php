<?php

use migrations\AbstractMatecatMigration;

/**
 * The MyMemory engine (id 1), ModernMT Lite, is renamed "Lara (free)" and its description now sells
 * the Lara upgrade instead of ModernMT. Both match DEFAULT_ENGINE_MEMORY in SettingsPanelConstants.js.
 */
class RenameMymemoryEngineToLaraFree extends AbstractMatecatMigration
{
    public $sql_up = [
        <<<'SQL'
        UPDATE engines
        SET name = 'Lara (free)',
            description = 'Free version of Lara that adapts to your translation memories and learns from your corrections. For even better quality, upgrade to Lara to unlock glossaries, different translation styles and alternative translations. <a href="https://app.laratranslate.com/pricing" target="_blank" rel="noopener noreferrer">Click here</a>.'
        WHERE id = 1
          AND class_load IN ('MyMemory', 'Utils\\Engines\\MyMemory');
        SQL,
    ];

    public $sql_down = [
        <<<'SQL'
        UPDATE engines
        SET name = 'ModernMT Lite',
            description = 'Smart machine translation that learns from your corrections for enhanced quality and productivity thanks to ModernMT’s basic features.'
        WHERE id = 1
          AND class_load IN ('MyMemory', 'Utils\\Engines\\MyMemory');
        SQL,
    ];
}
