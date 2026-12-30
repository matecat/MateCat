<?php

namespace Matecat\Core\Model\ConnectedServices\Oauth\Microsoft;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use League\OAuth2\Client\Token\AccessToken;
use Matecat\TestHelpers\AbstractTest;
use Model\ConnectedServices\Oauth\Microsoft\MicrosoftProvider;
use Model\ConnectedServices\Oauth\UnidentifiedAccountException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Unt\OAuth2\Client\Provider\MicrosoftProvider as MicProvider;
use Utils\Registry\AppConfig;

/**
 * The library client is final, so the seam is its HTTP client.
 */
class TestableMicrosoftProvider extends MicrosoftProvider
{
    /** @param array<string, mixed> $graphUser */
    public function __construct(private readonly array $graphUser)
    {
        parent::__construct();
    }

    public function getClient(?string $redirectUrl = null): MicProvider
    {
        $handler = new MockHandler([
            new Response(200, ['Content-Type' => 'application/json'], json_encode($this->graphUser, JSON_THROW_ON_ERROR)),
        ]);

        return new MicProvider(
            ['clientId' => 'id', 'clientSecret' => 'secret', 'redirectUri' => 'http://localhost'],
            ['httpClient' => new Client(['handler' => HandlerStack::create($handler)])]
        );
    }
}

class MicrosoftProviderTest extends AbstractTest
{
    protected function setUp(): void
    {
        parent::setUp();
        AppConfig::$MICROSOFT_OAUTH_CLIENT_ID = 'test-ms-id';
        AppConfig::$MICROSOFT_OAUTH_CLIENT_SECRET = 'test-ms-secret';
        AppConfig::$MICROSOFT_OAUTH_REDIRECT_URL = 'http://localhost/ms/callback';
    }

    #[Test]
    public function providerName(): void
    {
        $this->assertSame('microsoft', MicrosoftProvider::PROVIDER_NAME);
    }

    #[Test]
    public function getClientReturnsMicProviderInstance(): void
    {
        $provider = new MicrosoftProvider();
        $client = $provider->getClient();

        $this->assertInstanceOf(MicProvider::class, $client);
    }

    #[Test]
    public function getClientUsesCustomRedirectUrl(): void
    {
        $provider = new MicrosoftProvider();
        $client = $provider->getClient('http://custom/callback');

        $this->assertInstanceOf(MicProvider::class, $client);
    }

    #[Test]
    public function getClientThrowsWhenClientIdNotConfigured(): void
    {
        AppConfig::$MICROSOFT_OAUTH_CLIENT_ID = null;

        $provider = new MicrosoftProvider();

        $this->expectException(\InvalidArgumentException::class);
        $provider->getClient();
    }

    #[Test]
    public function getAuthorizationUrlReturnsMicrosoftUrl(): void
    {
        $provider = new MicrosoftProvider('http://localhost/ms/callback');
        $url = $provider->getAuthorizationUrl('csrf-token');

        $this->assertStringContainsString('microsoft', $url);
        $this->assertStringContainsString('csrf-token', $url);
    }

    private const string PERSONAL_TENANT = '9188040d-6c67-4c5b-b112-36a304b66dad';
    private const string WORK_TENANT = '11111111-2222-3333-4444-555555555555';

