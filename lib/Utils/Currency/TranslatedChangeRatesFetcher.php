<?php

namespace Utils\Currency;

use Utils\Registry\AppConfig;

/**
 * Created by PhpStorm.
 * User: lorenzo
 * Date: 10/11/14
 * Time: 17.52
 */
class TranslatedChangeRatesFetcher extends ChangeRatesFetcher
{

    /**
     * Reads the change rates against EUR from the webapi of translated.com, the ones its order page shows, and keeps
     * them as JSON. EUR is not among them, and the outsource panel divides by it: it is added at 1.
     */
    public function fetchChangeRates(): void
    {
        $body = $this->request(rtrim(AppConfig::$TRANSLATED_WEBAPI_URL, '/') . '/utils/getRates');
        if ($body === null) {
            return;
        }

        // SAMPLE OUTPUT
        //  {
        //      "USD": "1.1085",
        //      "JPY": "133.38",
        //      ..... etc .....
        //  }
        $rates = json_decode($body, true);

        // an error of webapi is an object too: only a map of currency codes to positive rates is kept
        $isRate = fn(mixed $rate, int|string $currency): bool => is_string($currency) && preg_match('/\A[A-Z]{3}\z/', $currency) === 1 && is_numeric($rate) && $rate > 0;
        if (!is_array($rates) || $rates === [] || count(array_filter($rates, $isRate, ARRAY_FILTER_USE_BOTH)) !== count($rates)) {
            return;
        }

        $rates['EUR'] ??= '1';
        $this->changeRates = json_encode($rates) ?: '';
    }

    /**
     * The body of a successful answer of $url, null for any failure
     *
     * @param non-empty-string $url
     *
     * @return string|null
     */
    protected function request(string $url): ?string
    {
        $ch = curl_init();

        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 5);

        $body = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);

        curl_close($ch);

        return is_string($body) && $status === 200 ? $body : null;
    }

}
