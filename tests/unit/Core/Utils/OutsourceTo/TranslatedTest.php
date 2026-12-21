<?php

namespace Matecat\Core\Utils\OutsourceTo;

use Matecat\TestHelpers\AbstractTest;
use Matecat\TestHelpers\CapturesNamedLogs;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use Utils\OutsourceTo\Translated;
use Utils\Registry\AppConfig;
use Utils\Session\ArraySessionStore;
use Utils\Shop\Cart;
use Utils\Shop\ItemHTSQuoteJob;

class TranslatedTest extends AbstractTest
{
    use CapturesNamedLogs;

    /**
     * The store every cart in a test case shares — both the ones built here and the ones Translated
     * builds internally. Static because createTranslatedStub() is called statically throughout.
     */
    private static ArraySessionStore $store;

    /** @var list<string> Local files that stand in for the vendor reply, removed in tearDown(). */
    private array $replyFiles = [];

    protected function setUp(): void
    {
        parent::setUp();

        self::$store = new ArraySessionStore();
    }

    protected function tearDown(): void
    {
        foreach ($this->replyFiles as $file) {
            if (file_exists($file)) {
                unlink($file);
            }
        }
        $this->replyFiles = [];

        parent::tearDown();
    }

    /**
     * Point every curl call of $translated at a local file instead of the vendor.
     *
     * The curl options are applied after the vendor URL, so CURLOPT_URL here wins and no request
     * leaves the machine. It goes first in the options, so it is set even if a later option fails. Pass null as $reply to point at a missing file and get a curl error.
     *
     * Returns the path of the file.
     *
     * Example: $this->replyFromFile($translated, '{"code":1}');
     */
    private function replyFromFile(Translated $translated, ?string $reply): string
    {
        $file = sys_get_temp_dir() . '/translated_reply_' . uniqid('', true) . '.json';
        $this->replyFiles[] = $file;

        if ($reply !== null) {
            file_put_contents($file, $reply);
        }

        $options = (new ReflectionProperty($translated, '_curlOptions'))->getValue($translated);
        $this->setProperty($translated, '_curlOptions', [CURLOPT_URL => 'file://' . $file] + $options);

        return $file;
    }

    /**
     * A Translated built with the real constructor, ready for one quote on job $jid.
     *
     * It sets AppConfig globals, so call it only from a RunInSeparateProcess test.
     */
    private function buildTranslatedForJob(int $jid, string $password): Translated
    {
        AppConfig::$HTTPHOST = 'https://test.matecat.com';
        AppConfig::$BASEURL = '/';
        AppConfig::$BUILD_NUMBER = '1';

        $translated = new Translated(self::$store);
        $this->setProperty($translated, 'fixedDelivery', '0');
        $this->setProperty($translated, 'typeOfService', 'professional');
        $this->setProperty($translated, 'currency', 'EUR');
        $this->setProperty($translated, 'timezone', '0');
        $this->setProperty($translated, 'pid', 1);
        $this->setProperty($translated, 'ppassword', 'pp');
        $this->setProperty($translated, 'jobList', [['jid' => $jid, 'jpassword' => $password]]);
        $this->setProperty($translated, '_quote_result', []);

        return $translated;
    }

    /**
     * A cart over the same store Translated writes through. Carts are no longer pooled by name, so
     * this is a different object from the one Translated holds — they agree because every mutation
     * persists to the store and every construction reads back from it.
     */
    private static function cart(string $cartName): Cart
    {
        return new Cart($cartName, self::$store);
    }

    /**
     * @param object             $object
     * @param string             $methodName
     * @param array<int, mixed>  $parameters
     *
     * @return mixed
     */
    private static function invokeMethod(object $object, string $methodName, array $parameters = []): mixed
    {
        return (new ReflectionMethod($object, $methodName))->invoke($object, ...$parameters);
    }

    /**
     * $session is a typed property with no default, so a constructor-less instance leaves it
     * uninitialized and the first cart read fatals. Seeded here with the same store cart() uses.
     */
    private static function createTranslatedStub(): Translated
    {
        $translated = (new ReflectionClass(Translated::class))->newInstanceWithoutConstructor();

        (new ReflectionProperty($translated, 'session'))->setValue($translated, self::$store);

        return $translated;
    }

    private function setProperty(object $obj, string $name, mixed $value): void
    {
        (new ReflectionProperty($obj, $name))->setValue($obj, $value);
    }

    private function buildVolAnalysis(array $jobs = [], string $name = 'Test'): array
    {
        return ['name' => $name, 'jobs' => $jobs];
    }

