<?php

namespace Matecat\Core\Workers\TMAnalysisV2;

use Exception;
use Matecat\TestHelpers\AbstractTest;
use Model\Engines\Structs\EngineStruct;
use Model\FeaturesBase\FeatureSet;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\LoggerInterface;
use Utils\AsyncTasks\Workers\Analysis\TMAnalysis\Service\EngineService;
use Utils\Constants\EngineConstants;
use Utils\Engines\AbstractEngine;
use Utils\Engines\Lara;
use Utils\Engines\Lara\LaraClient;
use Utils\Engines\Lara\LaraQualityEstimator;
use Utils\Engines\Results\MyMemory\GetMemoryResponse;
use Utils\Engines\Results\MyMemory\Matches;
use Utils\TaskRunner\Commons\Params;
use Utils\TaskRunner\Commons\QueueElement;
use Utils\TaskRunner\Exceptions\NotSupportedMTException;
use Utils\TaskRunner\Exceptions\ReQueueException;

class EngineServiceUnitTest extends AbstractTest
{
    private function makeEngineService(
        AbstractEngine $tmEngine,
        ?AbstractEngine $mtEngine = null,
        ?LaraQualityEstimator $qualityEstimator = null
    ): EngineService {
        $service = new TestableEngineService(
            obtainTestDatabase(),
            $qualityEstimator ?? $this->createStub(LaraQualityEstimator::class)
        );
        $service->engines = [900 => $tmEngine];
        $service->defaultEngine = $mtEngine ?? $tmEngine;

        return $service;
    }

    private function makeFeatureSet(): FeatureSet
    {
        $fs = $this->createStub(FeatureSet::class);
        $fs->method('dispatch')->willReturnCallback(
            static fn(mixed $event): mixed => $event
        );

        return $fs;
    }

    private function makeTmConfig(array $overrides = []): array
    {
        return array_merge([
            'id_tms'                 => 900,
            'segment'                => 'Hello',
            'source'                 => 'en-US',
            'target'                 => 'it-IT',
            'get_mt'                 => true,
            'mt_qe_workflow_enabled' => false,
        ], $overrides);
    }

    private function makeMtConfig(array $overrides = []): array
    {
        return array_merge([
            'id_mt_engine' => 901,
            'segment'      => 'Hello',
            'source'       => 'en-US',
            'target'       => 'it-IT',
        ], $overrides);
    }

    private function makeQueueElement(): QueueElement
    {
        $element = new QueueElement();
        $params  = new Params();
        $params->pid = 100;
        $params->id_job = 2;
        $params->id_segment = 1;
        $params->tm_keys = '[]';
        $params->mt_evaluation = false;
        $params->mt_qe_workflow_enabled = false;
        $params->enable_mt_analysis = false;
        $element->params = $params;

        return $element;
    }

    private function makeEngineStub($returnValue): AbstractEngine
    {
        // A real engine stamps its featureSet onto the response it returns
        // (e.g. MyMemory::get -> getInstance($decoded, $this->featureSet)).
        // Mirror that so the response matches can build their filtering layer.
        if ($returnValue instanceof GetMemoryResponse) {
            $returnValue->featureSet(new FeatureSet($this->createStub(\Model\DataAccess\IDatabase::class)));
        }

        $engine = $this->createStub(AbstractEngine::class);
        $engine->method('getConfigStruct')->willReturn([]);
        $engine->method('setFeatureSet')->willReturnSelf();
        $engine->method('setMTPenalty')->willReturnSelf();
        $engine->method('setAnalysis')->willReturnSelf();
        $engine->method('setSkipAnalysis')->willReturnSelf();
        $engine->method('get')->willReturn($returnValue);

        return $engine;
    }

    // ── getTMMatches: GetMemoryResponse paths ───────────────────────────

    #[Test]
    public function getTMMatches_response_with_error_throws_requeue(): void
    {
        $response = new GetMemoryResponse([
            'matches'        => [],
            'responseStatus' => 200,
            'responseDetails' => 'OK',
        ]);
        $response->error = new \Utils\Engines\Results\ErrorResponse(['code' => -1, 'message' => 'Something failed']);

        $engine = $this->makeEngineStub($response);
        $service = $this->makeEngineService($engine);

        $this->expectException(ReQueueException::class);
        $this->expectExceptionMessage('Error from Matches. NULL received.');

        $service->getTMMatches($this->makeTmConfig(), $this->makeFeatureSet(), null);
    }

    #[Test]
    public function getTMMatches_mt_not_supported_throws_not_supported_mt(): void
    {
        $response = new GetMemoryResponse([
            'matches'        => [],
            'responseStatus' => 200,
            'responseDetails' => 'OK',
        ]);
        $response->mtLangSupported = false;

        $engine = $this->makeEngineStub($response);
        $service = $this->makeEngineService($engine);

        $this->expectException(NotSupportedMTException::class);

        $service->getTMMatches($this->makeTmConfig(), $this->makeFeatureSet(), null);
    }

