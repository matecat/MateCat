<?php

namespace Model\ConnectedServices\Oauth\Microsoft;

use GuzzleHttp\Exception\GuzzleException;
use InvalidArgumentException;
use League\OAuth2\Client\Provider\Exception\IdentityProviderException;
use League\OAuth2\Client\Token\AccessToken;
use Model\ConnectedServices\Oauth\AbstractProvider;
use Model\ConnectedServices\Oauth\ProviderUser;
use Model\ConnectedServices\Oauth\UnidentifiedAccountException;
use Throwable;
use TypeError;
use UnexpectedValueException;
use Unt\OAuth2\Client\Provider\MicrosoftProvider as MicProvider;
use Unt\OAuth2\Client\Provider\MicrosoftResourceOwner;
use Unt\OAuth2\Client\Token\IdToken;
use Utils\Registry\AppConfig;

class MicrosoftProvider extends AbstractProvider
{

    const string PROVIDER_NAME = 'microsoft';

    /**
     * The tenant every personal Microsoft account belongs to.
     * @see https://learn.microsoft.com/en-us/entra/identity-platform/id-token-claims-reference
     */
    private const string PERSONAL_ACCOUNTS_TENANT = '9188040d-6c67-4c5b-b112-36a304b66dad';

    /**
     * @param string|null $redirectUrl
     *
     * @return MicProvider
     * @throws InvalidArgumentException
     */
    public function getClient(?string $redirectUrl = null): MicProvider
    {
        return new MicProvider([
            'clientId' => AppConfig::$MICROSOFT_OAUTH_CLIENT_ID ?? throw new InvalidArgumentException('MICROSOFT_OAUTH_CLIENT_ID not configured'),
            'clientSecret' => AppConfig::$MICROSOFT_OAUTH_CLIENT_SECRET ?? throw new InvalidArgumentException('MICROSOFT_OAUTH_CLIENT_SECRET not configured'),
            'redirectUri' => $redirectUrl ?? AppConfig::$MICROSOFT_OAUTH_REDIRECT_URL ?? throw new InvalidArgumentException('MICROSOFT_OAUTH_REDIRECT_URL not configured'),
        ]);
    }

    /**
     * @param string $csrfTokenState *
     *
     * @return string
     * @throws InvalidArgumentException
     */
    public function getAuthorizationUrl(string $csrfTokenState): string
    {
        $options = [
            'state' => $csrfTokenState,
            'scope' => array_merge(
                ['openid', 'profile', 'email'],
                ['User.Read']
            )
        ];

        $microsoftClient = $this->getClient($this->redirectUrl);

        return $microsoftClient->getAuthorizationUrl($options);
    }

    /**
     * @param string $code
     *
     * @return AccessToken
     * @throws IdentityProviderException
     * @throws GuzzleException
     * @throws InvalidArgumentException
     * @throws UnexpectedValueException
     */
    public function getAccessTokenFromAuthCode(string $code): AccessToken
    {
        $microsoftClient = $this->getClient($this->redirectUrl);

        /** @var AccessToken $token */
        $token = $microsoftClient->getAccessToken('authorization_code', [
            'code' => $code
        ]);

        return $token;
    }

    /**
     * @param AccessToken $token
     *
     * @return ProviderUser
     * @throws GuzzleException
     * @throws IdentityProviderException
     * @throws UnexpectedValueException
     * @throws TypeError
     * @throws InvalidArgumentException
     * @throws UnidentifiedAccountException
     */
    public function getResourceOwner(AccessToken $token): ProviderUser
    {
        $microsoftClient = $this->getClient($this->redirectUrl);
        /** @var MicrosoftResourceOwner $fetched */
        $fetched = $microsoftClient->getResourceOwner($token);
        $claims = $this->getClaims($microsoftClient, $token);

        $user = new ProviderUser();
        $user->email = $this->getEmail($fetched);
        $user->emailVerified = $this->isEmailVerified($user->email, $fetched, $claims->tenantId);
        $user->issuer = $claims->tenantId;
        $user->subject = $this->getObjectId($claims);
        $user->name = $fetched->getGivenName() ?? $fetched->getDisplayName() ?? throw new TypeError('Microsoft OAuth: name is required');
        $user->lastName = $fetched->getSurname();
        $user->picture = null; // profile picture is not publicly accessible
        $user->authToken = (string)$token;
        $user->provider = self::PROVIDER_NAME;

        return $user;
    }

    private function getEmail(MicrosoftResourceOwner $owner): string
    {
        $email = $owner->getEmail() ?? '';

        // A guest's principal name embeds the address of another tenant: it is not a mailbox.
        return str_contains($email, '#EXT#') ? '' : $email;
    }

    /**
     * Microsoft vouches for the email in two cases: the account is a personal one, or the address is
     * on the domain of the user principal name, which a tenant must have verified.
     */
    private function isEmailVerified(string $email, MicrosoftResourceOwner $owner, string $tenantId): bool
    {
        return $email !== '' && (
            $tenantId === self::PERSONAL_ACCOUNTS_TENANT
            || $this->domainOf($email) === $this->domainOf($owner->toArray()['userPrincipalName'] ?? '')
        );
    }

    /**
     * @throws UnidentifiedAccountException
     */
    private function getClaims(MicProvider $client, AccessToken $token): IdToken
    {
        try {
            return $client->getIdTokenClaims($token);
        } catch (Throwable) {
            throw new UnidentifiedAccountException('Microsoft OAuth: the ID token is missing or carries no tenant');
        }
    }

    /**
     * The id of the account inside its tenant.
     *
     * @throws UnidentifiedAccountException
     */
    private function getObjectId(IdToken $claims): string
    {
        $objectId = $claims->fullPayload['oid'] ?? null;

        if (!is_string($objectId) || $objectId === '') {
            throw new UnidentifiedAccountException('Microsoft OAuth: the ID token carries no object id');
        }

        return $objectId;
    }

    private function domainOf(string $address): string
    {
        return strtolower(substr((string)strrchr($address, '@'), 1));
    }
}
