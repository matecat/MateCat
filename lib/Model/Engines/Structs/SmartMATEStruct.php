<?php

/**
 * Created by PhpStorm.
 * User: domenico
 * Date: 23/02/15
 * Time: 14.54
 */

namespace Model\Engines\Structs;

use Utils\Engines\SmartMATE;

/**
 * Class SmartMATEStruct
 *
 * This class contains the default parameters for a SmartMATE Engine CREATION
 *
 */
class SmartMATEStruct extends EngineStruct
{

    public ?string $description = "SmartMATE engine by Capita";

    public ?string $base_url = "https://api.smartmate.co/translate/api/v2.1";

    public ?string $translate_relative_url = "translate";

    /**
     * @var array<string, mixed>|string|null
     */
    public string|array|null $others = [
        'oauth_url' => 'https://api.smartmate.co/translate/oauth/token'
    ];

    public ?string $contribute_relative_url = "";

    /**
     * @var array<string, mixed>|string|null
     */
    public string|array|null $extra_parameters = [
        'token' => null,
        'token_endlife' => 0,
        'client_id' => "",
        'client_secret' => ""
    ];

    public ?string $class_load = SmartMATE::class;


    public ?int $google_api_compliant_version = 2;

    public ?int $penalty = 14;

    
    public static function getStruct(): static
    {
        return new static();
    }

}