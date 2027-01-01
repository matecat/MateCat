<?php

namespace Matecat\Core\Controller\API\Commons\ViewValidators;

use Controller\Abstracts\BaseJaguaViewController;
use Controller\Abstracts\JaguaController;
use Controller\API\Commons\ViewValidators\ViewLoginRedirectValidator;
use Matecat\Jagua\Request;
use Matecat\TestHelpers\AbstractTest;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\Test;
use Utils\Session\ArraySessionStore;

/**
 * Minimal stub for BaseJaguaViewController.
 *
 * BaseJaguaViewController::redirectToWantedUrl() is declared `never` (it always exits).
 * PHPUnit refuses to stub a `never` method to return normally, so we use a hand-written
 * stub that overrides it with a trackable no-op.
 *
 * isLoggedIn() is defined in AuthenticationTrait (used by JaguaController) and reads
 * $this->userIsLogged. We override it here so the test controls the return value without
 * touching session/auth internals.
 */
class ViewLoginRedirectValidatorTestController extends BaseJaguaViewController
{
    public bool $loginState         = false;
    public bool $redirectWasCalled  = false;
    public ?\Throwable $redirectThrows = null;

    public function __construct()
    {
        // Skip parent constructor (needs Request/Response/session/validators).
        $ref = new \ReflectionClass(JaguaController::class);
        $req = new Request(
            [],
            [],
            [],
            ['REQUEST_URI' => '/some/page', 'REQUEST_METHOD' => 'GET']
        );
        $ref->getProperty('request')->setValue($this, $req);
    }

    public function isLoggedIn(): bool
    {
        return $this->loginState;
    }

    public function redirectToWantedUrl(): never
    {
        $this->redirectWasCalled = true;
        if ($this->redirectThrows !== null) {
            throw $this->redirectThrows;
        }
        // Simulate returning without actually calling exit/header.
        // `never` return type means we must either throw or exit; we throw a
        // sentinel so the test can decide whether to catch it.
        throw new RedirectSimulatedException();
    }

    public bool $signinRedirectWasCalled = false;

    public function redirectToSignin(): never
    {
        $this->signinRedirectWasCalled = true;
        // Sentinel instead of header()/exit so the not-logged-in branch is testable.
        throw new SigninRedirectSimulatedException();
    }

    public function index(): void {}
}

/**
 * Sentinel exception thrown by the stub instead of exit — lets tests verify
 * the redirect branch fired without terminating the process.
 */
class RedirectSimulatedException extends \RuntimeException {}

/**
 * Sentinel for the signin-redirect (not-logged-in) branch.
 */
class SigninRedirectSimulatedException extends \RuntimeException {}

/**
 * Tests for ViewLoginRedirectValidator.
 *
 * Reserved ID block base: 9_935_000  Owner: ctrltest_9935000@example.org
 *
 * Branch analysis
 * ───────────────
 * A) Logged in, no $_SESSION['wanted_url']  → does nothing            ✓ testable
 * B) Logged in, $_SESSION['wanted_url'] set → redirectToWantedUrl()   ✓ testable via stub
 * C) NOT logged in                          → redirectToSignin()      ✓ testable via stub
 *    The header()/exit side-effect now lives in BaseJaguaViewController::redirectToSignin()
 *    (a `never` method), mirroring redirectToWantedUrl(). The validator only delegates, so
 *    the not-logged-in branch is exercised by overriding redirectToSignin() with a sentinel.
 */
#[AllowMockObjectsWithoutExpectations]
class ViewLoginRedirectValidatorTest extends AbstractTest
{
    private ViewLoginRedirectValidatorTestController $controller;
    private ArraySessionStore $sessionStore;

    protected function setUp(): void
    {
        parent::setUp();
        $this->controller = new ViewLoginRedirectValidatorTestController();

        // The stub skips the constructor that would build the store, and a fresh store per test case
        // replaces the wanted_url unsetting this used to need in setUp, tearDown and each test.
        $this->sessionStore = $this->injectSessionStore($this->controller);
    }

    // ─── A: logged in, no wanted_url — validator completes silently ──────────

    #[Test]
    public function passes_silently_when_logged_in_and_no_wanted_url(): void
    {
        $this->controller->loginState = true;

        $validator = new ViewLoginRedirectValidator($this->controller);
        $validator->_validate();

        $this->assertFalse($this->controller->redirectWasCalled);
    }

    // ─── C: not logged in — redirectToSignin() must fire ────────────────────

    #[Test]
    public function calls_redirectToSignin_when_not_logged_in(): void
    {
        $this->controller->loginState = false;

        $validator = new ViewLoginRedirectValidator($this->controller);

        $this->expectException(SigninRedirectSimulatedException::class);

        try {
            $validator->_validate();
        } finally {
            $this->assertTrue($this->controller->signinRedirectWasCalled);
        }
    }

    // ─── B: logged in with wanted_url — redirectToWantedUrl() must fire ──────

    #[Test]
    public function calls_redirectToWantedUrl_when_logged_in_and_wanted_url_is_set(): void
    {
        $this->controller->loginState = true;
        $this->sessionStore->set('wanted_url', 'some/previous/page');

        $validator = new ViewLoginRedirectValidator($this->controller);

        $this->expectException(RedirectSimulatedException::class);
        $validator->_validate();
    }

    #[Test]
    public function redirect_stub_sets_redirectWasCalled_flag(): void
    {
        $this->controller->loginState = true;
        $this->sessionStore->set('wanted_url', 'another/page');

        $validator = new ViewLoginRedirectValidator($this->controller);

        try {
            $validator->_validate();
        } catch (RedirectSimulatedException) {
            // expected
        }

        $this->assertTrue($this->controller->redirectWasCalled);
    }

    // ─── validate() wrapper — success callback fires on happy path ───────────

    #[Test]
    public function validate_wrapper_executes_success_callback_on_happy_path(): void
    {
        $this->controller->loginState = true;

        $validator = new ViewLoginRedirectValidator($this->controller);

        $called = false;
        $validator->onSuccess(function () use (&$called): void {
            $called = true;
        });

        $validator->validate();

        $this->assertTrue($called, 'onSuccess callback must fire when _validate() returns normally');
    }

    // ─── validate() wrapper — failure callback catches thrown exception ───────

    #[Test]
    public function validate_wrapper_invokes_failure_callback_on_thrown_exception(): void
    {
        $this->controller->loginState = true;
        $this->sessionStore->set('wanted_url', 'fail/path');
        // redirectToWantedUrl throws RuntimeException AFTER the sentinel
        $this->controller->redirectThrows = new \RuntimeException('redirect error', 500);

        $validator = new ViewLoginRedirectValidator($this->controller);

        $caught = null;
        $validator->onFailure(function (\Throwable $e) use (&$caught): void {
            $caught = $e;
        });

        $validator->validate();

        $this->assertInstanceOf(\RuntimeException::class, $caught);
        $this->assertSame(500, $caught->getCode());
    }
}
