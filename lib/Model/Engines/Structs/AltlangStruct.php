<?php

/**
 * Created by PhpStorm.
 * User: egomez-prompsit
 * Date: 28/07/15
 * Time: 14.34
 */

namespace Model\Engines\Structs;

use Utils\Engines\Altlang;

/**
 * Class Engine_AltlangStruct
 *
 * This class contains the default parameters for an Altlang EnginesFactory CREATION
 *
 */
class AltlangStruct extends EngineStruct
{

    public ?string $description = "AltLang engine";

    public ?string $base_url = "https://api2.prompsit.com";

    public ?string $translate_relative_url = "wsprompsit/";

    public ?string $contribute_relative_url = "";


    public ?string $class_load = Altlang::class;

    public ?int $google_api_compliant_version = 2;

    public ?int $penalty = 14;

    
    public static function getStruct(): static
    {
        return new static();
    }

}