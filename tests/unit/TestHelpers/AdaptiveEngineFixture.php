<?php

namespace Matecat\TestHelpers;

use Exception;
use Model\Engines\EngineDAO;
use Model\Engines\Structs\EngineStruct;
use Model\Users\MetadataDao;
use Utils\Constants\EngineConstants;
use Utils\Engines\Lara;

/**
 * Seeds an adaptive engine the way EngineController stores one: an `engines` row, plus a
 * user_metadata row keyed by the engine class whose value is the engine id. The row loads as a
 * RecordingFakeEngine, so nothing reaches the network. Ids follow ControllerSeedFragments.
 *
 * Example, an engine owned by a different user:
 *     $this->seedAdaptiveEngine(self::BASE, $this->userId(self::BASE) + 1);
 */
trait AdaptiveEngineFixture
{
    abstract protected function userId(int $base): int;

    /** Outside the base+1..+13 offsets reserved by ControllerSeedFragments. */
    protected function adaptiveEngineId(int $base): int
    {
        return $base + 90;
    }

    /**
     * Seeds the engine, owned by $ownerUid, and points userId($base)'s metadata at it.
     *
     * @throws Exception
     */
    protected function seedAdaptiveEngine(int $base, int $ownerUid): void
    {
        obtainTestDatabase()->getConnection()->prepare(
            'INSERT INTO engines (id, uid, name, type, base_url, class_load, active) '
            . "VALUES (:id, :uid, 'CtrlTestRecordingEngine', 'MT', 'http://fake-recording', :class_load, 1)"
        )->execute([
            'id' => $this->adaptiveEngineId($base),
            'uid' => $ownerUid,
            'class_load' => RecordingFakeEngine::class,
        ]);

        $this->seedAdaptiveEngineMetadata($base, (string)$this->adaptiveEngineId($base));
    }

    /**
     * @throws Exception
     */
    protected function seedAdaptiveEngineMetadata(int $base, string $value): void
    {
        (new MetadataDao(obtainTestDatabase()))->set($this->userId($base), Lara::class, $value);
    }

    /**
     * Deletes both rows and their cache entries. Call it in setUp and tearDown: the engine read is
     * cached for 5 minutes, so a row seeded by one test would otherwise answer the next.
     *
     * @throws Exception
     */
    protected function cleanAdaptiveEngine(int $base): void
    {
        $database = obtainTestDatabase();
        $engine = EngineStruct::getStruct();
        $engine->id = $this->adaptiveEngineId($base);

        $database->getConnection()->exec("DELETE FROM engines WHERE id = $engine->id");
        (new EngineDAO($database))->destroyCache($engine);
        (new MetadataDao($database))->delete($this->userId($base), EngineConstants::LARA);

        RecordingFakeEngine::reset();
    }
}