    #[Test]
    public function getTMMatches_valid_response_returns_matches(): void
    {
        $response = new GetMemoryResponse([
            'matches'         => [
                [
                    'id'               => '1',
                    'segment'          => 'Hello',
                    'translation'      => 'Ciao',
                    'match'            => 0.85,
                    'quality'          => 74,
                    'created-by'       => 'TM-User',
                    'last-updated-by'  => 'TM-User',
                    'create-date'      => '2024-01-01 12:00:00',
                    'last-update-date' => '2024-01-01 12:00:00',
                    'key'              => 'k1',
                    'ICE'              => false,
                    'tm_properties'    => null,
                ],
            ],
            'responseStatus'  => 200,
            'responseDetails' => 'OK',
        ]);

        $engine = $this->makeEngineStub($response);
        $service = $this->makeEngineService($engine);

        $result = $service->getTMMatches($this->makeTmConfig(), $this->makeFeatureSet(), null);

        $this->assertNotEmpty($result);
    }

    // ── getMTTranslation paths ─────────────────────────────────────────

    #[Test]
    public function getMTTranslation_valid_response_returns_first_match_from_get_memory_response(): void
    {
        $response = new GetMemoryResponse([
            'matches'         => [
                [
                    'id'               => '1',
                    'segment'          => 'Hello',
                    'translation'      => 'Ciao mondo',
                    'match'            => 0.75,
                    'quality'          => 74,
                    'created-by'       => 'MT!',
                    'last-updated-by'  => 'MT!',
                    'create-date'      => '2024-01-01 12:00:00',
                    'last-update-date' => '2024-01-01 12:00:00',
                    'key'              => '',
                    'ICE'              => false,
                    'tm_properties'    => null,
                ],
            ],
            'responseStatus'  => 200,
            'responseDetails' => 'OK',
        ]);

        $mtEngine = $this->makeEngineStub($response);
        $service = $this->makeEngineService($this->createStub(AbstractEngine::class), $mtEngine);

        $result = $service->getMTTranslation($this->makeMtConfig(), $this->makeFeatureSet(), null, $this->makeQueueElement());

        $this->assertEquals('Ciao mondo', $result['translation']);
    }

    #[Test]
    public function getMTTranslationScoresTheResponseWithLara(): void
    {
        $response = new GetMemoryResponse([
            'matches'         => [[
                'id'               => '1',
                'segment'          => 'Hello',
                'translation'      => 'Ciao mondo',
                'match'            => 0.75,
                'created-by'       => 'MT!',
                'create-date'      => '2024-01-01 12:00:00',
                'last-update-date' => '2024-01-01 12:00:00',
                'tm_properties'    => null,
            ]],
            'responseStatus'  => 200,
            'responseDetails' => 'OK',
        ]);
        $mtEngine = $this->makeEngineStub($response);

        $estimator = $this->createMock(LaraQualityEstimator::class);
        $estimator->expects($this->once())->method('scoreIfRequested')
            ->with($mtEngine, $response, $this->callback(
                static fn(array $config): bool => $config['segment'] === 'Hello' && $config['include_score'] === false
            ))
            ->willReturnCallback(static function (AbstractEngine $engine, GetMemoryResponse $mtResponse): void {
                $mtResponse->matches[0]->score = 0.92;
            });

        $service = $this->makeEngineService($this->createStub(AbstractEngine::class), $mtEngine, $estimator);

        $result = $service->getMTTranslation($this->makeMtConfig(), $this->makeFeatureSet(), null, $this->makeQueueElement());

        $this->assertSame('Ciao mondo', $result['translation']);
        $this->assertSame(0.92, $result['score']);
    }

