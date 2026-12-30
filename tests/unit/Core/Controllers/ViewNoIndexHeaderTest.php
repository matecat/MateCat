<?php

namespace Matecat\Core\Controllers;

use Controller\Abstracts\BaseJaguaViewController;
use Controller\Exceptions\RenderTerminatedException;
use Matecat\Jagua\Response;
use Utils\Registry\AppConfig;
use Controller\Views\ActivityLogController;
use Controller\Views\AnalyzeController;
use Controller\Views\CattoolController;
use Controller\Views\ContextReviewController;
use Controller\Views\ManageController;
use Controller\Views\QualityReportController;
use Controller\Views\SignInController;
use Controller\Views\UploadPageController;
use Controller\Views\XliffToTargetController;
use Matecat\TestHelpers\AbstractTest;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use Throwable;

/**
 * A view addressing one job carries its password in the URL, so the link is the credential and one
 * published on a crawlable page puts the address in a search index. These assert that such a view
 * answers with `X-Robots-Tag: noindex`, and that the three pages which exist to be found still do
 * not.
 *
 * @see BaseJaguaViewController::$isIndexable
 */
class ViewNoIndexHeaderTest extends AbstractTest
{

    private bool $allowSearchIndexing;
    private ?string $httpHost;

    protected function setUp(): void
    {
        parent::setUp();
        $this->allowSearchIndexing = AppConfig::$ALLOW_SEARCH_INDEXING;
        $this->httpHost            = $_SERVER['HTTP_HOST'] ?? null;

        AppConfig::$ALLOW_SEARCH_INDEXING = true;
        $_SERVER['HTTP_HOST']             = (string)parse_url(AppConfig::$HTTPHOST, PHP_URL_HOST);
    }

    protected function tearDown(): void
    {
        AppConfig::$ALLOW_SEARCH_INDEXING = $this->allowSearchIndexing;
        if ($this->httpHost === null) {
            unset($_SERVER['HTTP_HOST']);
        } else {
            $_SERVER['HTTP_HOST'] = $this->httpHost;
        }
        parent::tearDown();
    }

    /**
     * @return array<string, array{class-string<BaseJaguaViewController>}>
     */
    public static function nonIndexableViewProvider(): array
    {
        return [
            '/translate, /revise, /revise2' => [CattoolController::class],
            '/analyze, /jobanalysis'        => [AnalyzeController::class],
            '/revise-summary'               => [QualityReportController::class],
            '/activityLog'                  => [ActivityLogController::class],
            '/context-preview'              => [ContextReviewController::class],
            '/manage'                       => [ManageController::class],
        ];
    }

    /**
     * @return array<string, array{class-string<BaseJaguaViewController>}>
     */
    public static function indexableViewProvider(): array
    {
        return [
            '/'                      => [UploadPageController::class],
            '/signin'                => [SignInController::class],
            '/utils/xliff-to-target' => [XliffToTargetController::class],
        ];
    }

    /**
     * @param class-string<BaseJaguaViewController> $controllerClass
     */
    #[DataProvider('nonIndexableViewProvider')]
    public function testViewIsNotIndexable(string $controllerClass): void
    {
        $response = $this->createMock(Response::class);
        $response->expects($this->once())
            ->method('header')
            ->with('X-Robots-Tag', 'noindex, nofollow');

        $this->renderWithoutView($controllerClass, $response);
    }

    /**
     * @param class-string<BaseJaguaViewController> $controllerClass
     */
    #[DataProvider('indexableViewProvider')]
    public function testViewMeantToBeFoundSendsNoRobotsHeader(string $controllerClass): void
    {
        $response = $this->createMock(Response::class);
        $response->expects($this->never())->method('header');

        $this->renderWithoutView($controllerClass, $response);
    }

    /**
     * The response a crawler actually gets for a job URL is the sign-in redirect, because it holds
     * no session and never reaches render(). That redirect has to carry the header too.
     *
     * @param class-string<BaseJaguaViewController> $controllerClass
     */
    #[DataProvider('nonIndexableViewProvider')]
    public function testRedirectFromNonIndexableViewCarriesTheHeader(string $controllerClass): void
    {
        self::assertSame(['X-Robots-Tag: noindex, nofollow'], $this->headersOnRedirectFor($controllerClass));
    }

    /**
     * @param class-string<BaseJaguaViewController> $controllerClass
     */
    #[DataProvider('indexableViewProvider')]
    public function testRedirectFromIndexableViewCarriesNoHeader(string $controllerClass): void
    {
        self::assertSame([], $this->headersOnRedirectFor($controllerClass));
    }

