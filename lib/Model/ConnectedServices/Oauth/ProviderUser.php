<?php

namespace Model\ConnectedServices\Oauth;

class ProviderUser
{

    public string $name = "";
    public ?string $lastName = "";

    /**
     * Empty when the provider gives no address that can be used.
     */
    public string $email = "";

    public string $authToken = "";
    public ?string $picture = null;
    public string $provider = "";

    /**
     * Whether the provider vouches that the user controls $email. False unless a provider says so.
     */
    public bool $emailVerified = false;

    /**
     * The user's id at the provider. It never changes, unlike the email.
     */
    public string $subject = "";

    /**
     * What $subject is unique within, for the providers where that is not the provider itself.
     */
    public string $issuer = "";

}