    private function buildJob(int $id, string $source, string $target, array $chunks): array
    {
        return ['id' => $id, 'source' => $source, 'target' => $target, 'chunks' => $chunks];
    }


    public function testGetTotalPayableWordsReturnsCorrectSum(): void
    {
        $translated = self::createTranslatedStub();
        $this->setProperty($translated, 'jobList', [
            ['jid' => 100, 'jpassword' => 'abc'],
            ['jid' => 200, 'jpassword' => 'def'],
        ]);

        $vol = $this->buildVolAnalysis([
            $this->buildJob(100, 'en-US', 'it-IT', [['password' => 'abc', 'total_equivalent' => 150]]),
            $this->buildJob(200, 'en-US', 'fr-FR', [['password' => 'def', 'total_equivalent' => 250]]),
        ]);

        self::assertSame(400, self::invokeMethod($translated, 'getTotalPayableWords', [$vol]));
    }

    public function testGetTotalPayableWordsReturnsOneWhenZero(): void
    {
        $translated = self::createTranslatedStub();
        $this->setProperty($translated, 'jobList', [['jid' => 100, 'jpassword' => 'abc']]);

        $vol = $this->buildVolAnalysis([
            $this->buildJob(999, 'en-US', 'it-IT', [['password' => 'xyz', 'total_equivalent' => 500]]),
        ]);

        self::assertSame(1, self::invokeMethod($translated, 'getTotalPayableWords', [$vol]));
    }

    public function testGetTotalPayableWordsMultipleChunks(): void
    {
        $translated = self::createTranslatedStub();
        $this->setProperty($translated, 'jobList', [['jid' => 10, 'jpassword' => 'p1']]);

        $vol = $this->buildVolAnalysis([
            $this->buildJob(10, 'en', 'it', [
                ['password' => 'p1', 'total_equivalent' => 100],
                ['password' => 'p2', 'total_equivalent' => 200],
            ]),
        ]);

        self::assertSame(100, self::invokeMethod($translated, 'getTotalPayableWords', [$vol]));
    }

    public function testGetTotalPayableWordsCastsToInt(): void
    {
        $translated = self::createTranslatedStub();
        $this->setProperty($translated, 'jobList', [['jid' => 1, 'jpassword' => 'a']]);

        $vol = $this->buildVolAnalysis([
            $this->buildJob(1, 'en', 'it', [['password' => 'a', 'total_equivalent' => 99.7]]),
        ]);

        self::assertSame(99, self::invokeMethod($translated, 'getTotalPayableWords', [$vol]));
    }


    public function testGetLangPairsReturnsMatchingPair(): void
    {
        $translated = self::createTranslatedStub();
        $vol = $this->buildVolAnalysis([
            $this->buildJob(42, 'en-US', 'de-DE', [['password' => 'secret123']]),
        ]);

        self::assertSame(
            ['source' => 'en-US', 'target' => 'de-DE'],
            self::invokeMethod($translated, 'getLangPairs', [42, 'secret123', $vol])
        );
    }

    public function testGetLangPairsReturnsEmptyWhenNoMatch(): void
    {
        $translated = self::createTranslatedStub();
        $vol = $this->buildVolAnalysis([
            $this->buildJob(42, 'en-US', 'de-DE', [['password' => 'secret123']]),
        ]);

        self::assertSame([], self::invokeMethod($translated, 'getLangPairs', [99, 'wrong', $vol]));
    }

    public function testGetLangPairsAcceptsStringJid(): void
    {
        $translated = self::createTranslatedStub();
        $vol = $this->buildVolAnalysis([
            $this->buildJob(42, 'en-US', 'ja-JP', [['password' => 'pw']]),
        ]);

        self::assertSame(
            ['source' => 'en-US', 'target' => 'ja-JP'],
            self::invokeMethod($translated, 'getLangPairs', ['42', 'pw', $vol])
        );
    }

    public function testGetLangPairsMatchesPasswordNotJustId(): void
    {
        $translated = self::createTranslatedStub();
        $vol = $this->buildVolAnalysis([
            $this->buildJob(1, 'en', 'it', [['password' => 'correct']]),
        ]);

        self::assertSame([], self::invokeMethod($translated, 'getLangPairs', [1, 'wrong', $vol]));
    }


