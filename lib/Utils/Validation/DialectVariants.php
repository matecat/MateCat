<?php

namespace Utils\Validation;

use Exception;
use InvalidArgumentException;
use Matecat\Locales\Languages;

/**
 * The language rules of a `dialect_variants` map, which its JSON schema cannot express.
 *
 * Example: {"fr-FR": {"fr-BE": 5, "fr-CA": 10}, "es-ES": {}}
 */
final class DialectVariants
{
    /**
     * @param Languages $languages
     * @param array<string, array<string, int|float>> $dialectVariants target => (variant => penalty percentage)
     *
     * @throws InvalidArgumentException when a language is not supported, or a variant does not belong to its target
     */
    public static function assertLanguages(Languages $languages, array $dialectVariants): void
    {
        foreach ($dialectVariants as $target => $variants) {
            self::assertSupported($languages, $target);

            foreach (array_keys($variants) as $variant) {
                self::assertSupported($languages, $variant);

                if ($variant === $target) {
                    throw new InvalidArgumentException(
                        'Wrong `dialect_variants` object, ' . $variant . ' cannot be a variant of itself',
                        400
                    );
                }

                if (Languages::convertLanguageToIsoCode($variant) !== Languages::convertLanguageToIsoCode($target)) {
                    throw new InvalidArgumentException(
                        'Wrong `dialect_variants` object, ' . $variant . ' is not a variant of ' . $target,
                        400
                    );
                }
            }
        }
    }

    /**
     * @throws InvalidArgumentException
     */
    private static function assertSupported(Languages $languages, string $language): void
    {
        try {
            $languages->validateLanguage($language);
        } catch (Exception) {
            throw new InvalidArgumentException(
                'Wrong `dialect_variants` object, language ' . $language . ' is not supported',
                400
            );
        }
    }
}
