<?php

namespace Matecat\Core\TMS;

use Matecat\TestHelpers\AbstractTest;
use Matecat\TestHelpers\AdaptiveEngineFixture;
use Matecat\TestHelpers\ControllerSeedFragments;
use Matecat\TestHelpers\RecordingFakeEngine;
use Model\Users\UserStruct;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use Throwable;
use Utils\TMS\TMSService;

/**
 * Real-SQL suite for TMSService::getUserAdaptiveMTEngines(): the engines a TMX upload is
 * imported into. Reserved id block: base 9074000.
 */
class TMSServiceAdaptiveEnginesTest extends AbstractTest
{
    use ControllerSeedFragments;
    use AdaptiveEngineFixture;

    private const int BASE = 9_074_000;

    private UserStruct $user;

    /**
     * @throws Throwable
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->cleanFragments(self::BASE);
        $this->cleanAdaptiveEngine(self::BASE);
        $this->seedUser(self::BASE, $this->ownerEmail(self::BASE));

        $this->user = new UserStruct();
        $this->user->uid = $this->userId(self::BASE);
        $this->user->email = $this->ownerEmail(self::BASE);
    }

    /**
     * @throws Throwable
     */
    protected function tearDown(): void
    {
        $this->cleanFragments(self::BASE);
        $this->cleanAdaptiveEngine(self::BASE);
        parent::tearDown();
    }

    /**
     * @throws Throwable
     */
    #[Test]
    public function returnsTheEngineTheUserOwns(): void
    {
        $this->seedAdaptiveEngine(self::BASE, $this->userId(self::BASE));

        $engines = $this->userAdaptiveEngines();

        $this->assertCount(1, $engines);
        $this->assertInstanceOf(RecordingFakeEngine::class, $engines[0]);
    }

    /**
     * @throws Throwable
     */
    #[Test]
    public function skipsAnEngineOwnedByAnotherUser(): void
    {
        $this->seedAdaptiveEngine(self::BASE, $this->userId(self::BASE) + 1);

        $this->assertSame([], $this->userAdaptiveEngines());
    }

    /**
     * @return array<mixed>
     * @throws Throwable
     */
    private function userAdaptiveEngines(): array
    {
        $method = new ReflectionMethod(TMSService::class, 'getUserAdaptiveMTEngines');

        return $method->invoke(new TMSService(obtainTestDatabase()), $this->user);
    }
}