    /**
     * The sign-in redirect is the response a crawler actually receives, so the whole method has to
     * run with the header on it: the emission comes before the destination is recorded and before
     * the Location header goes out.
     */
    public function testTheSigninRedirectEmitsTheHeaderAndRecordsTheDestination(): void
    {
        $spy   = (new ReflectionClass(HeaderRecordingView::class))->newInstanceWithoutConstructor();
        $store = $this->injectSessionStore($spy);

        $_SERVER['REQUEST_URI'] = '/translate/project/it-IT-abc/1-abcdef123456';

        try {
            $spy->redirectToSignin();
        } catch (RenderTerminatedException) {
            // redirectToSignin() is declared `never`; under the testing environment it ends here.
        }

        self::assertSame(
            ['X-Robots-Tag: noindex, nofollow', 'Location: ' . AppConfig::$HTTPHOST . AppConfig::$BASEURL . 'signin'],
            $spy->sent,
            'The header has to precede the redirect it labels.'
        );
        self::assertSame('translate/project/it-IT-abc/1-abcdef123456', $store->get('wanted_url'));
    }

    /**
     * The post-login hop carries the header too: the address it hands back is the same job URL.
     */
    public function testTheWantedUrlRedirectEmitsTheHeaderAndConsumesTheDestination(): void
    {
        $spy   = (new ReflectionClass(HeaderRecordingView::class))->newInstanceWithoutConstructor();
        $store = $this->injectSessionStore($spy);
        $store->set('wanted_url', 'translate/project/it-IT-abc/1-abcdef123456');

        try {
            $spy->redirectToWantedUrl();
        } catch (RenderTerminatedException) {
            // redirectToWantedUrl() is declared `never`; under the testing environment it ends here.
        }

        $wanted = 'translate/project/it-IT-abc/1-abcdef123456';
        self::assertSame(
            ['X-Robots-Tag: noindex, nofollow', 'Location: ' . AppConfig::$HTTPHOST . AppConfig::$BASEURL . $wanted],
            $spy->sent,
            'The header has to precede the redirect it labels.'
        );
        self::assertFalse($store->has('wanted_url'), 'A consumed destination must not be replayed.');
    }

    /**
     * A header emitted under CLI cannot be read back, so the emission point is observed instead.
     *
     * @param class-string<BaseJaguaViewController> $controllerClass
     *
     * @return list<string>
     */
    private function headersOnRedirectFor(string $controllerClass): array
    {
        $spy = (new ReflectionClass(HeaderRecordingView::class))->newInstanceWithoutConstructor();

        $isIndexableProperty = (new ReflectionClass(BaseJaguaViewController::class))
            ->getProperty('isIndexable');
        $isIndexableProperty->setAccessible(true);
        $isIndexableProperty->setValue(
            $spy,
            (new ReflectionClass($controllerClass))->getDefaultProperties()['isIndexable']
        );

        $spy->redirectHeaders();

        return $spy->sent;
    }

    /**
     * A view added later is not indexable by omission.
     */
    public function testDefaultIsNotIndexable(): void
    {
        $response = $this->createMock(Response::class);
        $response->expects($this->once())
            ->method('header')
            ->with('X-Robots-Tag', 'noindex, nofollow');

        $this->renderWithoutView(ViewDeclaringNothing::class, $response);
    }

    /**
     * Drives `render()` with no view assigned, so the header block runs while the PHPTAL execution
     * below it is skipped. The constructor is bypassed because it opens a database connection and
     * a session, neither of which the header decision reads.
     *
     * `render()` never returns: under the testing environment it ends in a
     * `RenderTerminatedException` after the header has already been written to the response.
     *
     * @param class-string<BaseJaguaViewController> $controllerClass
     */
    private function renderWithoutView(string $controllerClass, Response $response): void
    {
        $controller = (new ReflectionClass($controllerClass))->newInstanceWithoutConstructor();

        $responseProperty = (new ReflectionClass(BaseJaguaViewController::class))
            ->getProperty('response');
        $responseProperty->setAccessible(true);
        $responseProperty->setValue($controller, $response);

        try {
            $controller->render(200);
        } catch (Throwable) {
            // render() is declared `never`; the mock expectations above are the assertion.
        }
    }

    /**
     * Being meant to be found is not enough on its own: an installation that has not turned
     * indexing on keeps every page out of the index, its entry page included.
     *
     * @param class-string<BaseJaguaViewController> $controllerClass
     */
    #[DataProvider('indexableViewProvider')]
    public function testIndexableViewSendsTheHeaderWhenTheInstallationDoesNotAllowIndexing(string $controllerClass): void
    {
        AppConfig::$ALLOW_SEARCH_INDEXING = false;

        $response = $this->createMock(Response::class);
        $response->expects($this->once())
            ->method('header')
            ->with('X-Robots-Tag', 'noindex, nofollow');

        $this->renderWithoutView($controllerClass, $response);
    }

    /**
     * The same refusal on the hop a crawler actually receives, which is where the header counts.
     *
     * @param class-string<BaseJaguaViewController> $controllerClass
     */
    #[DataProvider('indexableViewProvider')]
    public function testRedirectFromIndexableViewCarriesTheHeaderWhenTheInstallationDoesNotAllowIndexing(string $controllerClass): void
    {
        AppConfig::$ALLOW_SEARCH_INDEXING = false;

        self::assertSame(['X-Robots-Tag: noindex, nofollow'], $this->headersOnRedirectFor($controllerClass));
    }

