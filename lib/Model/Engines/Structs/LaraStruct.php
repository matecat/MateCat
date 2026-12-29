<?php

/**
 * Created by PhpStorm.
 * User: domenico
 * Date: 27/07/17
 * Time: 14.54
 */

namespace Model\Engines\Structs;

use Utils\Engines\Lara;

/**
 * Class LaraStruct
 *
 * This class contains the default parameters for a Lara EnginesFactory CREATION
 *
 */
class LaraStruct extends EngineStruct
{

    public ?string $name = 'Lara';

    public ?string $description = "LLM-based machine translation that understands context and learns from previously translated content, delivering high-quality, nuanced translations.";

    public ?string $base_url = "http://Lara";

    public ?string $translate_relative_url = "translate";

    public ?string $contribute_relative_url = "memories/content";

    public ?string $update_relative_url = "memories/content";

    /**
     * @var array<string, mixed>|string|null
     */
    public string|array|null $others = [
        "tmx_import_relative_url" => "memories/content",
        "user_update_activate" => "memories/connect",
    ];

    public ?string $class_load = Lara::class;


    /**
     * @var array<string, mixed>|string|null
     */
    public string|array|null $extra_parameters = [
        'Lara-AccessKeyId' => "",
        'Lara-AccessKeySecret' => "",
    ];

    public ?int $google_api_compliant_version = 2;

    public ?int $penalty = 14;

    
    public static function getStruct(): static
    {
        return new static();
    }
}