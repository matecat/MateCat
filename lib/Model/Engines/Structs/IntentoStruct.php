<?php

namespace Model\Engines\Structs;

use Utils\Engines\Intento;

/**
 * Class Engine_IntentoStruct
 *
 * This class contains the default parameters for a Intento EnginesFactory CREATION
 *
 */
class IntentoStruct extends EngineStruct
{

    public ?string $description = "Intento";

    public ?string $base_url = "https://api.inten.to/ai/text";

    public ?string $translate_relative_url = "translate";

    /**
     * @var array<string, mixed>|string|null
     */
    public string|array|null $extra_parameters = [
        'apikey' => "",
        'provider' => "",
        'providerkey' => "",
        'providercategory' => ""
    ];

    public ?string $class_load = Intento::class;


    public ?int $google_api_compliant_version = 2;

    
    public static function getStruct(): static
    {
        return new static();
    }

}
