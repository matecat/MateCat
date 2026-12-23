<?php

namespace Matecat\Core\TestMyMemory;

use Matecat\TestHelpers\AbstractTest;
use Model\DataAccess\IDatabase;
use Model\Engines\Structs\EngineStruct;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Utils\Constants\EngineConstants;
use Utils\Engines\MyMemory;

/**
 * `dialect_penalty` carries the job's `dialect_variants` to MyMemory, as fractions, and only when the
 * job is not `dialect_strict`.
 */
class DialectPenaltyMyMemoryTest extends AbstractTest
{
    /**
     * @param array<string, mixed> $config
     *
     * @return array<string, mixed>
     */
    private function sentParameters(array $config): array
    {
        $engineStruct = new EngineStruct([
            'id' => 1,
            'name' => 'MyMemory',
            'type' => EngineConstants::TM,
            'base_url' => 'https://api.mymemory.translated.net',
            'translate_relative_url' => 'get',
            'class_load' => 'MyMemory',
            'others' => [],
            'extra_parameters' => [],
        ]);

        $captured = [];
        $engine = $this->getMockBuilder(MyMemory::class)
            ->setConstructorArgs([$engineStruct, $this->createStub(IDatabase::class)])
            ->onlyMethods(['_call'])
            ->getMock();

        $engine->expects($this->once())->method('_call')
            ->willReturnCallback(function (string $url, array $curlOpt) use (&$captured) {
                $captured = $curlOpt[CURLOPT_POSTFIELDS];

                return '{"responseData":{"translatedText":""},"responseStatus":200,"responseDetails":"","matches":[]}';
            });

        $engine->get(array_merge([
            'segment' => 'The cat.',
            'source' => 'en-US',
            'target' => 'fr-FR',
            'email' => 'demo@matecat.com',
            'get_mt' => true,
            'num_result' => 3,
        ], $config));

        return $captured;
    }

    #[Test]
    public function thePenaltiesAreSentAsFractions(): void
    {
        $sent = $this->sentParameters([
            'dialect_strict' => false,
            'dialect_variants' => ['fr-BE' => 5, 'fr-CA' => 100, 'fr-CH' => 0],
        ]);

        $this->assertSame('{"fr-BE":0.05,"fr-CA":1,"fr-CH":0}', $sent['dialect_penalty']);
    }

    #[Test]
    public function theyAreIndependentOfTheKeyPenalties(): void
    {
        $sent = $this->sentParameters(['public_tm_penalty' => 10, 'dialect_variants' => ['fr-BE' => 5]]);

        $this->assertSame('{"fr-BE":0.05}', $sent['dialect_penalty']);
        $this->assertSame('[{"key":"public","penalty":0.1}]', $sent['penalty_key']);
    }

    #[Test]
    #[DataProvider('configsWithoutDialectPenalty')]
    public function theParameterIsLeftOut(array $config): void
    {
        $this->assertArrayNotHasKey('dialect_penalty', $this->sentParameters($config));
    }

    public static function configsWithoutDialectPenalty(): array
    {
        return [
            'strict'     => [['dialect_strict' => true, 'dialect_variants' => ['fr-BE' => 5]]],
            'empty map'  => [['dialect_strict' => false, 'dialect_variants' => []]],
            'no variant' => [['dialect_strict' => false]],
        ];
    }
}
