<?php

namespace Model\Engines\Structs;

use Utils\Engines\YandexTranslate;

/**
 * Class Engine_YandexTranslateStruct
 *
 * This class contains the default parameters for a Yandex.Translate EnginesFactory CREATION
 *
 */
class YandexTranslateStruct extends EngineStruct
{

    public ?string $description = "Yandex.Translate";

    public ?string $base_url = "https://translate.yandex.net/api/v1.5/tr.json";

    public ?string $translate_relative_url = "translate";

    /**
     * @var array<string, mixed>|string|null
     */
    public string|array|null $extra_parameters = [
        'client_secret' => ""
    ];

    public ?string $class_load = YandexTranslate::class;


    public ?int $google_api_compliant_version = 2;

    public ?int $penalty = 14;

    
    public static function getStruct(): static
    {
        return new static();
    }

}
