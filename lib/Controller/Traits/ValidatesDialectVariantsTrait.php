<?php

namespace Controller\Traits;

use Exception;
use InvalidArgumentException;
use Matecat\Locales\Languages;
use Utils\Validation\DialectVariants;
use Utils\Validator\JSONSchema\Errors\JSONValidatorException;
use Utils\Validator\JSONSchema\Errors\JsonValidatorGenericException;
use Utils\Validator\JSONSchema\JSONValidator;
use Utils\Validator\JSONSchema\JSONValidatorObject;

trait ValidatesDialectVariantsTrait
{
    /**
     * Validate the `dialect_variants` param: for each target language, the variants to search and the
     * penalty percentage of each. An empty entry means "exact language only".
     *
     * Example: {"fr-FR": {"fr-BE": 5, "fr-CA": 10}, "es-ES": {}}
     *
     * @param Languages $lang_handler
     * @param mixed $dialect_variants Raw input (typically a string from the HTTP request)
     *
     * @return array<string, array<string, int>>|null null if the input is empty
     *
     * @throws InvalidArgumentException If a language is not supported, or a variant does not belong to its target
     * @throws JSONValidatorException If JSON structure is invalid
     * @throws JsonValidatorGenericException If JSON is malformed
     * @throws Exception
     */
    private function validateDialectVariantsParam(Languages $lang_handler, mixed $dialect_variants = null): ?array
    {
        if (empty($dialect_variants)) {
            return null;
        }

        $jsonValidatorObject = new JSONValidatorObject(trim(html_entity_decode($dialect_variants)));
        (new JSONValidator('dialect_variants.json', true))->validate($jsonValidatorObject);

        $decoded = $jsonValidatorObject->getValue(true);

        if (empty($decoded)) {
            return null;
        }

        DialectVariants::assertLanguages($lang_handler, $decoded);

        // JSON Schema counts 5.0 as an integer, but the job metadata only accepts a PHP int
        return array_map(fn(array $variants): array => array_map(intval(...), $variants), $decoded);
    }
}
