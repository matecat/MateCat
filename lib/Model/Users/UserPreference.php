<?php

namespace Model\Users;

use stdClass;

/**
 * The user_metadata keys a user can write through `PUT /api/v2|v3/user/metadata`: the editor
 * settings, each with the value a profile shows until the user picks one.
 *
 * Every other key in user_metadata is written by the server. Example: `oauth_provider` is set at
 * sign-in, and `Utils\Engines\Lara` when the user adds a Lara engine.
 */
enum UserPreference: string
{
    case AI_ASSISTANT = 'ai_assistant';
    case CHARACTER_COUNTER = 'character_counter';
    case CROSS_LANGUAGE_MATCHES = 'cross_language_matches';
    case DICTATION = 'dictation';
    case GUESS_TAGS = 'guess_tags';
    case LEXIQA = 'lexiqa';
    case SHOW_WHITESPACE = 'show_whitespace';

    /**
     * The value used while the user has not stored one. Example: GUESS_TAGS is on (1) by default.
     */
    public function defaultValue(): int|stdClass
    {
        return match ($this) {
            self::AI_ASSISTANT, self::CHARACTER_COUNTER, self::DICTATION, self::SHOW_WHITESPACE => 0,
            self::GUESS_TAGS, self::LEXIQA => 1,
            self::CROSS_LANGUAGE_MATCHES => new stdClass(),
        };
    }
}
