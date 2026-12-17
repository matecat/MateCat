<?php

namespace Matecat\Core\Model\Engines;

use Matecat\TestHelpers\AbstractTest;
use Model\Engines\EngineExtraParametersMarshaller;
use Model\Engines\Structs\DeepLStruct;
use Model\Engines\Structs\EngineStruct;
use Model\Engines\Structs\GoogleTranslateStruct;
use Model\Engines\Structs\IntentoStruct;
use Model\Engines\Structs\LaraStruct;
use Model\Engines\Structs\SmartMATEStruct;
use Model\Engines\Structs\YandexTranslateStruct;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClassConstant;

class EngineExtraParametersMarshallerTest extends AbstractTest
{
    /**
     * @return array<string, array{class-string<EngineStruct>, array<string, mixed>, array<string, mixed>}>
     */
    public static function engineProvider(): array
    {
        return [
            'DeepL' => [
                DeepLStruct::class,
                ['DeepL-Auth-Key' => 'deepl-secret-value'],
                [],
            ],
            'Google Translate' => [
                GoogleTranslateStruct::class,
                ['client_secret' => 'google-secret-value'],
                [],
            ],
            'Yandex' => [
                YandexTranslateStruct::class,
                ['client_secret' => 'yandex-secret-value'],
                [],
            ],
            'SmartMATE' => [
                SmartMATEStruct::class,
                [
                    'token' => 'smartmate-token-value',
                    'token_endlife' => 1893456000,
                    'client_id' => 'smartmate-client-id-value',
                    'client_secret' => 'smartmate-secret-value',
                ],
                [],
            ],
            'Intento' => [
                IntentoStruct::class,
                [
                    'apikey' => 'intento-apikey-value',
                    'provider' => 'ai.text.translate.deepl.api',
                    'providerkey' => 'intento-providerkey-value',
                    'providercategory' => 'smart_routing',
                ],
                ['provider' => 'ai.text.translate.deepl.api', 'providercategory' => 'smart_routing'],
            ],
            'Lara' => [
                LaraStruct::class,
                [
                    'Lara-AccessKeyId' => 'lara-key-id-value',
                    'Lara-AccessKeySecret' => 'lara-key-secret-value',
                    'MMT-License' => 'mmt-license-value',
                ],
                [],
            ],
        ];
    }

    /**
     * @param class-string<EngineStruct> $class
     * @param array<string, mixed> $stored
     * @param array<string, mixed> $expected
     */
    #[Test]
    #[DataProvider('engineProvider')]
    public function toPublicDropsEveryCredentialFromTheArrayForm(string $class, array $stored, array $expected): void
    {
        $engine = $class::getStruct();
        $engine->extra_parameters = $stored;

        self::assertSame($expected, EngineExtraParametersMarshaller::toPublic($engine));
    }

    /**
     * EngineDAO::read() hydrates the base struct with the column as a JSON string or a decoded array.
     *
     * @param class-string<EngineStruct> $class
     * @param array<string, mixed> $stored
     * @param array<string, mixed> $expected
     */
    #[Test]
    #[DataProvider('engineProvider')]
    public function arrayRepresentationOfARowReadFromTheDatabaseCarriesNoCredential(string $class, array $stored, array $expected): void
    {
        $engine = EngineStruct::getStruct();
        $engine->class_load = $class::getStruct()->class_load;
        $engine->extra_parameters = (string)json_encode($stored);

        $representation = $engine->arrayRepresentation();

        self::assertSame($expected, $representation['extra']);
        $json = (string)json_encode($representation);
        foreach (array_diff_key($stored, $expected) as $key => $value) {
            self::assertStringNotContainsString((string)$value, $json, "secret '$key' leaked");
            self::assertStringNotContainsString('"' . $key . '"', $json, "key '$key' leaked");
        }
    }

    #[Test]
    public function toPublicKeepsKeysThatAreNotCredentials(): void
    {
        $engine = EngineStruct::getStruct();
        $engine->extra_parameters = ['analyze_url' => 'analyze', 'tags_projection' => 'tags-projection'];

        self::assertSame(
            ['analyze_url' => 'analyze', 'tags_projection' => 'tags-projection'],
            EngineExtraParametersMarshaller::toPublic($engine)
        );
    }

    /**
     * @return array<string, array{?string}>
     */
    public static function emptyOrInvalidColumnProvider(): array
    {
        return [
            'null' => [null],
            'empty string' => [''],
            'empty object' => ['{}'],
            'invalid json' => ['not json {'],
            'json scalar' => ['"Lara-AccessKeySecret"'],
        ];
    }

    #[Test]
    #[DataProvider('emptyOrInvalidColumnProvider')]
    public function toPublicReturnsAnEmptyArrayForAnEmptyOrInvalidColumn(?string $column): void
    {
        $engine = EngineStruct::getStruct();
        $engine->extra_parameters = $column;

        self::assertSame([], EngineExtraParametersMarshaller::toPublic($engine));
    }

    /**
     * The deny list only protects keys it names. Every key an engine struct declares in its default
     * extra_parameters must be classified here: a new credential key that nobody adds to
     * SECRET_KEYS fails this test instead of reaching the client.
     */
    #[Test]
    public function everyKeyAnEngineStructDeclaresIsClassified(): void
    {
        $publicKeys = ['provider', 'providercategory'];
        $secretKeys = (new ReflectionClassConstant(EngineExtraParametersMarshaller::class, 'SECRET_KEYS'))->getValue();
        self::assertIsArray($secretKeys);

        $structFiles = glob(self::projectRoot() . '/lib/Model/Engines/Structs/*Struct.php') ?: [];
        self::assertNotEmpty($structFiles);

        foreach ($structFiles as $file) {
            $class = 'Model\\Engines\\Structs\\' . basename($file, '.php');
            $declared = $class::getStruct()->getExtraParamsAsArray();
            foreach (array_keys(is_array($declared) ? $declared : []) as $key) {
                self::assertContains(
                    $key,
                    [...$secretKeys, ...$publicKeys],
                    "$class declares extra_parameters key '$key': add it to SECRET_KEYS, or to the public keys here"
                );
            }
        }
    }
}
