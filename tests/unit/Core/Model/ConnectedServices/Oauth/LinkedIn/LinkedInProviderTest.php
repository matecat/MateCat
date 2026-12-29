<?php

namespace Matecat\Core\Model\ConnectedServices\Oauth\LinkedIn;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use League\OAuth2\Client\Token\AccessToken;
use Matecat\TestHelpers\AbstractTest;
use Model\ConnectedServices\Oauth\LinkedIn\LinkedinFinal;
use Model\ConnectedServices\Oauth\LinkedIn\LinkedInProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use TypeError;
use Utils\Registry\AppConfig;

class LinkedInProviderTest extends AbstractTest
{
    protected function setUp(): void
    {
        parent::setUp();
        AppConfig::$LINKEDIN_OAUTH_CLIENT_ID = 'test-li-id';
        AppConfig::$LINKEDIN_OAUTH_CLIENT_SECRET = 'test-li-secret';
        AppConfig::$LINKEDIN_OAUTH_REDIRECT_URL = 'http://localhost/li/callback';
    }

    #[Test]
    public function providerName(): void
    {
        $this->assertSame('linkedin', LinkedInProvider::PROVIDER_NAME);
    }

    #[Test]
    public function getClientReturnsLinkedinFinalInstance(): void
    {
        $provider = new LinkedInProvider();
        $client = $provider->getClient();

        $this->assertInstanceOf(LinkedinFinal::class, $client);
    }

    #[Test]
    public function getClientUsesCustomRedirectUrl(): void
    {
        $provider = new LinkedInProvider();
        $client = $provider->getClient('http://custom/callback');

        $this->assertInstanceOf(LinkedinFinal::class, $client);
    }

    #[Test]
    public function getAuthorizationUrlReturnsLinkedInUrl(): void
    {
        $provider = new LinkedInProvider('http://localhost/li/callback');
        $url = $provider->getAuthorizationUrl('csrf-token');

        $this->assertStringContainsString('linkedin.com', $url);
        $this->assertStringContainsString('csrf-token', $url);
    }

    /** @param array<string, mixed> $userinfo */
    private function providerAnswering(array $userinfo): LinkedInProvider
    {
        return new class($userinfo) extends LinkedInProvider {
            /** @param array<string, mixed> $userinfo */
            public function __construct(private readonly array $userinfo)
            {
                parent::__construct();
            }

            public function getClient(?string $redirectUrl = null): LinkedinFinal
            {
                $handler = new MockHandler([
                    new Response(200, ['Content-Type' => 'application/json'], json_encode($this->userinfo, JSON_THROW_ON_ERROR)),
                ]);

                return new LinkedinFinal(
                    ['clientId' => 'id', 'clientSecret' => 'secret', 'redirectUri' => 'http://localhost'],
                    ['httpClient' => new Client(['handler' => HandlerStack::create($handler)])]
                );
            }
        };
    }

    /** @return array<string, array{mixed, bool}> */
    public static function verifiedFlags(): array
    {
        return ['true' => [true, true], 'text true' => ['true', true], 'false' => [false, false], 'text false' => ['false', false], 'absent' => [null, false]];
    }

    #[Test]
    #[DataProvider('verifiedFlags')]
    public function getResourceOwnerReadsTheVerifiedFlag(mixed $flag, bool $verified): void
    {
        $user = $this->providerAnswering(['sub' => 'li-1', 'email' => 'jane@example.org', 'given_name' => 'Jane', 'email_verified' => $flag])
            ->getResourceOwner(new AccessToken(['access_token' => 'li-token']));

        $this->assertSame('jane@example.org', $user->email);
        $this->assertSame('li-1', $user->subject);
        $this->assertSame('linkedin', $user->provider);
        $this->assertSame($verified, $user->emailVerified);
    }

    #[Test]
    public function getResourceOwnerRequiresTheMemberId(): void
    {
        $this->expectException(TypeError::class);
        $this->expectExceptionMessage('sub is required');

        $this->providerAnswering(['email' => 'jane@example.org', 'given_name' => 'Jane'])
            ->getResourceOwner(new AccessToken(['access_token' => 'li-token']));
    }
}
