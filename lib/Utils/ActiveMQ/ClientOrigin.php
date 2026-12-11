<?php

namespace Utils\ActiveMQ;

/**
 * Turns the id of the browser tab that started an action into the value a socket notification
 * carries to tell that tab its own action apart.
 *
 * The raw id never goes out. It is the name of the tab's private socket room — contributions,
 * glossary and AI replies are delivered there — so broadcasting it to every tab on a job would let
 * anyone on the job join that room and read them. The tab compares the hash with the hash of its own
 * id instead: sha256, hex-encoded, the same digest the browser's SubtleCrypto produces.
 */
final class ClientOrigin
{
    /**
     * @param string|null $clientId the id the tab sent with its request, if any
     *
     * @return string|null the hex sha256 of the id, or null when the request named no tab
     */
    public static function fromClientId(?string $clientId): ?string
    {
        if ($clientId === null || $clientId === '') {
            return null;
        }

        return hash('sha256', $clientId);
    }
}
