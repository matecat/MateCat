<?php

namespace Model\ConnectedServices\Oauth\Github;

use GuzzleHttp\Exception\GuzzleException;
use League\OAuth2\Client\Provider\AbstractProvider;
use League\OAuth2\Client\Provider\Exception\IdentityProviderException;
use League\OAuth2\Client\Provider\Github;
use League\OAuth2\Client\Token\AccessToken;
use UnexpectedValueException;

final class GithubFinal extends Github
{

    /**
     * Resolves the email against the list of addresses GitHub holds for the user, which is the only
     * place where GitHub says whether an address is verified.
     *
     * The address on the public profile, or the first of the list when the profile has none, wins when
     * it is verified: it is the one users have been signing in with. Otherwise the verified primary
     * address is used. `email` is null when neither exists.
     *
     * @param AccessToken $token
     *
     * @return array<string, mixed>
     * @throws GuzzleException
     * @throws IdentityProviderException
     * @throws UnexpectedValueException
     */
    protected function fetchResourceOwnerDetails(AccessToken $token): array
    {
        // Not parent::, which would replace a missing email with the first address of the list.
        $details = AbstractProvider::fetchResourceOwnerDetails($token);

        $request = $this->getAuthenticatedRequest(
            self::METHOD_GET,
            $this->getResourceOwnerDetailsUrl($token) . '/emails?per_page=100',
            $token
        );

        $addresses = $this->getParsedResponse($request);

        $details['email'] = $this->selectVerifiedEmail(
            is_array($addresses) ? $addresses : [],
            $details['email'] ?? null
        );

        return $details;
    }

    /**
     * @param array<mixed> $addresses
     */
    private function selectVerifiedEmail(array $addresses, ?string $profileEmail): ?string
    {
        $primary = null;
        $preferred = $profileEmail ?? $addresses[0]['email'] ?? null;

        foreach ($addresses as $address) {
            if (!is_array($address) || ($address['verified'] ?? false) !== true || !is_string($address['email'] ?? null)) {
                continue;
            }

            if (is_string($preferred) && strcasecmp($address['email'], $preferred) === 0) {
                return $preferred;
            }

            if (($address['primary'] ?? false) === true) {
                $primary = $address['email'];
            }
        }

        return $primary;
    }

}