    public function testGetOutsourceConfirmUrlFormatsCorrectly(): void
    {
        $translated = self::createTranslatedStub();

        (new ReflectionProperty(Translated::class, 'OUTSOURCE_URL_CONFIRM'))
            ->setValue(null, 'https://example.com/confirm/%u/%s');

        $this->setProperty($translated, 'jobList', [
            ['jid' => 123, 'jpassword' => 'abc'],
            ['jid' => 456, 'jpassword' => 'def'],
        ]);

        $urls = $translated->getOutsourceConfirmUrl();

        self::assertCount(2, $urls);
        self::assertSame('https://example.com/confirm/123/abc', $urls[0]);
        self::assertSame('https://example.com/confirm/456/def', $urls[1]);
    }

    public function testGetOutsourceConfirmUrlEmptyJobList(): void
    {
        $translated = self::createTranslatedStub();

        (new ReflectionProperty(Translated::class, 'OUTSOURCE_URL_CONFIRM'))
            ->setValue(null, 'https://x.com/%u/%s');

        $this->setProperty($translated, 'jobList', []);

        self::assertSame([], $translated->getOutsourceConfirmUrl());
    }


    public function testSetFixedDeliveryReturnsSelf(): void
    {
        $translated = self::createTranslatedStub();
        $result = $translated->setFixedDelivery('1234567890000');

        self::assertSame($translated, $result);
        self::assertSame('1234567890000', (new ReflectionProperty($translated, 'fixedDelivery'))->getValue($translated));
    }

    public function testSetTypeOfServiceReturnsSelf(): void
    {
        $translated = self::createTranslatedStub();
        $result = $translated->setTypeOfService('premium');

        self::assertSame($translated, $result);
        self::assertSame('premium', (new ReflectionProperty($translated, 'typeOfService'))->getValue($translated));
    }


    public function testPrepareOutsourcedJobCartReturnsNullWhenNoLangPairs(): void
    {
        $translated = self::createTranslatedStub();
        $this->setProperty($translated, 'jobList', []);

        $result = self::invokeMethod($translated, '__prepareOutsourcedJobCart', [
            '999-pass-outsourced',
            $this->buildVolAnalysis(),
            'general',
            ['code' => 1, 'outsourced' => 1, 'price' => 10.0, 'delivery' => '2026-01-01', 'type_of_service' => 'professional', 'link_to_status' => 'https://x.com'],
        ]);

        self::assertNull($result);
    }

    public function testPrepareOutsourcedJobCartBuildsItem(): void
    {
        $translated = self::createTranslatedStub();
        $this->setProperty($translated, 'jobList', [['jid' => 50, 'jpassword' => 'pw']]);
        $this->setProperty($translated, 'currency', 'USD');
        $this->setProperty($translated, 'timezone', '1');

        $vol = $this->buildVolAnalysis([
            $this->buildJob(50, 'en-US', 'fr-FR', [['password' => 'pw', 'total_equivalent' => 300]]),
        ], 'MyProject');

        $apiResult = [
            'code'            => 1,
            'outsourced'      => 1,
            'price'           => 42.50,
            'delivery'        => '2026-06-01 12:00:00',
            'type_of_service' => 'premium',
            'link_to_status'  => 'https://status.example.com/123',
        ];

        $item = self::invokeMethod($translated, '__prepareOutsourcedJobCart', [
            '50-pw-outsourced', $vol, 'legal', $apiResult,
        ]);

        self::assertInstanceOf(ItemHTSQuoteJob::class, $item);
        self::assertSame('50-pw-outsourced', $item['id']);
        self::assertSame('MyProject', $item['project_name']);
        self::assertSame('en-US', $item['source']);
        self::assertSame('fr-FR', $item['target']);
        self::assertSame('legal', $item['subject']);
        self::assertSame('USD', $item['currency']);
        self::assertSame('1', $item['outsourced']);
        self::assertSame('premium', $item['typeOfService']);
        self::assertSame('42.5', $item['price']);
        self::assertSame('2026-06-01 12:00:00', $item['delivery']);
        self::assertSame('https://status.example.com/123', $item['link_to_status']);
    }


