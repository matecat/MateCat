<?php

declare(strict_types=1);

namespace Matecat\Core\Controllers\Views\OutsourceTo;

use Controller\Views\OutsourceTo\AbstractController;
use DOMDocument;
use DOMXPath;
use LogicException;
use Matecat\Jagua\Request;
use Matecat\TestHelpers\AbstractTest;
use PHPUnit\Framework\Attributes\Test;
use ReflectionProperty;
use ReflectionClass;
use RuntimeException;
use Utils\Logger\MatecatLogger;
use Utils\Registry\AppConfig;
use Utils\Shop\AbstractItem;
use Utils\Shop\Cart;
use Utils\Tools\SimpleJWT;

// ─── Stubs ────────────────────────────────────────────────────────────────────

/**
 * No-op logger: accepts any message type so tests don't fail on array->string coercion.
 */
class NullMatecatLogger extends MatecatLogger
{
    public function __construct()
    {
    }

    public function debug($message, array $context = []): void
    {
    }
}

/**
 * Testable concrete subclass:
 * - empty ctor bypasses Jagua/DB/HTTP constructor chain
 * - createLogger() returns NullMatecatLogger (avoids Monolog array-message coercion error)
 * - createShopCart() returns an injected Cart stub
 * - getInputFiltered() seam returns the injected array
 * - setView()/render() are stubbed to avoid PHPTAL view-stack initialisation
 */
class StubOutsourceController extends AbstractController
{
    private array $filteredInput = [];
    private ?Cart $stubCart = null;

    public function __construct()
    {
    }

    protected function createLogger(): MatecatLogger
    {
        return new NullMatecatLogger();
    }

    protected function createShopCart(): Cart
    {
        return $this->stubCart ?? parent::createShopCart();
    }

    public function setStubCart(Cart $cart): void
    {
        $this->stubCart = $cart;
    }

    public function setFilteredInput(array $input): void
    {
        $this->filteredInput = $input;
    }

    protected function getInputFiltered(array $filterArgs): array
    {
        return $this->filteredInput;
    }

    /** @var array<string, mixed> */
    public array $viewParams = [];

    public function setView(string $template_name, array $params = [], int $code = 200): void
    {
        // skip view-stack initialisation in unit tests, keep the params for assertions
        $this->viewParams = $params;
    }

    public function render(?int $code = null): never
    {
        throw new \RuntimeException('render() reached in test');
    }

    // expose protected methods
    public function callValidateTheRequest(): void
    {
        $this->validateTheRequest();
    }

    public function callInitDependencies(): void
    {
        $this->initDependencies();
    }
}

// ─── Tests ────────────────────────────────────────────────────────────────────

class AbstractControllerTest extends AbstractTest
{
    // ─── validateTheRequest() guard throws ───────────────────────────────────

    #[Test]
    public function validateTheRequest_throws_when_review_order_page_empty(): void
    {
        $ctrl = new StubOutsourceController();

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage("'review_order_page' can not be empty");

        $ctrl->callValidateTheRequest();
    }

    #[Test]
    public function validateTheRequest_throws_when_tokenName_empty(): void
    {
        $ctrl = new StubOutsourceController();
        $this->setProp($ctrl, 'review_order_page', 'https://example.com/review');

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage("'tokenName' can not be empty");

        $ctrl->callValidateTheRequest();
    }

    #[Test]
    public function validateTheRequest_throws_when_id_vendor_empty(): void
    {
        $ctrl = new StubOutsourceController();
        $this->setProp($ctrl, 'review_order_page', 'https://example.com/review');
        $this->setProp($ctrl, 'tokenName', 'tok');
        $this->setProp($ctrl, 'id_vendor', null);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage("'id_vendor' can not be empty");

        $ctrl->callValidateTheRequest();
    }

    #[Test]
    public function validateTheRequest_throws_when_vendor_name_empty(): void
    {
        $ctrl = new StubOutsourceController();
        $this->setProp($ctrl, 'review_order_page', 'https://example.com/review');
        $this->setProp($ctrl, 'tokenName', 'tok');
        $this->setProp($ctrl, 'id_vendor', 1);
        $this->setProp($ctrl, 'vendor_name', null);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage("'vendor_name' can not be empty");

        $ctrl->callValidateTheRequest();
    }

    // ─── validateTheRequest() happy path (requires seam + Matecat\Jagua\Request) ─────

