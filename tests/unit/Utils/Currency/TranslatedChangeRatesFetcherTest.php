<?php

namespace Utils\Currency;

use Matecat\TestHelpers\AbstractTest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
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

        self::assertSame('', $fetcher->getChangeRates());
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
            'a list'             => ['[1.0711, 172.65]'],
            'not a currency code' => ['{"usd":"1.0711"}'],
            'a code with a newline' => ['{"USD\\n":"1.0711"}'],
            'a zero rate'        => ['{"USD":"0"}'],
            'a negative rate'    => ['{"USD":"-1.0711"}'],
        ];
    }

    #[Test]
    public function readsTheRatesOverHttp(): void
    {
        [$server, $url] = self::serve(200, '{"USD":"1.0711"}');
        try {
            AppConfig::$TRANSLATED_WEBAPI_URL = $url;
            $fetcher = new TranslatedChangeRatesFetcher();

            $fetcher->fetchChangeRates();

            self::assertSame(['USD' => '1.0711', 'EUR' => '1'], json_decode($fetcher->getChangeRates(), true));
        } finally {
            proc_terminate($server);
        }
    }

    #[Test]
    public function anAnswerThatIsNotOkIsNoAnswer(): void
    {
        [$server, $url] = self::serve(503, '{"USD":"1.0711"}');
        try {
            $request = new ReflectionMethod(TranslatedChangeRatesFetcher::class, 'request');

            self::assertNull($request->invoke(new TranslatedChangeRatesFetcher(), $url . '/utils/getRates'));
        } finally {
            proc_terminate($server);
        }
    }

    /**
     * PHP's own web server on a free port of 127.0.0.1, answering every path with the status and the body given
     *
     * @return array{0: resource, 1: string} the process and its address
     */
    private static function serve(int $status, string $body): array
    {
        $dir = sys_get_temp_dir() . '/change-rates-' . uniqid();
        mkdir($dir);
        file_put_contents("$dir/router.php", '<?php http_response_code((int)getenv("STATUS")); echo getenv("BODY");');

        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($socket);
        $port = (int)substr((string)strrchr((string)stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);

        $server = proc_open(
            [PHP_BINARY, '-S', "127.0.0.1:$port", "$dir/router.php"],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            $dir,
            ['STATUS' => (string)$status, 'BODY' => $body]
        );
        self::assertIsResource($server);

        // the server takes a moment to listen
        for ($i = 0; $i < 50; $i++) {
            $connection = @fsockopen('127.0.0.1', $port, $errno, $error, 0.1);
            if ($connection !== false) {
                fclose($connection);
                break;
            }
            usleep(100000);
        }

        return [$server, "http://127.0.0.1:$port"];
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