    public function testPrepareQuotedJobCartBuildsBasicItem(): void
    {
        $translated = self::createTranslatedStub();
        $this->setProperty($translated, 'jobList', [['jid' => 10, 'jpassword' => 'pp']]);
        $this->setProperty($translated, 'currency', 'EUR');
        $this->setProperty($translated, 'timezone', '2');
        $this->setProperty($translated, 'typeOfService', 'professional');

        $vol = $this->buildVolAnalysis([
            $this->buildJob(10, 'it-IT', 'en-US', [['password' => 'pp', 'total_equivalent' => 500]]),
        ], 'QuoteProject');

        $apiResult = [
            'code'                => 1,
            'quote_available'     => 0,
            'show_translator_data' => 0,
            'show_revisor_data'   => 0,
            'pid'                 => 99999,
            'showquote'           => 0,
            'translation'         => [],
            'revision'            => [],
        ];

        $item = self::invokeMethod($translated, '__prepareQuotedJobCart', [
            '10-pp-0', $vol, 'general', $apiResult,
        ]);

        self::assertInstanceOf(ItemHTSQuoteJob::class, $item);
        self::assertSame('10-pp-0', $item['id']);
        self::assertSame('QuoteProject', $item['project_name']);
        self::assertSame('it-IT', $item['source']);
        self::assertSame('en-US', $item['target']);
        self::assertSame('general', $item['subject']);
        self::assertSame('General', $item['subject_printable']);
        self::assertSame('EUR', $item['currency']);
        self::assertSame('0', $item['outsourced']);
        self::assertSame('0', $item['quote_available']);
        self::assertSame('professional', $item['typeOfService']);
    }

    public function testPrepareQuotedJobCartFillsTranslationData(): void
    {
        $translated = self::createTranslatedStub();
        $this->setProperty($translated, 'jobList', [['jid' => 10, 'jpassword' => 'pp']]);
        $this->setProperty($translated, 'currency', 'EUR');
        $this->setProperty($translated, 'timezone', '0');
        $this->setProperty($translated, 'typeOfService', 'professional');

        $vol = $this->buildVolAnalysis([
            $this->buildJob(10, 'en', 'it', [['password' => 'pp', 'total_equivalent' => 100]]),
        ]);

        $apiResult = [
            'code'                 => 1,
            'quote_available'      => 1,
            'show_translator_data' => 1,
            'show_revisor_data'    => 1,
            'pid'                  => 55555,
            'showquote'            => 1,
            'translation'          => [
                'price'                   => 25.0,
                'delivery'                => '2026-07-01 09:00:00',
                'translator_name'         => 'Mario Rossi',
                'translator_native_lang'  => 'it-IT',
                'translator_words_specific' => 5000,
                'translator_words_total'  => 80000,
                'translator_vote'         => 4.8,
                'translator_positive_feedbacks' => 95,
                'translator_total_feedbacks' => 100,
                'translator_experience_years' => 10,
                'translator_education'    => 'University',
                'chosen_subject'          => 'general',
                'translator_subjects'     => 'general,legal',
            ],
            'revision' => [
                'price'       => 5.0,
                'delivery'    => '2026-07-02 09:00:00',
                'revisor_vote' => 0.2,
            ],
        ];

        $item = self::invokeMethod($translated, '__prepareQuotedJobCart', [
            '10-pp-1234', $vol, 'general', $apiResult,
        ]);

        self::assertSame('25', $item['price']);
        self::assertSame('2026-07-01 09:00:00', $item['delivery']);
        self::assertSame('5', $item['r_price']);
        self::assertSame('55555', $item['quote_pid']);
        self::assertSame('1', $item['show_info']);
        self::assertSame('Mario Rossi', $item['t_name']);
        self::assertSame('it-IT', $item['t_native_lang']);
        self::assertSame('5000', $item['t_words_specific']);
        self::assertSame('4.8', $item['t_vote']);
        self::assertSame('0.2', $item['r_vote']);
        self::assertSame('1', $item['show_revisor_data']);
    }


    public function testAddCartElementToCartAddsAndDeletes(): void
    {
        $translated = self::createTranslatedStub();

        $item = new ItemHTSQuoteJob();
        $item['id'] = '100-abc-0';
        $item['quantity'] = 1;
        $item['price'] = 20;

        self::invokeMethod($translated, '__addCartElementToCart', [$item, 'test_add_cart', false]);

        // A cart built after the call, not before: Translated writes through its own instance, and a
        // Cart holds its items in memory, so an instance created earlier would never see the write.
        self::assertTrue(self::cart('test_add_cart')->itemExists('100-abc-0'));
    }

    public function testAddCartElementToCartDeletesOnPartialMatch(): void
    {
        $translated = self::createTranslatedStub();

        $old = new ItemHTSQuoteJob();
        $old['id'] = '100-abc-111';
        $old['quantity'] = 1;
        $old['price'] = 10;
        self::cart('test_partial')->addItem($old);

        self::assertTrue(self::cart('test_partial')->itemExists('100-abc-111'));

        $new = new ItemHTSQuoteJob();
        $new['id'] = '100-abc-outsourced';
        $new['quantity'] = 1;
        $new['price'] = 30;

        self::invokeMethod($translated, '__addCartElementToCart', [$new, 'test_partial', true]);

        $cart = self::cart('test_partial');
        self::assertFalse($cart->itemExists('100-abc-111'));
        self::assertTrue($cart->itemExists('100-abc-outsourced'));
    }

