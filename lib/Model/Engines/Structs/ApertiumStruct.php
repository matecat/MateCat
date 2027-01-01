<?php

/**
 * Created by PhpStorm.
 * User: egomez-prompsit
 * Date: 28/07/15
 * Time: 14.34
 */

namespace Model\Engines\Structs;

use Utils\Engines\Apertium;

/**
 * Class Engine_ApertiumStruct
 *
 * This class contains the default parameters for a Apertium EnginesFactory CREATION
 *
 */
class ApertiumStruct extends EngineStruct
{

    public ?string $description = "Apertium engine";

    public ?string $base_url = "https://api.prompsit.com";

    public ?string $translate_relative_url = "apertiumws/";

    public ?string $contribute_relative_url = "";


    public ?string $class_load = Apertium::class;

    public ?int $google_api_compliant_version = 2;

    public ?int $penalty = 14;

    
    public static function getStruct(): static
    {
        return new static();
    }

}