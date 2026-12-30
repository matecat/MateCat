<?php

namespace Matecat\Core\Controller\API\App\Authentication;

use Controller\Abstracts\KleinController;
use Controller\API\App\Authentication\OauthLinkController;
use Klein\Request;
use Klein\Response;
use Matecat\TestHelpers\AbstractTest;
use Model\ConnectedServices\Oauth\OauthTokenEncryption;
use Model\ConnectedServices\Oauth\ProviderUser;
use Model\Users\Authentication\OAuthSignInModel;
use Model\Users\Authentication\PendingOauthLink;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use ReflectionProperty;
use Utils\Registry\AppConfig;
use Utils\Session\ArraySessionStore;
use Utils\Url\CanonicalRoutes;

class TestableOauthLinkController extends OauthLinkController
{
    public bool $errorRendered = false;
    public ?ProviderUser $signedIn = null;
    public ?OAuthSignInModel $model = null;

    public function __construct(Request $request, Response $response)
    {
        (new ReflectionProperty(KleinController::class, 'request'))->setValue($this, $request);
        (new ReflectionProperty(KleinController::class, 'response'))->setValue($this, $response);
    }

    protected function createSignInModel(ProviderUser $remoteUser): OAuthSignInModel
    {
        $this->signedIn = $remoteUser;

        return $this->model;
    }

    protected function renderErrorPage(): void
    {
        $this->errorRendered = true;
    }
}

class OauthLinkControllerTest extends AbstractTest
{
    private ArraySessionStore $session;

    protected function setUp(): void
    {
        parent::setUp();

        $encryption = $this->createStub(OauthTokenEncryption::class);
        $encryption->method('encrypt')->willReturn('encrypted');
        $encryption->method('decrypt')->willReturn('token');
        (new ReflectionProperty(OauthTokenEncryption::class, 'instance'))->setValue(null, $encryption);

        $this->session = new ArraySessionStore();
    }

    protected function tearDown(): void
    {
        (new ReflectionProperty(OauthTokenEncryption::class, 'instance'))->setValue(null, null);
        parent::tearDown();
    }

    private function storePending(): string
    {
        $remoteUser = new ProviderUser();
        $remoteUser->provider = 'microsoft';
        $remoteUser->email = 'jane@example.org';

        return (new PendingOauthLink($this->session))->store($remoteUser);
    }

    private function confirm(mixed $token, string $destination): TestableOauthLinkController
    {
        $response = $this->createMock(Response::class);
        $response->expects($destination === '' ? $this->never() : $this->once())->method('redirect')->with($destination);

        $model = $this->createMock(OAuthSignInModel::class);
        $model->expects($destination === '' ? $this->never() : $this->once())->method('signIn')->willReturn(true);

        $controller = new TestableOauthLinkController(new Request(['token' => $token]), $response);
        $this->injectSessionStore($controller, $this->session);
        $controller->model = $model;
        $controller->confirm();

        return $controller;
    }

    /** @return array<string, array{string, string}> */
    public static function destinations(): array
    {
        $root = CanonicalRoutes::appRoot();

        return [
            'path' => ['translate/foo/en-it/1-abc', $root . 'translate/foo/en-it/1-abc'],
            'full URL' => [$root . 'manage', $root . 'manage'],
            'full URL with a query' => [$root . 'manage?page=2', $root . 'manage?page=2'],
            'bare host' => [rtrim($root, '/'), $root],
            'other scheme' => [preg_replace('#^https?#', str_starts_with($root, 'https') ? 'http' : 'https', $root) . 'manage', $root . 'manage'],
            'empty' => ['', CanonicalRoutes::appRoot()],
            'other host' => ['https://example.org/x', $root . 'https://example.org/x'],
            'look-alike host' => [AppConfig::$HTTPHOST . '.example.org/', $root . AppConfig::$HTTPHOST . '.example.org/'],
        ];
    }

    #[Test]
    #[DataProvider('destinations')]
    public function signsInAndGoesToTheWantedPage(string $wantedUrl, string $destination): void
    {
        $this->session->set('wanted_url', $wantedUrl);

        $controller = $this->confirm($this->storePending(), $destination);

        $this->assertSame('jane@example.org', $controller->signedIn?->email);
        $this->assertTrue($controller->signedIn->emailVerified);
        $this->assertFalse($controller->errorRendered);
        $this->assertFalse($this->session->has('wanted_url'));
    }

    #[Test]
    public function goesHomeWhenNoPageWasWanted(): void
    {
        $this->assertFalse($this->confirm($this->storePending(), CanonicalRoutes::appRoot())->errorRendered);
    }

    #[Test]
    public function aWrongTokenSignsNobodyIn(): void
    {
        $this->storePending();

        $this->assertTrue($this->confirm('wrong', '')->errorRendered);
        $this->assertTrue($this->confirm(null, '')->errorRendered);
    }
}