    public function testAddCartElementToCartThrowsOnInvalidIdFormat(): void
    {
        $translated = self::createTranslatedStub();

        $item = new ItemHTSQuoteJob();
        $item['id'] = 'nohyphen';
        $item['quantity'] = 1;
        $item['price'] = 10;

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid cart element ID format');

        self::invokeMethod($translated, '__addCartElementToCart', [$item, 'outsource_to_external_cache', true]);
    }

    public function testAddCartElementPopulatesBothCartsAndQuoteResult(): void
    {
        $translated = self::createTranslatedStub();
        $this->setProperty($translated, '_quote_result', []);

        self::cart('outsource_to_external')->emptyCart();
        self::cart('outsource_to_external_cache')->emptyCart();

        $item = new ItemHTSQuoteJob();
        $item['id'] = '77-zz-0';
        $item['quantity'] = 1;
        $item['price'] = 15;

        self::invokeMethod($translated, '__addCartElement', [$item, false]);

        self::assertTrue(self::cart('outsource_to_external')->itemExists('77-zz-0'));
        self::assertTrue(self::cart('outsource_to_external_cache')->itemExists('77-zz-0'));

        $quoteResult = (new ReflectionProperty($translated, '_quote_result'))->getValue($translated);
        self::assertCount(1, $quoteResult);
        self::assertIsArray($quoteResult[0]);
        self::assertInstanceOf(ItemHTSQuoteJob::class, $quoteResult[0][0]);
    }


    public function testUpdateCartElementsThrowsWhenCartItemIsNull(): void
    {
        $translated = self::createTranslatedStub();
        self::cart('outsource_to_external_cache')->emptyCart();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Cart item not found');

        self::invokeMethod($translated, '__updateCartElements', ['nonexistent-id', 'EUR', '0']);
    }

