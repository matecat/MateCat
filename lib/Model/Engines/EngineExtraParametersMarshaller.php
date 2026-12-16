<?php

namespace Model\Engines;

use Model\Engines\Structs\EngineStruct;

/**
 * Turns an engine's stored `extra_parameters` into what a client may see.
 *
 * The column holds each engine's credentials next to its public settings, and every response that
 * serializes an engine reads it through here. A key listed in SECRET_KEYS never leaves the server;
 * everything else passes through. When an engine gains a credential key, add it here.
 */
final class EngineExtraParametersMarshaller
{
    /**
     * Matched by key name across every engine type: `EngineDAO::read()` hydrates the base
     * EngineStruct, so the engine class is not known here.
     */
    private const array SECRET_KEYS = [
        'DeepL-Auth-Key',      // DeepL
        'client_id',           // SmartMATE
        'client_secret',       // Google Translate, Yandex, SmartMATE
        'token',               // SmartMATE OAuth access token
        'token_endlife',       // SmartMATE OAuth access token expiry
        'apikey',              // Intento
        'providerkey',         // Intento, the customer's own provider credentials
        'Lara-AccessKeyId',    // Lara
        'Lara-AccessKeySecret',// Lara
        'MMT-License',         // ModernMT, left on Lara engines where the removal migration has not run
    ];

    /**
     * @return array<string, mixed>
     */
    public static function toPublic(EngineStruct $engine): array
    {
        $extra = $engine->getExtraParamsAsArray();

        if (!is_array($extra)) {
            return [];
        }

        return array_diff_key($extra, array_flip(self::SECRET_KEYS));
    }
}
