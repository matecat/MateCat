<?php

namespace Model\Engines\Structs;

use Utils\Engines\DeepL;

class DeepLStruct extends EngineStruct
{
    public ?string $name = 'DeepL';

    public ?string $description = "DeepL - Accurate translations for individuals and teams.";

    public ?string $base_url = "https://api.deepl.com";

    public ?string $translate_relative_url = "v1/translate";

    /**
     * @var array<string, mixed>|string|null
     */
    public string|array|null $others = [
        "relative_glossaries_url" => "glossaries",
    ];

    /**
     * @var array<string, mixed>|string|null
     */
    public string|array|null $extra_parameters = [
        'DeepL-Auth-Key' => "",
    ];

    public ?string $class_load = DeepL::class;

    public ?int $penalty = 15; // to get 85% matches

    public static function getStruct(): static
    {
        return new static();
    }
}