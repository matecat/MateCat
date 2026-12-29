<?php

namespace Matecat\Core\Model\Users\Authentication;

use Controller\API\Commons\Exceptions\ValidationError;
use Matecat\TestHelpers\AbstractTest;
use Model\ConnectedServices\Oauth\OauthTokenEncryption;
use Model\ConnectedServices\Oauth\ProviderUser;
use Model\Users\Authentication\PendingOauthLink;
use PHPUnit\Framework\Attributes\Test;
use ReflectionProperty;
use Utils\Session\ArraySessionStore;

class PendingOauthLinkTest extends AbstractTest
{
    private ArraySessionStore $session;
    private PendingOauthLink $pending;

    protected function setUp(): void
    {
        parent::setUp();

        $encryption = $this->createStub(OauthTokenEncryption::class);
        $encryption->method('encrypt')->willReturnCallback(strrev(...));
        $encryption->method('decrypt')->willReturnCallback(strrev(...));
        (new ReflectionProperty(OauthTokenEncryption::class, 'instance'))->setValue(null, $encryption);

        $this->session = new ArraySessionStore();
        $this->pending = new PendingOauthLink($this->session);
    }

    protected function tearDown(): void
    {
        (new ReflectionProperty(OauthTokenEncryption::class, 'instance'))->setValue(null, null);
        parent::tearDown();
    }

    private function remoteUser(): ProviderUser
    {
        $remoteUser = new ProviderUser();
        $remoteUser->provider = 'microsoft';
        $remoteUser->issuer = 'tenant';
        $remoteUser->subject = 'subject';
        $remoteUser->email = 'jane@example.org';
        $remoteUser->name = 'Jane';
        $remoteUser->lastName = 'Doe';
        $remoteUser->picture = 'https://example.org/p.png';
        $remoteUser->authToken = 'access-token';

        return $remoteUser;
    }

    private function assertRefused(string $token, string $message): void
    {
        try {
            $this->pending->redeem($token);
            $this->fail('The token was accepted');
        } catch (ValidationError $error) {
            $this->assertStringContainsString($message, $error->getMessage());
        }
    }

    #[Test]
    public function returnsTheSameLoginWithItsEmailVerifiedAndOnlyOnce(): void
    {
        $token = $this->pending->store($this->remoteUser());
        $this->assertSame(64, strlen($token));

        $expected = $this->remoteUser();
        $expected->emailVerified = true;
        $this->assertEquals($expected, $this->pending->redeem($token));

        $this->assertRefused($token, 'not found');
    }

    #[Test]
    public function keepsNeitherTokenInClear(): void
    {
        $token = $this->pending->store($this->remoteUser());
        $stored = serialize($this->session->get('pending_oauth_link'));

        $this->assertStringNotContainsString($token, $stored);
        $this->assertStringNotContainsString('access-token', $stored);
    }

    #[Test]
    public function refusesAnotherBrowser(): void
    {
        $token = $this->pending->store($this->remoteUser());
        $this->pending = new PendingOauthLink(new ArraySessionStore());

        $this->assertRefused($token, 'not found');
    }

    #[Test]
    public function aWrongTokenDoesNotSpendTheRightOne(): void
    {
        $token = $this->pending->store($this->remoteUser());

        $this->assertRefused('wrong', 'not found');
        $this->assertSame('jane@example.org', $this->pending->redeem($token)->email);
    }

    #[Test]
    public function aNewLoginReplacesTheOneWaiting(): void
    {
        $first = $this->pending->store($this->remoteUser());
        $this->pending->store($this->remoteUser());

        $this->assertRefused($first, 'not found');
    }

    #[Test]
    public function expires(): void
    {
        $token = $this->pending->store($this->remoteUser());
        $stored = $this->session->get('pending_oauth_link');
        $this->assertEqualsWithDelta(time() + 1200, $stored['expires_at'], 5);

        $this->session->set('pending_oauth_link', ['expires_at' => time() - 1] + $stored);

        $this->assertRefused($token, 'too old');
        $this->assertFalse($this->session->has('pending_oauth_link'));
    }
}
