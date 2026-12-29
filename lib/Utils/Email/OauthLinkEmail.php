<?php

namespace Utils\Email;

use Exception;
use Model\ConnectedServices\Oauth\ProviderUser;
use Throwable;
use Utils\Registry\AppConfig;
use Utils\Url\CanonicalRoutes;

/**
 * Asks the owner of a mailbox to confirm a provider login that names their address.
 *
 * The recipient may have nothing to do with the login, so nothing the provider account chose for
 * itself, such as its name, appears in the message.
 */
class OauthLinkEmail extends AbstractEmail
{

    private const array PROVIDER_LABELS = [
        'google' => 'Google',
        'github' => 'GitHub',
        'linkedin' => 'LinkedIn',
        'microsoft' => 'Microsoft',
        'facebook' => 'Facebook',
    ];

    protected ?string $title = 'Confirm your email address';

    public function __construct(private readonly ProviderUser $remoteUser, private readonly string $token)
    {
        $this->_setLayout('skeleton.html');
        $this->_setTemplate('Signup/oauth_link_content.html');
    }

    /**
     * @throws Throwable
     */
    public function send(): void
    {
        $this->sendTo($this->remoteUser->email);
    }

    /**
     * @return array<string, mixed>
     * @throws Exception
     */
    protected function _getTemplateVariables(): array
    {
        return [
            'provider' => self::PROVIDER_LABELS[$this->remoteUser->provider] ?? $this->remoteUser->provider,
            'confirmation_url' => CanonicalRoutes::oauthLinkConfirmation($this->token),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function _getDefaultMailConf(): array
    {
        $mailConf = parent::_getDefaultMailConf();

        $mailConf['from'] = AppConfig::$MAILER_RETURN_PATH;
        $mailConf['sender'] = AppConfig::$MAILER_RETURN_PATH;
        $mailConf['returnPath'] = AppConfig::$MAILER_RETURN_PATH;

        return $mailConf;
    }

}
