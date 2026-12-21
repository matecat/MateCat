<?php

namespace Utils\Currency;

use Matecat\TestHelpers\AbstractTest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use ReflectionProperty;
use Utils\Registry\AppConfig;

class TranslatedChangeRatesFetcherTest extends AbstractTest
{
    private string $webapiUrl;

    protected function setUp(): void
    {
        parent::setUp();
        $this->webapiUrl = AppConfig::$TRANSLATED_WEBAPI_URL;
        AppConfig::$TRANSLATED_WEBAPI_URL = 'https://webapi.example.test/';
    }

    protected function tearDown(): void
    {
        AppConfig::$TRANSLATED_WEBAPI_URL = $this->webapiUrl;
        parent::tearDown();
    }

    #[Test]
    public function readsTheRatesOfWebapiAndAddsTheEuro(): void
    {
        $fetcher = new StubbedTranslatedChangeRatesFetcher('{"USD":"1.0711","JPY":"172.65"}');

        $fetcher->fetchChangeRates();

        self::assertSame(['https://webapi.example.test/utils/getRates'], $fetcher->requestedUrls);
        self::assertSame(['USD' => '1.0711', 'JPY' => '172.65', 'EUR' => '1'], json_decode($fetcher->getChangeRates(), true));
    }

    #[Test]
    public function keepsTheEuroWebapiGives(): void
    {
        $fetcher = new StubbedTranslatedChangeRatesFetcher('{"EUR":"1.0000","USD":"1.0711"}');

        $fetcher->fetchChangeRates();

        self::assertSame(['EUR' => '1.0000', 'USD' => '1.0711'], json_decode($fetcher->getChangeRates(), true));
    }

    #[Test]
    #[DataProvider('noRatesProvider')]
    public function keepsNoRatesWhenWebapiGivesNone(?string $body): void
    {
        $fetcher = new StubbedTranslatedChangeRatesFetcher($body);

        $fetcher->fetchChangeRates();

        self::assertFalse((new ReflectionProperty(ChangeRatesFetcher::class, 'changeRates'))->isInitialized($fetcher));
    }

    /**
     * @return array<string, array{0: ?string}>
     */
    public static function noRatesProvider(): array
    {
        return [
            'no answer'          => [null],
            'not json'           => ['<html>bad gateway</html>'],
            'an error of webapi' => ['{"error":"ERR_UTILS_GET_RATES_1","id_transaction":"abc"}'],
            'no rates'           => ['{}'],
            'a rate not a number' => ['{"USD":"1.0711","JPY":"n/a"}'],
        ];
    }
}

class StubbedTranslatedChangeRatesFetcher extends TranslatedChangeRatesFetcher
{
    /**
     * @var list<string>
     */
    public array $requestedUrls = [];

    public function __construct(private readonly ?string $body)
    {
    }

    protected function request(string $url): ?string
    {
        $this->requestedUrls[] = $url;

        return $this->body;
    }
}