    /**
     * Indexing is allowed for one host only. `1.ajax.dev.matecat.com` serves the page's own
     * scripts but is a different site to a crawler, so the entry page there is not the page
     * meant to be found.
     *
     * @param class-string<BaseJaguaViewController> $controllerClass
     */
    #[DataProvider('indexableViewProvider')]
    public function testIndexableViewSendsTheHeaderOnAnAliasHost(string $controllerClass): void
    {
        $_SERVER['HTTP_HOST'] = '1.ajax.' . (string)parse_url(AppConfig::$HTTPHOST, PHP_URL_HOST);

        $response = $this->createMock(Response::class);
        $response->expects($this->once())
            ->method('header')
            ->with('X-Robots-Tag', 'noindex, nofollow');

        $this->renderWithoutView($controllerClass, $response);
    }

    /**
     * The alias has to refuse on the redirect as well, since that is the response a crawler gets.
     *
     * @param class-string<BaseJaguaViewController> $controllerClass
     */
    #[DataProvider('indexableViewProvider')]
    public function testRedirectFromIndexableViewCarriesTheHeaderOnAnAliasHost(string $controllerClass): void
    {
        $_SERVER['HTTP_HOST'] = '1.ajax.' . (string)parse_url(AppConfig::$HTTPHOST, PHP_URL_HOST);

        self::assertSame(['X-Robots-Tag: noindex, nofollow'], $this->headersOnRedirectFor($controllerClass));
    }

    /**
     * Another installation's host is not this one's, even though the entry page would render the
     * same there. A staging copy must not be listed under the same address's name.
     */
    public function testIndexableViewSendsTheHeaderOnAnotherInstallationHost(): void
    {
        $_SERVER['HTTP_HOST'] = 'freddy.matecat-staging.com';

        $response = $this->createMock(Response::class);
        $response->expects($this->once())
            ->method('header')
            ->with('X-Robots-Tag', 'noindex, nofollow');

        $this->renderWithoutView(UploadPageController::class, $response);
    }

    /**
     * A request with no Host header cannot be placed on any installation, so it is not the
     * installation's own host and the page stays out of the index.
     */
    public function testIndexableViewSendsTheHeaderWithoutAHostHeader(): void
    {
        unset($_SERVER['HTTP_HOST']);

        $response = $this->createMock(Response::class);
        $response->expects($this->once())
            ->method('header')
            ->with('X-Robots-Tag', 'noindex, nofollow');

        $this->renderWithoutView(UploadPageController::class, $response);
    }

    /**
     * Hosts are compared on the name alone: a client sending the upper-case spelling with the
     * TLS port is still addressing the installation it was told to.
     */
    public function testHostMatchIgnoresCaseAndPort(): void
    {
        $_SERVER['HTTP_HOST'] = strtoupper((string)parse_url(AppConfig::$HTTPHOST, PHP_URL_HOST)) . ':443';

        $response = $this->createMock(Response::class);
        $response->expects($this->never())->method('header');

        $this->renderWithoutView(UploadPageController::class, $response);
    }

    /**
     * The flag opens the entry page, sign-in and the converter; it says nothing about a job page,
     * which has a password in its URL whatever the installation allows.
     *
     * @param class-string<BaseJaguaViewController> $controllerClass
     */
    #[DataProvider('nonIndexableViewProvider')]
    public function testNonIndexableViewSendsTheHeaderOnTheInstallationHost(string $controllerClass): void
    {
        $response = $this->createMock(Response::class);
        $response->expects($this->once())
            ->method('header')
            ->with('X-Robots-Tag', 'noindex, nofollow');

        $this->renderWithoutView($controllerClass, $response);
    }

    /**
     * Turning indexing on is a decision per installation, so a checkout that writes nothing in
     * the config keeps every page private.
     */
    public function testInstallationDoesNotAllowIndexingByDefault(): void
    {
        self::assertFalse((new ReflectionClass(AppConfig::class))->getDefaultProperties()['ALLOW_SEARCH_INDEXING']);
    }

}

/**
 * Stands in for a view controller written later that says nothing about being indexable.
 */
class ViewDeclaringNothing extends BaseJaguaViewController
{

    public function renderView(): void
    {
    }

}

/**
 * Records what the redirect path would have emitted, which a header sent under CLI cannot report.
 */
class HeaderRecordingView extends BaseJaguaViewController
{

    /** @var list<string> */
    public array $sent = [];

    public function renderView(): void
    {
    }

    protected function emitRawHeader(string $header, bool $replace = true): void
    {
        $this->sent[] = $header;
    }

    public function redirectHeaders(): void
    {
        $this->sendNoIndexHeaderOnRedirect();
    }

}