    /** @param array<string, mixed>|null $claims */
    private function tokenWithClaims(?array $claims): AccessToken
    {
        $options = ['access_token' => 'ms-token'];

        if ($claims !== null) {
            $payload = rtrim(strtr(base64_encode(json_encode($claims, JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
            $options['id_token'] = "header.$payload.signature";
        }

        return new AccessToken($options);
    }

    /** @return array<string, mixed> */
    private static function graphUser(?string $mail, ?string $principalName): array
    {
        return [
            'id' => 'object-id',
            'displayName' => 'Jane Doe',
            'givenName' => 'Jane',
            'surname' => 'Doe',
            'mail' => $mail,
            'userPrincipalName' => $principalName,
        ];
    }

    /** @return array<string, array{?string, ?string, string, string, bool}> */
    public static function addresses(): array
    {
        return [
            'same domain' => ['jane.doe@contoso.com', 'jdoe@contoso.com', self::WORK_TENANT, 'jane.doe@contoso.com', true],
            'same domain, other case' => ['jane@Contoso.com', 'jdoe@contoso.COM', self::WORK_TENANT, 'jane@Contoso.com', true],
            'no mail' => [null, 'jdoe@contoso.com', self::WORK_TENANT, 'jdoe@contoso.com', true],
            'personal account on another domain' => ['jane@example.org', 'outlook_1234@outlook.com', self::PERSONAL_TENANT, 'jane@example.org', true],
            'other domain' => ['jane@example.org', 'jdoe@contoso.com', self::WORK_TENANT, 'jane@example.org', false],
            'domain differing by its first letter' => ['jane@acontoso.com', 'jdoe@bcontoso.com', self::WORK_TENANT, 'jane@acontoso.com', false],
            'subdomain' => ['jane@mail.contoso.com', 'jdoe@contoso.com', self::WORK_TENANT, 'jane@mail.contoso.com', false],
            'domain in the local part' => ['jane@example.org', '"@example.org"@contoso.com', self::WORK_TENANT, 'jane@example.org', false],
            'guest with mail' => ['jane@example.org', 'jane_example.org#EXT#@contoso.com', self::WORK_TENANT, 'jane@example.org', false],
            'guest without mail' => [null, 'jane_example.org#EXT#@contoso.com', self::WORK_TENANT, '', false],
            'no address at all' => [null, null, self::WORK_TENANT, '', false],
            'personal account without an address' => [null, null, self::PERSONAL_TENANT, '', false],
            'no principal name' => ['jane@example.org', null, self::WORK_TENANT, 'jane@example.org', false],
        ];
    }

    #[Test]
    #[DataProvider('addresses')]
    public function getResourceOwnerSaysWhetherTheAddressIsVerified(?string $mail, ?string $principalName, string $tenant, string $email, bool $verified): void
    {
        $user = (new TestableMicrosoftProvider(self::graphUser($mail, $principalName)))
            ->getResourceOwner($this->tokenWithClaims(['tid' => $tenant, 'oid' => 'object-1']));

        $this->assertSame($email, $user->email);
        $this->assertSame($verified, $user->emailVerified);
        $this->assertSame($tenant, $user->issuer);
        $this->assertSame('object-1', $user->subject);
        $this->assertSame('Jane', $user->name);
        $this->assertSame('Doe', $user->lastName);
        $this->assertSame('ms-token', $user->authToken);
        $this->assertSame('microsoft', $user->provider);
        $this->assertNull($user->picture);
    }

    /** @return array<string, array{?string, ?string, ?array<string, mixed>, string}> */
    public static function refusedAccounts(): array
    {
        return [
            'no ID token' => ['jdoe@contoso.com', 'jdoe@contoso.com', null, 'ID token is missing'],
            'no tenant' => ['jdoe@contoso.com', 'jdoe@contoso.com', ['tid' => null, 'oid' => 'object-1'], 'ID token is missing'],
            'no object id' => ['jdoe@contoso.com', 'jdoe@contoso.com', ['tid' => self::WORK_TENANT], 'no object id'],
            'empty object id' => ['jdoe@contoso.com', 'jdoe@contoso.com', ['tid' => self::WORK_TENANT, 'oid' => ''], 'no object id'],
        ];
    }

    /** @param array<string, mixed>|null $claims */
    #[Test]
    #[DataProvider('refusedAccounts')]
    public function getResourceOwnerRefusesAccountItCannotIdentify(?string $mail, ?string $principalName, ?array $claims, string $message): void
    {
        $provider = new TestableMicrosoftProvider(self::graphUser($mail, $principalName));

        $this->expectException(UnidentifiedAccountException::class);
        $this->expectExceptionCode(403);
        $this->expectExceptionMessage($message);

        $provider->getResourceOwner($this->tokenWithClaims($claims));
    }
}