    #[Test]
    public function validateTheRequest_succeeds_when_all_properties_set(): void
    {
        $ctrl = $this->makeValidController();

        // Should not throw
        $ctrl->callValidateTheRequest();

        $this->addToAssertionCount(1);
    }

    #[Test]
    public function initDependencies_delegates_to_validateTheRequest(): void
    {
        $ctrl = $this->makeValidController();

        // Should not throw
        $ctrl->callInitDependencies();

        $this->addToAssertionCount(1);
    }

    // ─── renderView(): failure branch reaches render() (regression: was unreachable) ──

    #[Test]
    public function renderView_renders_failure_page_when_cart_is_empty(): void
    {
        $ctrl = new StubOutsourceController();
        $this->setProp($ctrl, 'data_key_content', 'missing-key');

        $cart = $this->createStub(Cart::class);
        $cart->method('countItems')->willReturn(0);
        $cart->method('getItem')->willReturn(null);
        $ctrl->setStubCart($cart);

        // Empty cart must reach render() WITHOUT building item-dependent vars.
        // Previously setTemplateVars() ran unconditionally and threw LogicException
        // here, making the failure page unreachable. The render() stub throwing
        // proves the failure branch now renders correctly.
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('render() reached in test');

        $ctrl->renderView();
    }

    // ─── renderView(): null cart item in success branch => LogicException ────────

    #[Test]
    public function renderView_throws_when_cart_item_is_null(): void
    {
        $ctrl = new StubOutsourceController();
        $this->setProp($ctrl, 'data_key_content', 'missing-key');

        // countItems() > 0 but the keyed item is absent => getItem() returns null
        $cart = $this->createStub(Cart::class);
        $cart->method('countItems')->willReturn(1);
        $cart->method('getItem')->willReturn(null);
        $ctrl->setStubCart($cart);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Cart item not found for key: missing-key');

        $ctrl->renderView();
    }

    // ─── renderView(): success branch, standard service ─────────────────────────

    #[Test]
    public function renderView_reaches_render_for_standard_service(): void
    {
        $ctrl = $this->makeSuccessController([
            'id'            => '42-abc-1',
            'currency'      => 'EUR',
            'quote_pid'     => 'qpid-001',
            'price'         => 99.0,
            'typeOfService' => 'standard',
            'delivery'      => '2026-07-01T12:00:00Z',
        ]);

        // render() stub throws — proves the full success path built vars and reached render()
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('render() reached in test');

        $ctrl->renderView();
    }

    // ─── renderView(): success branch, premium service (r_price/r_delivery) ──────

