<?php

namespace Matecat\TestHelpers;

use Matecat\Core\Workers\TMAnalysisV2\FakeMTEngine;
use Model\TmKeyManagement\MemoryKeyStruct;

/**
 * Network-free adaptive engine double that records whether getMemoryIfMine() and deleteMemory()
 * ran. FakeMTEngine inherits AbstractEngine's no-op versions, which leave nothing to observe.
 *
 * @see AdaptiveEngineFixture
 */
class RecordingFakeEngine extends FakeMTEngine
{
    public static bool $getMemoryIfMineCalled = false;
    public static bool $deleteMemoryCalled = false;

    public static function reset(): void
    {
        self::$getMemoryIfMineCalled = false;
        self::$deleteMemoryCalled = false;
    }

    public function getMemoryIfMine(MemoryKeyStruct $memoryKey): ?array
    {
        self::$getMemoryIfMineCalled = true;

        return ['key' => 'fake-engine-key-for-test'];
    }

    public function deleteMemory(array $memoryKey): array
    {
        self::$deleteMemoryCalled = true;

        return [];
    }
}