    public function testUpdateCartElementsUpdatesCurrencyAndTimezone(): void
    {
        $translated = self::createTranslatedStub();
        $this->setProperty($translated, '_quote_result', []);

        self::cart('outsource_to_external')->emptyCart();
        self::cart('outsource_to_external_cache')->emptyCart();

        $item = new ItemHTSQuoteJob();
        $item['id'] = '55-xx-0';
        $item['quantity'] = 1;
        $item['price'] = 10;
        $item['currency'] = 'EUR';
        $item['timezone'] = '0';
        $item['typeOfService'] = 'professional';
        self::cart('outsource_to_external_cache')->addItem($item);

        self::invokeMethod($translated, '__updateCartElements', ['55-xx-0', 'USD', '5', 'premium']);

        $updated = self::cart('outsource_to_external_cache')->getItem('55-xx-0');
        self::assertNotNull($updated);
        self::assertSame('USD', $updated['currency']);
        self::assertSame('5', $updated['timezone']);
        self::assertSame('premium', $updated['typeOfService']);
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    public function testConstructorSetsUrlsAndCurlOptions(): void
    {
        \Utils\Registry\AppConfig::$HTTPHOST = 'https://test.matecat.com';
        \Utils\Registry\AppConfig::$BASEURL = '/';
        \Utils\Registry\AppConfig::$BUILD_NUMBER = '42';

        $translated = new Translated(self::$store);

        self::assertSame('https://test.matecat.com/webhooks/outsource/success', $translated->getOutsourceLoginUrlOk());
        self::assertSame('https://test.matecat.com/webhooks/outsource/failure', $translated->getOutsourceLoginUrlKo());

        $curlOpts = (new ReflectionProperty($translated, '_curlOptions'))->getValue($translated);
        self::assertSame(true, $curlOpts[CURLOPT_RETURNTRANSFER]);
        self::assertSame(10, $curlOpts[CURLOPT_TIMEOUT]);
        self::assertSame(5, $curlOpts[CURLOPT_CONNECTTIMEOUT]);
        self::assertStringContainsString('Matecat-Cattool/v42', $curlOpts[CURLOPT_USERAGENT]);
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    public function testPerformQuoteThrowsWhenFeaturesNull(): void
    {
        \Utils\Registry\AppConfig::$HTTPHOST = 'https://test.matecat.com';
        \Utils\Registry\AppConfig::$BASEURL = '/';
        \Utils\Registry\AppConfig::$BUILD_NUMBER = '1';

        $translated = new Translated(self::$store);
        $this->setProperty($translated, 'jobList', [['jid' => 1, 'jpassword' => 'p']]);
        $this->setProperty($translated, 'pid', 999);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('FeatureSet is required');

        $translated->performQuote();
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    public function testProcessOutsourcedJobsWithEmptyJobList(): void
    {
        \Utils\Registry\AppConfig::$HTTPHOST = 'https://test.matecat.com';
        \Utils\Registry\AppConfig::$BASEURL = '/';
        \Utils\Registry\AppConfig::$BUILD_NUMBER = '1';

        $translated = new Translated(self::$store);
        $this->setProperty($translated, 'jobList', []);
        $this->setProperty($translated, 'currency', 'EUR');
        $this->setProperty($translated, 'timezone', '0');

        self::invokeMethod($translated, '__processOutsourcedJobs', ['general', $this->buildVolAnalysis()]);

        self::assertTrue(true);
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    public function testProcessNormalJobsWithEmptyJobList(): void
    {
        \Utils\Registry\AppConfig::$HTTPHOST = 'https://test.matecat.com';
        \Utils\Registry\AppConfig::$BASEURL = '/';
        \Utils\Registry\AppConfig::$BUILD_NUMBER = '1';

        $translated = new Translated(self::$store);
        $this->setProperty($translated, 'jobList', []);
        $this->setProperty($translated, 'fixedDelivery', '0');

        self::invokeMethod($translated, '__processNormalJobs', ['general', $this->buildVolAnalysis()]);

        self::assertTrue(true);
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    public function testProcessOutsourcedJobsSkipsCachedItems(): void
    {
        \Utils\Registry\AppConfig::$HTTPHOST = 'https://test.matecat.com';
        \Utils\Registry\AppConfig::$BASEURL = '/';
        \Utils\Registry\AppConfig::$BUILD_NUMBER = '1';

        $translated = new Translated(self::$store);
        $this->setProperty($translated, 'currency', 'EUR');
        $this->setProperty($translated, 'timezone', '0');
        $this->setProperty($translated, 'jobList', [['jid' => 10, 'jpassword' => 'pw']]);
        $this->setProperty($translated, '_quote_result', []);

        $cachedItem = new ItemHTSQuoteJob();
        $cachedItem['id'] = '10-pw-outsourced';
        $cachedItem['quantity'] = 1;
        $cachedItem['price'] = 50;
        $cachedItem['currency'] = 'EUR';
        $cachedItem['timezone'] = '0';
        $cachedItem['typeOfService'] = 'professional';
        self::cart('outsource_to_external_cache')->addItem($cachedItem);

        self::invokeMethod($translated, '__processOutsourcedJobs', [
            'general',
            $this->buildVolAnalysis([
                $this->buildJob(10, 'en', 'it', [['password' => 'pw', 'total_equivalent' => 100]]),
            ]),
        ]);

        self::assertTrue(self::cart('outsource_to_external_cache')->itemExists('10-pw-outsourced'));
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    public function testProcessNormalJobsSkipsOutsourcedAndCachedItems(): void
    {
        \Utils\Registry\AppConfig::$HTTPHOST = 'https://test.matecat.com';
        \Utils\Registry\AppConfig::$BASEURL = '/';
        \Utils\Registry\AppConfig::$BUILD_NUMBER = '1';

        $translated = new Translated(self::$store);
        $this->setProperty($translated, 'fixedDelivery', '0');
        $this->setProperty($translated, 'typeOfService', 'professional');
        $this->setProperty($translated, 'currency', 'EUR');
        $this->setProperty($translated, 'timezone', '0');
        $this->setProperty($translated, 'jobList', [['jid' => 20, 'jpassword' => 'pw2']]);
        $this->setProperty($translated, '_quote_result', []);

        $cachedItem = new ItemHTSQuoteJob();
        $cachedItem['id'] = '20-pw2-outsourced';
        $cachedItem['quantity'] = 1;
        $cachedItem['price'] = 30;
        $cachedItem['currency'] = 'EUR';
        $cachedItem['timezone'] = '0';
        $cachedItem['typeOfService'] = 'professional';
        self::cart('outsource_to_external_cache')->addItem($cachedItem);

        self::invokeMethod($translated, '__processNormalJobs', [
            'general',
            $this->buildVolAnalysis([
                $this->buildJob(20, 'en', 'fr', [['password' => 'pw2', 'total_equivalent' => 200]]),
            ]),
        ]);

        self::assertTrue(self::cart('outsource_to_external_cache')->itemExists('20-pw2-outsourced'));
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    public function testProcessNormalJobsSkipsQuoteCachedItems(): void
    {
        \Utils\Registry\AppConfig::$HTTPHOST = 'https://test.matecat.com';
        \Utils\Registry\AppConfig::$BASEURL = '/';
        \Utils\Registry\AppConfig::$BUILD_NUMBER = '1';

        $translated = new Translated(self::$store);
        $this->setProperty($translated, 'fixedDelivery', '555');
        $this->setProperty($translated, 'typeOfService', 'professional');
        $this->setProperty($translated, 'currency', 'GBP');
        $this->setProperty($translated, 'timezone', '3');
        $this->setProperty($translated, 'jobList', [['jid' => 30, 'jpassword' => 'pw3']]);
        $this->setProperty($translated, '_quote_result', []);

        $cachedQuote = new ItemHTSQuoteJob();
        $cachedQuote['id'] = '30-pw3-555';
        $cachedQuote['quantity'] = 1;
        $cachedQuote['price'] = 25;
        $cachedQuote['currency'] = 'EUR';
        $cachedQuote['timezone'] = '0';
        $cachedQuote['typeOfService'] = 'professional';
        self::cart('outsource_to_external_cache')->addItem($cachedQuote);

        self::invokeMethod($translated, '__processNormalJobs', [
            'general',
            $this->buildVolAnalysis([
                $this->buildJob(30, 'en', 'de', [['password' => 'pw3', 'total_equivalent' => 150]]),
            ]),
        ]);

        $updated = self::cart('outsource_to_external_cache')->getItem('30-pw3-555');
        self::assertNotNull($updated);
        self::assertSame('GBP', $updated['currency']);
        self::assertSame('3', $updated['timezone']);
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    public function testProcessNormalJobsSkipsWhenNoLangPairs(): void
    {
        \Utils\Registry\AppConfig::$HTTPHOST = 'https://test.matecat.com';
        \Utils\Registry\AppConfig::$BASEURL = '/';
        \Utils\Registry\AppConfig::$BUILD_NUMBER = '1';

        $translated = new Translated(self::$store);
        $this->setProperty($translated, 'fixedDelivery', '0');
        $this->setProperty($translated, 'typeOfService', 'professional');
        $this->setProperty($translated, 'currency', 'EUR');
        $this->setProperty($translated, 'timezone', '0');
        $this->setProperty($translated, 'pid', 1);
        $this->setProperty($translated, 'ppassword', 'pp');
        $this->setProperty($translated, 'jobList', [['jid' => 99, 'jpassword' => 'nomatch']]);

        self::invokeMethod($translated, '__processNormalJobs', [
            'general',
            $this->buildVolAnalysis([
                $this->buildJob(1, 'en', 'fr', [['password' => 'other']]),
            ]),
        ]);

        self::assertTrue(true);
    }

    /**
     * The vendor says job 88 is outsourced, but no job of the volume analysis matches its
     * password, so there is no language pair to build the cart item with: the reply is logged and
     * the job is skipped.
     */
    #[RunInSeparateProcess]
    public function testProcessOutsourcedJobsSkipsWhenNoLangPairsForUncachedJob(): void
    {
        $log = $this->captureLog('outsource');
        $translated = $this->buildTranslatedForJob(88, 'pw');
        $this->replyFromFile($translated, (string)json_encode([
            'code' => 1,
            'outsourced' => 1,
            'price' => 12.5,
            'delivery' => '2030-01-01 10:00:00',
            'type_of_service' => 'premium',
            'link_to_status' => 'https://example.test/status',
        ]));

        self::invokeMethod($translated, '__processOutsourcedJobs', [
            'general',
            $this->buildVolAnalysis([
                $this->buildJob(88, 'en', 'it', [['password' => 'other', 'total_equivalent' => 50]]),
            ]),
        ]);

        self::assertFalse(self::cart('outsource_to_external_cache')->itemExists('88-pw-outsourced'));
        self::assertTrue($log->hasDebugThatContains('"outsourced":1'));
    }

    #[RunInSeparateProcess]
    public function testProcessOutsourcedJobsCachesAJobTheVendorReportsAsOutsourced(): void
    {
        $log = $this->captureLog('outsource');
        $translated = $this->buildTranslatedForJob(41, 'pw41');
        $this->replyFromFile($translated, (string)json_encode([
            'code' => 1,
            'outsourced' => 1,
            'price' => 12.5,
            'delivery' => '2030-01-01 10:00:00',
            'type_of_service' => 'premium',
            'link_to_status' => 'https://example.test/status',
        ]));

        self::invokeMethod($translated, '__processOutsourcedJobs', [
            'general',
            $this->buildVolAnalysis([
                $this->buildJob(41, 'en', 'it', [['password' => 'pw41', 'total_equivalent' => 100]]),
            ]),
        ]);

        $item = self::cart('outsource_to_external_cache')->getItem('41-pw41-outsourced');
        self::assertNotNull($item);
        self::assertSame('premium', $item['typeOfService']);
        self::assertTrue($log->hasDebugThatContains('"outsourced":1'));
    }

    #[RunInSeparateProcess]
    public function testProcessNormalJobsCachesTheQuoteTheVendorReturns(): void
    {
        $log = $this->captureLog('outsource');
        $translated = $this->buildTranslatedForJob(42, 'pw42');
        $this->replyFromFile($translated, (string)json_encode([
            'code' => 1,
            'quote_available' => 1,
            'pid' => 7,
            'showquote' => 1,
            'show_translator_data' => 0,
            'translation' => ['price' => 20.0, 'delivery' => '2030-01-02 10:00:00'],
            'revision' => ['price' => 5.0, 'delivery' => '2030-01-03 10:00:00'],
        ]));

        self::invokeMethod($translated, '__processNormalJobs', [
            'general',
            $this->buildVolAnalysis([
                $this->buildJob(42, 'en', 'fr', [['password' => 'pw42', 'total_equivalent' => 100]]),
            ]),
        ]);

        $item = self::cart('outsource_to_external_cache')->getItem('42-pw42-0');
        self::assertNotNull($item);
        self::assertEquals(20.0, $item['price']);
        self::assertTrue($log->hasDebugThatContains('Not Found in Cache. Call url for Quote'));
        self::assertTrue($log->hasDebugThatContains('"quote_available":1'));
        // An object is logged as a structured entry, under this generic message, with its fields as context.
        self::assertTrue($log->hasRecordThatPasses(
            fn(LogRecord $record): bool => $record->message === 'Log Entry:' && ($record->context['id'] ?? null) === '42-pw42-0',
            Level::Debug
        ), 'the cart item is logged');
    }

    #[RunInSeparateProcess]
    public function testProcessNormalJobsSkipsTheQuoteWhenTheVendorReturnsAnError(): void
    {
        $log = $this->captureLog('outsource');
        $translated = $this->buildTranslatedForJob(43, 'pw43');
        $this->replyFromFile($translated, (string)json_encode(['code' => 0]));

        self::invokeMethod($translated, '__processNormalJobs', [
            'general',
            $this->buildVolAnalysis([
                $this->buildJob(43, 'en', 'de', [['password' => 'pw43', 'total_equivalent' => 100]]),
            ]),
        ]);

        self::assertFalse(self::cart('outsource_to_external_cache')->itemExists('43-pw43-0'));
        self::assertTrue($log->hasWarningThatContains('HTS returned an error. Skip quote'));
    }

    #[RunInSeparateProcess]
    public function testProcessNormalJobsLogsACurlErrorAndSkipsTheQuote(): void
    {
        $log = $this->captureLog('outsource');
        $translated = $this->buildTranslatedForJob(44, 'pw44');
        // No file is written, so curl fails to read it.
        $file = $this->replyFromFile($translated, null);

        self::invokeMethod($translated, '__processNormalJobs', [
            'general',
            $this->buildVolAnalysis([
                $this->buildJob(44, 'en', 'es', [['password' => 'pw44', 'total_equivalent' => 100]]),
            ]),
        ]);

        self::assertFalse(self::cart('outsource_to_external_cache')->itemExists('44-pw44-0'));
        // The curl error is an array, so it is logged under 'Log Entry:' with the array as context.
        self::assertTrue($log->hasRecordThatPasses(
            fn(LogRecord $record): bool => ($record->context['errno'] ?? null) === CURLE_FILE_COULDNT_READ_FILE
                && str_contains((string)($record->context['error'] ?? ''), $file),
            Level::Error
        ));
    }

    /**
     * A plugin's provider builds its quotes from the same project data: a subclass must reach it.
     */
    public function testSubclassReadsTheProjectData(): void
    {
        $provider = new class (self::$store) extends Translated {
            /**
             * @return array{0: string, 1: array<string, mixed>}
             */
            public function projectData(): array
            {
                return $this->__getProjectData();
            }
        };

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('FeatureSet is required');

        $provider->projectData();
    }
}