    #[Test]
    public function renderView_reaches_render_for_premium_service(): void
    {
        $ctrl = $this->makeSuccessController([
            'id'            => '42-abc-1',
            'currency'      => 'EUR',
            'quote_pid'     => 'qpid-001',
            'price'         => 80.0,
            'r_price'       => 20.0,
            'typeOfService' => 'premium',
            'delivery'      => '2026-07-01T12:00:00Z',
            'r_delivery'    => '2026-06-30T12:00:00Z',
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('render() reached in test');

        $ctrl->renderView();
    }

    // ─── renderView(): confirm token for the review page (regression: field was dropped) ──

    private ?string $savedAuthSecret = null;
    private string $savedBuildNumber = '';

    protected function setUp(): void
    {
        parent::setUp();
        $prop = new ReflectionProperty(AppConfig::class, 'AUTHSECRET');
        $this->savedAuthSecret = $prop->isInitialized() ? AppConfig::$AUTHSECRET : null;
        $this->savedBuildNumber = AppConfig::$BUILD_NUMBER;
        AppConfig::$AUTHSECRET = 'test-outsource-secret';
        AppConfig::$BUILD_NUMBER = '5.0.18';
    }

    protected function tearDown(): void
    {
        if ($this->savedAuthSecret !== null) {
            AppConfig::$AUTHSECRET = $this->savedAuthSecret;
        }
        AppConfig::$BUILD_NUMBER = $this->savedBuildNumber;
        parent::tearDown();
    }

    #[Test]
    public function renderView_passes_the_cart_item_and_review_page_to_the_view(): void
    {
        $itemData = [
            'id'            => '42-abc123def456-1',
            'currency'      => 'EUR',
            'quote_pid'     => '1008314361',
            'price'         => '99.00',
            'typeOfService' => 'professional',
            'delivery'      => '2026-07-01T12:00:00Z',
        ];
        $ctrl = $this->renderSuccessPage($itemData);

        $this->assertSame('tok123', $ctrl->viewParams['tokenAuth']);
        $this->assertSame('https://example.com/review', $ctrl->viewParams['redirect_url']);
        $this->assertSame('42-abc123def456-1', $ctrl->viewParams['data_key']);
    }

    #[Test]
    public function renderView_confirm_token_is_issued_by_this_build_for_twenty_minutes(): void
    {
        $jwt = $this->renderAndReadConfirmToken([
            'id'            => '42-abc123def456-1',
            'currency'      => 'EUR',
            'quote_pid'     => '1008314361',
            'price'         => '99.00',
            'typeOfService' => 'professional',
            'delivery'      => '2026-07-01T12:00:00Z',
        ]);

        $this->assertSame('Matecat-Cattool/v5.0.18', $jwt['iss']);
        $this->assertSame(20 * 60, $jwt['exp'] - $jwt['iat']);
    }

    #[Test]
    public function renderView_confirm_token_counts_a_non_numeric_price_as_zero(): void
    {
        $payload = $this->renderAndReadConfirmPayload([
            'id'            => '42-abc123def456-1',
            'currency'      => 'EUR',
            'quote_pid'     => '1008314361',
            'price'         => 'n/a',
            'r_price'       => 'n/a',
            'typeOfService' => 'premium',
            'delivery'      => '2026-07-01T12:00:00Z',
        ]);

        $this->assertEquals(0, $payload['price']);
    }

    #[Test]
    public function renderView_confirm_token_counts_a_non_numeric_revision_price_as_zero(): void
    {
        $payload = $this->renderAndReadConfirmPayload([
            'id'            => '42-abc123def456-1',
            'currency'      => 'EUR',
            'quote_pid'     => '1008314361',
            'price'         => '13.80',
            'r_price'       => 'n/a',
            'typeOfService' => 'premium',
            'delivery'      => '2026-07-01T12:00:00Z',
        ]);

        $this->assertSame(13.8, $payload['price']);
    }

    #[Test]
    public function renderView_passes_a_signed_confirm_token_for_standard_service(): void
    {
        $payload = $this->renderAndReadConfirmPayload([
            'id'            => '42-abc123def456-1',
            'currency'      => 'EUR',
            'quote_pid'     => '1008314361',
            'price'         => '99.00',
            'r_price'       => '20.00',
            'typeOfService' => 'professional',
            'delivery'      => '2026-07-01T12:00:00Z',
            'r_delivery'    => '2026-06-30T12:00:00Z',
        ]);

        $this->assertSame([
            'id_vendor'     => 1,
            'vendor_name'   => 'TestVendor',
            'id_job'        => 42,
            'password'      => 'abc123def456',
            'currency'      => 'EUR',
            'price'         => 99, // the JSON claims carry 99.0 as 99
            'delivery_date' => '2026-07-01T12:00:00Z',
            'quote_pid'     => '1008314361',
        ], $payload);
    }

    #[Test]
    public function renderView_confirm_token_adds_revision_price_and_date_for_premium(): void
    {
        $payload = $this->renderAndReadConfirmPayload([
            'id'            => '42-abc123def456-1',
            'currency'      => 'EUR',
            'quote_pid'     => '1008314361',
            'price'         => '13.80',
            'r_price'       => '4.06',
            'typeOfService' => 'premium',
            'delivery'      => '2026-07-01T12:00:00Z',
            'r_delivery'    => '2026-06-30T12:00:00Z',
        ]);

        $this->assertSame(17.9, $payload['price']);
        $this->assertSame('2026-06-30T12:00:00Z', $payload['delivery_date']);
    }

    #[Test]
    public function renderView_confirm_token_falls_back_for_premium_without_revision_data(): void
    {
        $payload = $this->renderAndReadConfirmPayload([
            'id'            => '42-abc123def456-1',
            'currency'      => 'EUR',
            'quote_pid'     => '1008314361',
            'price'         => '13.80',
            'typeOfService' => 'premium',
            'delivery'      => '2026-07-01T12:00:00Z',
        ]);

        $this->assertSame(13.8, $payload['price']);
        $this->assertSame('2026-07-01T12:00:00Z', $payload['delivery_date']);
    }

    #[Test]
    public function renderView_confirm_token_keeps_the_revision_price_when_the_translation_price_is_zero(): void
    {
        $payload = $this->renderAndReadConfirmPayload([
            'id'            => '42-abc123def456-1',
            'currency'      => 'EUR',
            'quote_pid'     => '1008314361',
            'price'         => '0',
            'r_price'       => '4.06',
            'typeOfService' => 'premium',
        ]);

        $this->assertSame(4.1, $payload['price']);
        $this->assertNull($payload['delivery_date']);
    }

    #[Test]
    public function redirect_page_posts_the_confirm_token_to_the_review_page(): void
    {
        $template = (string)file_get_contents(__DIR__ . '/../../../../../../lib/View/templates/_redirectSuccessPage.html');

        $dom = new DOMDocument();
        $previous = libxml_use_internal_errors(true); // PHPTAL attributes are not HTML
        $dom->loadHTML($template);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        // the field must travel with the form the page submits, under the name the review page reads
        $fields = (new DOMXPath($dom))->query('//form[@id="redirectForm"]//input[@type="hidden"][@id="confirm_tokens"][@name="confirm_tokens"]');
        $this->assertNotFalse($fields);
        $this->assertSame(1, $fields->length);

        $this->assertStringContainsString("getElementById('confirm_tokens').value = config.confirm_tokens", $template);
        $this->assertStringContainsString("getElementById('redirectForm').submit()", $template);
    }

    /**
     * Render the success page for one cart item and return the claims of the confirm token it carries.
     *
     * @param array<string, mixed> $itemData
     * @return array<string, mixed>
     */
    private function renderAndReadConfirmPayload(array $itemData): array
    {
        return $this->renderAndReadConfirmToken($itemData)->getPayload();
    }

    /**
     * Render the success page for one cart item and return the confirm token it carries, signature checked.
     *
     * @param array<string, mixed> $itemData
     */
    private function renderAndReadConfirmToken(array $itemData): SimpleJWT
    {
        $ctrl = $this->renderSuccessPage($itemData);

        $this->assertIsString($ctrl->viewParams['confirm_tokens']);

        return SimpleJWT::getValidatedInstanceFromString($ctrl->viewParams['confirm_tokens'], 'test-outsource-secret');
    }

    /**
     * Render the success page for one cart item and return the controller holding the view params.
     *
     * @param array<string, mixed> $itemData
     */
    private function renderSuccessPage(array $itemData): StubOutsourceController
    {
        $ctrl = $this->makeSuccessController($itemData);

        try {
            $ctrl->renderView();
            $this->fail('render() was not reached');
        } catch (RuntimeException $e) {
            $this->assertSame('render() reached in test', $e->getMessage());
        }

        return $ctrl;
    }

    // ─── helpers ─────────────────────────────────────────────────────────────

    /**
     * @param array<string, mixed> $itemData
     */
    private function makeSuccessController(array $itemData): StubOutsourceController
    {
        $ctrl = new StubOutsourceController();
        $this->setProp($ctrl, 'tokenAuth', 'tok123');
        $this->setProp($ctrl, 'data_key_content', $itemData['id']);
        $this->setProp($ctrl, 'review_order_page', 'https://example.com/review');
        $this->setProp($ctrl, 'id_vendor', 1);
        $this->setProp($ctrl, 'vendor_name', 'TestVendor');

        $item = $this->createStub(AbstractItem::class);
        $item->method('offsetGet')->willReturnCallback(fn($key) => $itemData[$key] ?? null);
        $item->method('offsetExists')->willReturn(true);

        $cart = $this->createStub(Cart::class);
        $cart->method('countItems')->willReturn(1);
        $cart->method('getItem')->willReturn($item);
        $ctrl->setStubCart($cart);

        return $ctrl;
    }

    private function makeValidController(): StubOutsourceController
    {
        $ctrl = new StubOutsourceController();
        $this->setProp($ctrl, 'review_order_page', 'https://example.com/review');
        $this->setProp($ctrl, 'tokenName', 'tok');
        $this->setProp($ctrl, 'dataKeyName', 'data');
        $this->setProp($ctrl, 'id_vendor', 1);
        $this->setProp($ctrl, 'vendor_name', 'TestVendor');
        $this->setProp($ctrl, 'request', new Request());

        $ctrl->setFilteredInput(['tok' => 'token-abc', 'data' => '42-abc-1']);

        return $ctrl;
    }

    private function setProp(object $obj, string $property, mixed $value): void
    {
        $ref = new ReflectionClass($obj);
        while ($ref !== false && !$ref->hasProperty($property)) {
            $ref = $ref->getParentClass();
        }
        if ($ref === false) {
            throw new RuntimeException("Property {$property} not found");
        }
        $ref->getProperty($property)->setValue($obj, $value);
    }
}
