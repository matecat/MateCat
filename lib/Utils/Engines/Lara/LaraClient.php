<?php
/**
 * Created by PhpStorm.
 * This class extends the Translator class and provides an implementation
 * for interacting with the LARA translation engine. It initializes the
 * HTTP client and manages memories, documents, and glossaries.
 *
 * @author Domenico Lupinetti
 * @contact domenico@translated.net / ostico@gmail.com
 * @date   27/08/25
 * @time   16:09
 */

namespace Utils\Engines\Lara;

use Lara\AccessKey;
use Lara\AuthToken;
use Lara\Documents;
use Lara\Glossaries;
use Lara\Internal\HttpClient;
use Lara\LaraException;
use Lara\Memories;
use Lara\QualityEstimationResult;
use Lara\Translator;
use Utils\Registry\AppConfig;

class LaraClient extends Translator
{

    /**
     * Constructor for the LaraClient class.
     * Initializes the HTTP client and sets up memories, documents, and glossaries.
     *
     * @param AccessKey $credentials The credentials required for authentication.
     *
     * @throws LaraException
     * @noinspection PhpMissingParentConstructorInspection
     */
    public function __construct(AccessKey $credentials)
    {
        $this->client = new class('https://api.laratranslate.com', $credentials) extends HttpClient implements HttpClientInterface {

            public function __construct(string $baseUrl, AccessKey|AuthToken|null $credentials = null)
            {
                parent::__construct($baseUrl, $credentials);
            }

            public function authenticate(): string
            {
                return parent::authenticate();
            }

        };

        // Sets an extra header for the HTTP client using the pre-shared key.
        $this->client->setExtraHeader(Headers::LARA_PRE_SHARED_KEY_HEADER, AppConfig::$LARA_PRE_SHARED_KEY_HEADER);
        $this->client->setExtraHeader(Headers::LARA_MEMORIES_IDS, "");

        $this->memories = new Memories($this->client);
        $this->documents = new Documents($this->client);
        $this->glossaries = new Glossaries($this->client);
    }

    /**
     * Retrieves the HTTP client instance.
     *
     * @return HttpClientInterface & HttpClient
     */
    public function getHttpClient(): HttpClientInterface & HttpClient
    {
        /** @var HttpClientInterface & HttpClient */
        return $this->client;
    }

    /**
     * Lara quality estimation scored with the given Purfect model, or with Lara's default model when null.
     * The header is removed after the call: this client also translates and must not send it there.
     *
     * @param string|string[] $source
     * @param string|string[] $target
     * @param string|string[] $sentence
     * @param string|string[] $translation
     *
     * @return QualityEstimationResult|QualityEstimationResult[]
     * @throws LaraException
     */
    public function qualityEstimation($source, $target, $sentence, $translation, ?string $purfectVersion = null): QualityEstimationResult|array
    {
        if ($purfectVersion !== null) {
            $this->client->setExtraHeader(Headers::LARA_PURFECT_VERSION_HEADER, $purfectVersion);
        }

        try {
            return parent::qualityEstimation($source, $target, $sentence, $translation);
        } finally {
            $this->client->resetExtraHeader(Headers::LARA_PURFECT_VERSION_HEADER);
        }
    }

}
