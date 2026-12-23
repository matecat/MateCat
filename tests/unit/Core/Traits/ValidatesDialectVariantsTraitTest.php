<?php

namespace Matecat\Core\Traits;

use Controller\Traits\ValidatesDialectVariantsTrait;
use InvalidArgumentException;
use Matecat\Locales\Languages;
use Matecat\TestHelpers\AbstractTest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Utils\Validator\JSONSchema\Errors\JSONValidatorException;
use Utils\Validator\JSONSchema\Errors\JsonValidatorGenericException;

class DialectVariantsValidator
{
    use ValidatesDialectVariantsTrait;

    public function validate(mixed $dialect_variants): ?array
    {
        return $this->validateDialectVariantsParam(Languages::getInstance(), $dialect_variants);
    }
}

class ValidatesDialectVariantsTraitTest extends AbstractTest
{
    #[Test]
    public function aValidMapIsDecodedAndKeepsItsEmptyEntries(): void
    {
        $this->assertSame(
            ['fr-FR' => ['fr-BE' => 0, 'fr-CA' => 100], 'es-ES' => []],
            (new DialectVariantsValidator())->validate('{"fr-FR":{"fr-BE":0,"fr-CA":100},"es-ES":{}}')
        );
    }

    #[Test]
    public function theSanitizedRequestParamIsDecoded(): void
    {
        $sanitized = filter_var(' {"fr-FR":{"fr-BE":5}} ', FILTER_SANITIZE_SPECIAL_CHARS);

        $this->assertSame(['fr-FR' => ['fr-BE' => 5]], (new DialectVariantsValidator())->validate($sanitized));
    }

    /** JSON Schema accepts 5.0 as an integer, while the job metadata only keeps a PHP int. */
    #[Test]
    public function aWholeFloatBecomesAnInteger(): void
    {
        $this->assertSame(['fr-FR' => ['fr-BE' => 5]], (new DialectVariantsValidator())->validate('{"fr-FR":{"fr-BE":5.0}}'));
    }

    #[Test]
    #[DataProvider('nothingToApply')]
    public function anEmptyInputIsNull(mixed $input): void
    {
        $this->assertNull((new DialectVariantsValidator())->validate($input));
    }

    public static function nothingToApply(): array
    {
        return ['null' => [null], 'empty string' => [''], 'empty map' => ['{}'], 'JSON null' => ['null']];
    }

    #[Test]
    public function malformedJsonIsRefused(): void
    {
        $this->expectException(JsonValidatorGenericException::class);
        (new DialectVariantsValidator())->validate('{not valid json}');
    }

    #[Test]
    #[DataProvider('wrongStructures')]
    public function aWrongStructureIsRefused(string $json): void
    {
        $this->expectException(JSONValidatorException::class);
        (new DialectVariantsValidator())->validate($json);
    }

    public static function wrongStructures(): array
    {
        return [
            'list'                    => ['[1]'],
            'entry is a boolean'      => ['{"fr-FR":true}'],
            'entry is a list'         => ['{"fr-FR":["fr-BE"]}'],
            'penalty below the range' => ['{"fr-FR":{"fr-BE":-1}}'],
            'penalty above the range' => ['{"fr-FR":{"fr-BE":101}}'],
            'fractional penalty'      => ['{"fr-FR":{"fr-BE":0.5}}'],
            'penalty as a string'     => ['{"fr-FR":{"fr-BE":"5"}}'],
            'target not a code'       => ['{"french":{}}'],
            'variant not a code'      => ['{"fr-FR":{"belgian":5}}'],
        ];
    }

    #[Test]
    #[DataProvider('wrongLanguages')]
    public function aWrongLanguageIsRefused(string $json, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionCode(400);
        $this->expectExceptionMessage($message);
        (new DialectVariantsValidator())->validate($json);
    }

    public static function wrongLanguages(): array
    {
        return [
            'unsupported target'    => ['{"zz-ZZ":{}}', 'Wrong `dialect_variants` object, language zz-ZZ is not supported'],
            'unsupported variant'   => ['{"fr-FR":{"zz-ZZ":5}}', 'Wrong `dialect_variants` object, language zz-ZZ is not supported'],
            'another base language' => ['{"fr-FR":{"fr-BE":5,"es-MX":5}}', 'Wrong `dialect_variants` object, es-MX is not a variant of fr-FR'],
            'the target itself'     => ['{"fr-FR":{"fr-FR":5}}', 'Wrong `dialect_variants` object, fr-FR cannot be a variant of itself'],
        ];
    }
}