    /**
     * A Lara match already carries the ModernMT Purfect score: the real Lara quality estimator
     * must keep it and must not look up a Lara engine to score it again.
     *
     * @throws Exception
     */
    #[Test]
    public function getMTTranslationKeepsTheModernMtScoreOfALaraMatch(): void
    {
        $struct = EngineStruct::getStruct();
        $struct->class_load = Lara::class;
        $struct->name = 'Lara';
        $struct->type = EngineConstants::MT;
        $struct->extra_parameters = ['Lara-AccessKeyId' => 'id', 'Lara-AccessKeySecret' => 'secret'];

        $laraEngine = new class ($struct, obtainTestDatabase()) extends Lara {
            /** @var array<string, mixed> */
            public array $receivedConfig = [];

            public function getLaraClient(): LaraClient
            {
                throw new \LogicException('a Lara match must not be scored again by Lara');
            }

            public function get(array $_config): GetMemoryResponse
            {
                $this->receivedConfig = $_config;
                $featureSet = new FeatureSet(obtainTestDatabase());
                $response = new GetMemoryResponse(null);
                $response->featureSet($featureSet);
                $match = new Matches([
                    'source' => 'en-US',
                    'target' => 'it-IT',
                    'raw_segment' => 'Hello',
                    'raw_translation' => 'Ciao mondo',
                    'match' => '85%',
                    'created-by' => 'MT-Lara',
                    'score' => 0.88,
                ]);
                $match->featureSet($featureSet);
                $response->matches = [$match];

                return $response;
            }
        };

        // The estimator swallows every failure into a warning, so a warning means it tried to score again.
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('warning');

        $estimator = new class (obtainTestDatabase(), $logger) extends LaraQualityEstimator {
            protected function findOwnerLaraEngine(?int $uid): ?Lara
            {
                throw new \LogicException('a Lara match must not be scored again by Lara');
            }
        };

        $queueElement = $this->makeQueueElement();
        $queueElement->params->mt_evaluation = true;

        $service = $this->makeEngineService($this->createStub(AbstractEngine::class), $laraEngine, $estimator);
        $result = $service->getMTTranslation($this->makeMtConfig(), $this->makeFeatureSet(), null, $queueElement);

        $this->assertTrue($laraEngine->receivedConfig['include_score']);
        $this->assertSame('Ciao mondo', $result['translation']);
        $this->assertSame(0.88, $result['score']);
    }

    #[Test]
    public function getMTTranslation_response_with_status_400_returns_empty(): void
    {
        $response = new GetMemoryResponse([
            'matches'         => [],
            'responseStatus'  => 500,
            'responseDetails' => 'Internal error',
        ]);

        $mtEngine = $this->makeEngineStub($response);
        $service = $this->makeEngineService($this->createStub(AbstractEngine::class), $mtEngine);

        $result = $service->getMTTranslation($this->makeMtConfig(), $this->makeFeatureSet(), null, $this->makeQueueElement());

        $this->assertSame([], $result);
    }

    #[Test]
    public function getMTTranslation_valid_response_returns_first_match(): void
    {
        $response = new GetMemoryResponse([
            'matches'         => [
                [
                    'id'               => '1',
                    'segment'          => 'Hello',
                    'translation'      => 'Ciao',
                    'match'            => 0.80,
                    'quality'          => 74,
                    'created-by'       => 'MT!',
                    'last-updated-by'  => 'MT!',
                    'create-date'      => '2024-01-01 12:00:00',
                    'last-update-date' => '2024-01-01 12:00:00',
                    'key'              => '',
                    'ICE'              => false,
                    'tm_properties'    => null,
                ],
            ],
            'responseStatus'  => 200,
            'responseDetails' => 'OK',
        ]);

        $mtEngine = $this->makeEngineStub($response);
        $service = $this->makeEngineService($this->createStub(AbstractEngine::class), $mtEngine);

        $result = $service->getMTTranslation($this->makeMtConfig(), $this->makeFeatureSet(), null, $this->makeQueueElement());

        $this->assertNotEmpty($result, 'Valid GetMemoryResponse with matches must return first match, not empty');
        $this->assertSame('Ciao', $result['translation']);
        $this->assertSame('Hello', $result['segment']);
    }

    #[Test]
    public function getMTTranslation_valid_response_with_no_matches_returns_empty(): void
    {
        $response = new GetMemoryResponse([
            'matches'         => [],
            'responseStatus'  => 200,
            'responseDetails' => 'OK',
        ]);

        $mtEngine = $this->makeEngineStub($response);
        $service = $this->makeEngineService($this->createStub(AbstractEngine::class), $mtEngine);

        $result = $service->getMTTranslation($this->makeMtConfig(), $this->makeFeatureSet(), null, $this->makeQueueElement());

        $this->assertSame([], $result);
    }

    #[Test]
    public function getMTTranslation_exception_returns_empty_array(): void
    {
        $mtEngine = $this->createStub(AbstractEngine::class);
        $mtEngine->method('getConfigStruct')->willReturn([]);
        $mtEngine->method('setFeatureSet')->willReturnSelf();
        $mtEngine->method('setMTPenalty')->willReturnSelf();
        $mtEngine->method('setAnalysis')->willReturnSelf();
        $mtEngine->method('setSkipAnalysis')->willReturnSelf();
        $mtEngine->method('get')->willThrowException(new Exception('Connection timeout'));

        $service = $this->makeEngineService($this->createStub(AbstractEngine::class), $mtEngine);

        $result = $service->getMTTranslation($this->makeMtConfig(), $this->makeFeatureSet(), null, $this->makeQueueElement());

        $this->assertSame([], $result);
    }
}

class TestableEngineService extends EngineService
{
    /** @var array<int, AbstractEngine> */
    public array $engines = [];
    public AbstractEngine $defaultEngine;

    protected function getEngine(int $id): AbstractEngine
    {
        return $this->engines[$id] ?? $this->defaultEngine;
    }
}
