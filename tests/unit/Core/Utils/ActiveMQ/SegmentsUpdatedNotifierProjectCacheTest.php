<?php

namespace Matecat\Core\Utils\ActiveMQ;

use Matecat\TestHelpers\AbstractTest;
use Matecat\TestHelpers\ControllerSeedFragments;
use Model\Jobs\JobDao;
use Model\Jobs\JobStruct;
use Model\Segments\SegmentRenderer;
use PHPUnit\Framework\Attributes\Test;
use ReflectionProperty;
use Utils\ActiveMQ\SegmentsUpdatedNotifier;
use Utils\Logger\MatecatLogger;

/**
 * Exposes the real renderer factory, which InMemorySegmentsUpdatedNotifier replaces.
 */
class RendererProbeNotifier extends SegmentsUpdatedNotifier
{
    public function renderer(JobStruct $chunk): SegmentRenderer
    {
        return $this->createRenderer($chunk);
    }
}

/**
 * The same, keeping one project only, so two seeded projects are enough to fill the cache.
 */
class SingleProjectRendererProbeNotifier extends RendererProbeNotifier
{
    protected const int PROJECT_SETTINGS_CACHE_SIZE = 1;
}

/**
 * The same, with settings that expire at once, as they do once the TTL has passed.
 */
class ExpiredSettingsRendererProbeNotifier extends RendererProbeNotifier
{
    protected const int PROJECT_SETTINGS_TTL = 0;
}

/**
 * A worker keeps its notifier for its whole life, so the project settings it caches must stay
 * bounded, not grow with every project it ever renders, and must expire, not outlive a change to
 * the project.
 *
 * Real database, reserved blocks 9_076_000 and 9_077_000.
 */
class SegmentsUpdatedNotifierProjectCacheTest extends AbstractTest
{
    use ControllerSeedFragments;

    private const int FIRST = 9_076_000;
    private const int SECOND = 9_077_000;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([self::FIRST, self::SECOND] as $base) {
            $this->cleanFragments($base);
            $owner = $this->ownerEmail($base);
            $this->seedProject($base, $owner);
            $this->seedJob($base, $owner);
        }
    }

    protected function tearDown(): void
    {
        $this->cleanFragments(self::FIRST);
        $this->cleanFragments(self::SECOND);

        parent::tearDown();
    }

    private function chunk(int $base): JobStruct
    {
        $chunk = (new JobDao(obtainTestDatabase()))->getByIdAndPassword($this->jobId($base), 'jobpw');
        $this->assertNotNull($chunk);

        return $chunk;
    }

    /**
     * @return array<int, array{0: mixed, 1: bool, 2: int}> the cached settings, per project
     */
    private function cached(SegmentsUpdatedNotifier $notifier): array
    {
        return (new ReflectionProperty(SegmentsUpdatedNotifier::class, 'projectSettings'))->getValue($notifier);
    }

    private function notifier(string $class): RendererProbeNotifier
    {
        return new $class(obtainTestDatabase(), static function (): void {
        }, $this->createStub(MatecatLogger::class));
    }

    #[Test]
    public function reusesTheSettingsOfAProjectAlreadyRendered(): void
    {
        $notifier = $this->notifier(RendererProbeNotifier::class);

        $notifier->renderer($this->chunk(self::FIRST));
        $featureSet = $this->cached($notifier)[$this->projectId(self::FIRST)][0] ?? null;
        $this->assertNotNull($featureSet);

        $notifier->renderer($this->chunk(self::FIRST));
        $this->assertSame($featureSet, $this->cached($notifier)[$this->projectId(self::FIRST)][0] ?? null);
    }

    #[Test]
    public function keepsSeveralProjectsBelowTheCap(): void
    {
        $notifier = $this->notifier(RendererProbeNotifier::class);

        $notifier->renderer($this->chunk(self::FIRST));
        $notifier->renderer($this->chunk(self::SECOND));

        $this->assertSame([$this->projectId(self::FIRST), $this->projectId(self::SECOND)], array_keys($this->cached($notifier)));
    }

    #[Test]
    public function dropsTheOldestProjectAtTheCap(): void
    {
        $notifier = $this->notifier(SingleProjectRendererProbeNotifier::class);

        $notifier->renderer($this->chunk(self::FIRST));
        $notifier->renderer($this->chunk(self::SECOND));

        $this->assertSame([$this->projectId(self::SECOND)], array_keys($this->cached($notifier)));
    }

    #[Test]
    public function rebuildsTheSettingsOfAProjectOnceTheyExpire(): void
    {
        $notifier = $this->notifier(ExpiredSettingsRendererProbeNotifier::class);

        $notifier->renderer($this->chunk(self::FIRST));
        $featureSet = $this->cached($notifier)[$this->projectId(self::FIRST)][0] ?? null;
        $this->assertNotNull($featureSet);

        $notifier->renderer($this->chunk(self::FIRST));
        $this->assertNotSame($featureSet, $this->cached($notifier)[$this->projectId(self::FIRST)][0] ?? null);
    }

    #[Test]
    public function aRefreshedProjectBecomesTheNewest(): void
    {
        $notifier = $this->notifier(ExpiredSettingsRendererProbeNotifier::class);

        $notifier->renderer($this->chunk(self::FIRST));
        $notifier->renderer($this->chunk(self::SECOND));
        $notifier->renderer($this->chunk(self::FIRST));

        $this->assertSame([$this->projectId(self::SECOND), $this->projectId(self::FIRST)], array_keys($this->cached($notifier)));
    }
}
