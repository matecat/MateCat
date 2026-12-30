<?php

namespace Model\Users\Authentication;

use Controller\API\Commons\Exceptions\ValidationError;
use Defuse\Crypto\Exception\EnvironmentIsBrokenException;
use Exception;
use Model\ConnectedServices\Oauth\OauthTokenEncryption;
use Model\ConnectedServices\Oauth\ProviderUser;
use Random\RandomException;
use TypeError;
use Utils\Session\SessionStore;

/**
 * A provider login waiting for its email address to be confirmed.
 *
 * It lives in the session on purpose: the mailed link only works in the browser that started the
 * login, so opening it proves control of the mailbox and of that browser together.
 */
class PendingOauthLink
{

    /** Shorter than a PHP session (24 minutes by default), which would otherwise expire first. */
    const int TTL_SECONDS = 1200;

    private const string SESSION_KEY = 'pending_oauth_link';

    public function __construct(private readonly SessionStore $session)
    {
    }

    /**
     * Replaces any login already waiting, and returns the token to mail.
     *
     * @throws EnvironmentIsBrokenException
     * @throws RandomException
     * @throws Exception
     * @throws TypeError
     */
    public function store(ProviderUser $remoteUser): string
    {
        $token = bin2hex(random_bytes(32));

        $this->session->set(self::SESSION_KEY, [
            'token_hash' => hash('sha256', $token),
            'expires_at' => time() + self::TTL_SECONDS,
            'user' => [
                ...get_object_vars($remoteUser),
                'authToken' => OauthTokenEncryption::getInstance()->encrypt($remoteUser->authToken),
            ],
        ]);

        return $token;
    }

    /**
     * Trades the mailed token for the login it confirms. Works once.
     *
     * @throws ValidationError
     * @throws Exception
     * @throws TypeError
     */
    public function redeem(string $token): ProviderUser
    {
        $pending = $this->session->get(self::SESSION_KEY);

        if (!is_array($pending) || !hash_equals($pending['token_hash'], hash('sha256', $token))) {
            throw new ValidationError('Confirmation token not found');
        }

        $this->session->remove(self::SESSION_KEY);

        if ($pending['expires_at'] < time()) {
            throw new ValidationError('Confirmation token is too old');
        }

        $remoteUser = new ProviderUser();
        foreach ($pending['user'] as $property => $value) {
            $remoteUser->$property = $value;
        }
        $remoteUser->emailVerified = true;
        $remoteUser->authToken = OauthTokenEncryption::getInstance()->decrypt($remoteUser->authToken) ?? '';

        return $remoteUser;
    }

}
