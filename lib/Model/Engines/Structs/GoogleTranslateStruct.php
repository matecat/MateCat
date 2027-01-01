<?php
/**
 * Created by PhpStorm.
 * User: vincenzoruffa
 * Date: 28/12/2017
 * Time: 12:06
 */

namespace Model\Engines\Structs;

use Utils\Engines\GoogleTranslate;

/**
 * Class GoogleTranslateStruct
 *
 * This class contains the default parameters for a Google Translate EnginesFactory CREATION
 *
 */
class GoogleTranslateStruct extends EngineStruct
{

    public ?string $description = "Google Translate";

    public ?string $base_url = "https://translation.googleapis.com";

    public ?string $translate_relative_url = "language/translate/v2";

    /**
     * @var array<string, mixed>|string|null
     */
    public string|array|null $extra_parameters = [
        'client_secret' => ""
    ];

    public ?string $class_load = GoogleTranslate::class;


    public ?int $google_api_compliant_version = 2;

    public ?int $penalty = 14;

    
    public static function getStruct(): static
    {
        return new static();
    }

}
