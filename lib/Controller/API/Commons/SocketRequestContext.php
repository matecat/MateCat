<?php

namespace Controller\API\Commons;

use Klein\Request;

/**
 * Reads, from an editor request, the two ids a socket notification about it carries back.
 */
final class SocketRequestContext
{
    /**
     * The tab's id travels in a header: it is the name of the tab's private socket room
     * (contributions, glossary, AI replies), and a DELETE, which has no body, could otherwise carry
     * it only in the query string, which the access logs record. Klein reads headers case-sensitively,
     * so this is the exact name the editor sends.
     */
    public const string CLIENT_ID_HEADER = 'X-Client-Id';

    /** Where editors that predate the header still send the tab's id. */
    public const string CLIENT_ID_PARAM = 'client_id';

    /** The older name some editor requests (comments, contributions) still send the tab's id in. */
    public const string LEGACY_ID_CLIENT_PARAM = 'id_client';

    /**
     * A request parameter, not an `X-Request-Id` header: proxies set and rewrite that one.
     */
    public const string REQUEST_ID_PARAM = 'request_id';

    /** An opaque id the editor chooses: letters, digits and dashes, as a UUID is. */
    private const string REQUEST_ID_PATTERN = '/^[A-Za-z0-9-]{1,64}\z/';

    /**
     * The tab ids node accepts at the handshake (isValidClientId() in nodejs/src/Application.js): the
     * id is used as a room name, so it must not name a user's room (a bare number) or a job room (64
     * uppercase hex characters).
     */
    private const string CLIENT_ID_PATTERN = '/^[A-Za-z0-9-]{1,128}\z/';
    private const string USER_ROOM_PATTERN = '/^\d+\z/';
    private const string JOB_ROOM_PATTERN = '/^[0-9A-F]{64}\z/';

    /**
     * The id of the tab that made the request, from the header, else from the parameter; null when
     * neither is a tab id node would accept.
     *
     * @param string $param the parameter an editor that predates the header sends the id in
     */
    public static function clientId(Request $request, string $param = self::CLIENT_ID_PARAM): ?string
    {
        $fromHeader = $request->headers()->get(self::CLIENT_ID_HEADER);
        $clientId = is_string($fromHeader) && $fromHeader !== '' ? $fromHeader : $request->param($param);

        return self::isTabId($clientId) ? $clientId : null;
    }

    /**
     * @phpstan-assert-if-true string $clientId
     */
    private static function isTabId(mixed $clientId): bool
    {
        return is_string($clientId)
            && preg_match(self::CLIENT_ID_PATTERN, $clientId) === 1
            && preg_match(self::USER_ROOM_PATTERN, $clientId) !== 1
            && preg_match(self::JOB_ROOM_PATTERN, $clientId) !== 1;
    }

    /**
     * The id the editor gave this request, so it can match the completion of a bulk action to the
     * request that started it. It reaches every tab on the job, so anything but a plain token is
     * dropped.
     */
    public static function requestId(Request $request): ?string
    {
        $requestId = $request->param(self::REQUEST_ID_PARAM);

        return is_string($requestId) && preg_match(self::REQUEST_ID_PATTERN, $requestId) === 1 ? $requestId : null;
    }
}
