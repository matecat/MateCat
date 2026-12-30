<?php

namespace Matecat\Core\Utils\Email;

use Matecat\TestHelpers\AbstractTest;
use Model\ConnectedServices\Oauth\ProviderUser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use Utils\Email\OauthLinkEmail;
use Utils\Registry\AppConfig;

class OauthLinkEmailTest extends AbstractTest
{
    private static function remoteUser(string $provider): ProviderUser
    {
        $remoteUser = new ProviderUser();
        $remoteUser->provider = $provider;
        $remoteUser->email = 'jane@example.org';
        $remoteUser->name = 'Chosen by the provider account';

        return $remoteUser;
    }

    /** @return array<string, array{string, string}> */
    public static function providers(): array
    {
        return [
            'google' => ['google', 'Google'],
            'github' => ['github', 'GitHub'],
            'linkedin' => ['linkedin', 'LinkedIn'],
            'microsoft' => ['microsoft', 'Microsoft'],
            'facebook' => ['facebook', 'Facebook'],
            'unknown' => ['other', 'other'],
        ];
    }

    #[Test]
    #[DataProvider('providers')]
    public function namesTheProviderAndNothingTheAccountChose(string $provider, string $label): void
    {
        $email = new OauthLinkEmail(self::remoteUser($provider), 'token-1');
        $variables = (new ReflectionMethod($email, '_getTemplateVariables'))->invoke($email);

        $this->assertSame(['provider', 'confirmation_url'], array_keys($variables));
        $this->assertSame($label, $variables['provider']);
        $this->assertStringEndsWith('/api/app/user/oauth_link/token-1', $variables['confirmation_url']);
    }

    #[Test]
    public function usesTheReturnPathAsSender(): void
    {
        $email = new OauthLinkEmail(self::remoteUser('google'), 'token-1');
        $conf = (new ReflectionMethod($email, '_getDefaultMailConf'))->invoke($email);

        $this->assertSame(
            [AppConfig::$MAILER_RETURN_PATH, AppConfig::$MAILER_RETURN_PATH, AppConfig::$MAILER_RETURN_PATH],
            [$conf['from'], $conf['sender'], $conf['returnPath']]
        );
    }
}
