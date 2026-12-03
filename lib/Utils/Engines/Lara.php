<?php

namespace Utils\Engines;

use Exception;
use InvalidArgumentException;
use Model\DataAccess\IDatabase;
use Lara\AccessKey;
use Lara\Glossary;
use Lara\Internal\HttpClient;
use Lara\LaraApiException;
use Lara\LaraException;
use Lara\TextBlock;
use Lara\TranslateOptions;
use Model\Engines\Structs\MMTStruct;
use Model\Jobs\JobDao;
use Model\Jobs\JobSettingsResolver;
use Model\Jobs\JobsMetadataMarshaller;
use Model\Projects\MetadataDao;
use Model\Projects\ProjectDao;
use Model\Projects\ProjectsMetadataMarshaller;
use Model\TmKeyManagement\MemoryKeyStruct;
use Model\Users\UserDao;
use Model\Users\UserStruct;
use ReflectionException;
use RuntimeException;
use SplFileObject;
use Stomp\Transport\Message;
use Throwable;
use TypeError;
use Utils\ActiveMQ\AMQHandler;
use Utils\Constants\Constants;
use Utils\Constants\EngineConstants;
use Utils\Engines\Lara\Headers;
use Utils\Engines\Lara\HttpClientInterface;
use Utils\Engines\Lara\LaraClient;
use Utils\Engines\MMT as MMTEngine;
use Utils\Engines\Results\MyMemory\GetMemoryResponse;
use Utils\Engines\Results\MyMemory\Matches;
use Utils\Redis\RedisHandler;
use Utils\Registry\AppConfig;
use Utils\TmKeyManagement\TmKeyManager;
use Utils\TmKeyManagement\TmKeyStruct;

/**
 * Created by PhpStorm.
 * @author Domenico Lupinetti (hashashiyyin) domenico@translated.net / ostico@gmail.com
 * Date: 04/12/24
 * Time: 17:56
 */
class Lara extends AbstractEngine
{
    public const string DEFAULT_STYLE = "faithful";

    private const array ALLOWED_STYLES = [
        'faithful',
        'fluid',
        'creative',
    ];

    private const array ALLOWED_MODELS = [
        'prosa',
        'think',
    ];

    /**
     * @inheritdoc
     * @see AbstractEngine::$_isAdaptiveMT
     * @var bool
     */
    protected bool $_isAdaptiveMT = true;

    private ?LaraClient $clientLoaded = null;

    /**
     * @var ?MMTEngine
     */
    private ?MMTEngine $mmt_SET_PrivateLicense = null;

    /**
     * The ModernMT engine that scores Lara translations, built on first use.
     */
    private ?MMTEngine $mmt_QualityEstimation = null;

    /**
     * Whether the missing ModernMT license was already logged, so an analysis logs it once, not once per segment.
     */
    private bool $mmtLicenseMissingLogged = false;

    /**
     * @var bool
     */
    protected bool $_skipAnalysis = false;

    /**
     * @throws Exception
     * @throws TypeError
     */
    public function __construct($engineRecord, IDatabase $database)
    {
        parent::__construct($engineRecord, $database);

        if ($this->getEngineRecord()->type != EngineConstants::MT) {
            throw new Exception(
                "Engine {$this->getEngineRecord()->id} is not a MT engine, found {$this->getEngineRecord()->type} -> {$this->getEngineRecord()->class_load}"
            );
        }
    }

    /**
     * Retrieves the internal HTTP client instance used for making requests.
     * This method abstracts the retrieval of the HttpClient from the underlying client structure.
     *
     * @return HttpClient & HttpClientInterface An instance of the HttpClient used internally for HTTP operations.
     * @throws Exception
     */
    public function getInternalClient(): HttpClient & HttpClientInterface
    {
        return $this->_getClient()->getHttpClient();
    }

    /**
     * Returns the Lara client this engine translates with, so a caller in the same run can reuse its
     * authentication instead of building a second client.
     *
     * Example: $score = $laraEngine->getLaraClient()->qualityEstimation('en-US', 'it-IT', 'Hello', 'Ciao');
     *
     * @throws Exception
     */
    public function getLaraClient(): LaraClient
    {
        return $this->_getClient();
    }

    /**
     * Get MMTServiceApi client
     *
     * @return LaraClient
     * @throws LaraException
     * @throws Exception
     */
    protected function _getClient(): LaraClient
    {
        if (!empty($this->clientLoaded)) {
            return $this->clientLoaded;
        }

        $extraParams = $this->getEngineRecord()->getExtraParamsAsArray();
        $credentials = new AccessKey($extraParams['Lara-AccessKeyId'], $extraParams['Lara-AccessKeySecret']);

        if (!empty($extraParams['MMT-License'])) {
            $mmtStruct = MMTStruct::getStruct();
            $mmtStruct->type = EngineConstants::MT;
            $mmtStruct->extra_parameters = [
                'MMT-License' => $extraParams['MMT-License'],
            ];
            /**
             * @var MMTEngine $engine
             */
            $engine = EnginesFactory::createTempInstance($mmtStruct, $this->database);
            $this->mmt_SET_PrivateLicense = $engine;
        }

        $this->clientLoaded = new LaraClient($credentials);
        return $this->clientLoaded;
    }

    /**
     * Get the available languages in MMT
     *
     * @return array<int, string>
     * @throws LaraException
     * @throws ReflectionException
     * @throws Exception
     */
    public function getAvailableLanguages(): array
    {
        $value = [];

        try {
            $value = $this->readLanguagesCache();
        } catch (Throwable $t) {
            $this->logger->warning(
                'Lara getAvailableLanguages: cache read failed, falling back to live fetch',
                ['exception' => $t->getMessage()]
            );
        }

        if (!empty($value)) {
            return $value;
        }

        $client = $this->_getClient();
        $value = $client->getLanguages();

        if (!empty($value)) {
            $value = array_map(function ($v) {
                $code = explode('-', $v);

                return $code[0];
            }, $value);
            $value = array_unique($value);
        }

        (new RedisHandler())->getConnection()->setex("lara_languages", 86400, serialize($value));

        return $value;
    }

    /**
     * Read the cached language list.
     *
     * Extracted as a seam so a cache read / deserialization failure can be exercised in tests.
     *
     * @return array<int, string>
     * @throws ReflectionException
     * @throws Exception
     */
    protected function readLanguagesCache(): array
    {
        $cached = (new RedisHandler())->getConnection()->get("lara_languages");

        if (is_string($cached)) {
            $value = unserialize($cached, ['allowed_classes' => false]);
            if (is_array($value)) {
                return $value;
            }
        }

        return [];
    }

    protected function _decode(mixed $rawValue, array $parameters = [], $function = null): array
    {
        // Not used since Lara works with an external client (through composer)
        return [];
    }

    /**
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    private function configureContribution(array $config = []): array
    {
        // Branch-specific values
        if ($this->_isAnalysis) {
            $config['keys'] = $this->reMapKeyList($config['id_user'] ?? []);
        } else {
            //get the Owner Keys from the Job
            $config['keys'] = $this->reMapKeyList($config['keys'] ?? []);
        }

        return $config;
    }

    /**
     * @inheritDoc
     *
     * @param array<string, mixed> $_config
     *
     * @return GetMemoryResponse
     * @throws ReflectionException
     * @throws LaraException
     * @throws Exception
     * @throws TypeError
     */
    public function get(array $_config): GetMemoryResponse
    {
        // temporary disable ur-Latn-PK
        if (isset($_config['target']) && $_config['target'] === "ur-Latn-PK") {
            return new GetMemoryResponse(null);
        }

        if ($this->_isAnalysis && $this->_skipAnalysis) {
            return new GetMemoryResponse(null);
        }

        $metadataDao = new MetadataDao($this->database);
        $laraStyle = $_config['lara_style'] ?? null;
        $laraStyleGuidelineId = $_config['lara_style_guideline_id'] ?? null;
        $laraModel = $_config['lara_model'] ?? '';

        // Projects segmented by paragraph send whole paragraphs to Lara: ask Lara to treat them as
        // multiline, it is not trained to split a single large block of text by itself.
        // Computed for both branches below because both log it.
        $multiline = !empty($_config['id_project'])
            && $metadataDao->setCacheTTL(86400)
                ->getValue($_config['id_project'], ProjectsMetadataMarshaller::SEGMENTATION_RULE->value)
            === Constants::SEG_RULE_PARAGRAPH;

        if (empty($_config['translation'])) {
            // This is a normal request, not Lara Think
            $reasoning = false;

            // init lara client and mmt fallback
            $client = $this->_getClient();

            $_config = $this->configureContribution($_config);

            // Send the selected memory IDs to Lara via a custom request header.
            $laraClient = $client->getHttpClient();
            $laraClient->setExtraHeader(Headers::LARA_MEMORIES_IDS, implode(',', $_config['keys']));

            try {
                // call lara
                $translateOptions = new TranslateOptions();
                $translateOptions->setAdaptTo($_config['keys']);
                $translateOptions->setMultiline($multiline);
                $translateOptions->setContentType('application/xliff+xml');
                $headers = new Headers();

                if (!empty($_config['tuid']) and is_string($_config['tuid'])) {
                    $headers->setTuid($_config['tuid']);
                }

                $translateOptions->setHeaders($headers->getArrayCopy());

                // Glossaries are overridable per job so the project owner can change them after
                // creation, falling back to the project's creation-time value where they were not.
                $laraGlossaries = (new JobSettingsResolver($this->database))
                    ->resolveFromEngineConfig($_config, JobsMetadataMarshaller::LARA_GLOSSARIES->value);

                // A job stores `[]` to shadow a project that has glossaries, so the guard here is
                // what turns that override into an omitted parameter: the SDK forwards whatever
                // getGlossaries() returns, and `[]` would go out as "glossaries": []. It also covers
                // a legacy project row the marshaller could not decode, which arrives as null.
                if (!empty($laraGlossaries)) {
                    $translateOptions->setGlossaries($laraGlossaries);
                }

                if ($laraStyle !== null) {
                    $translateOptions->setStyle($laraStyle);
                }

                if($laraStyleGuidelineId !== null){
                    $translateOptions->setStyleguideId($laraStyleGuidelineId);
                }

                $request_translation = [];

                foreach ($_config['context_list_before'] ?? [] as $c) {
                    $request_translation[] = new TextBlock($c, false);
                }

                $request_translation[] = new TextBlock($_config['segment']);

                foreach ($_config['context_list_after'] ?? [] as $c) {
                    $request_translation[] = new TextBlock($c, false);
                }

                $time_start = microtime(true);
                $translationResponse = $client->translate(
                    $request_translation,
                    $_config['source'],
                    $_config['target'],
                    $translateOptions
                );
                $time_end = microtime(true);
                $time = $time_end - $time_start;

                $translation = "";
                $tList = $translationResponse->getTranslation();
                if (is_array($tList)) {
                    foreach ($tList as $t) {
                        if ($t instanceof TextBlock && $t->isTranslatable()) {
                            $translation = $t->getText();
                            break;
                        }
                    }
                }

                $this->logger->debug([
                    'LARA REQUEST' => 'GET https://api.laratranslate.com/translate',
                    'timing' => ['Total Time' => $time, 'Get Start Time' => $time_start, 'Get End Time' => $time_end],
                    'q' => $request_translation,
                    'adapt_to' => $_config['keys'],
                    'source' => $_config['source'],
                    'target' => $_config['target'],
                    'content_type' => 'application/xliff+xml',
                    'style' => $laraStyle,
                    'style_guideline_id' => $laraStyleGuidelineId,
                    'model' => $laraModel,
                    'glossaries' => is_array($laraGlossaries ?? null) ? implode(",", $laraGlossaries) : null,
                    'multiline' => $multiline,
                    'translation' => $translation,
                    'extra_headers' => $headers->getArrayCopy(),
                ]);
            } catch (LaraException $t) {
                if ($t->getCode() == 429) {
                    $this->logger->debug("Lara quota exceeded. You have exceeded your 'api_translation_chars' quota");
                    $engine_type = $this->getEngineRecord()->getEngineType();
                    $message = json_encode([
                        '_type' => 'quota_exceeded',
                        'data' => [
                            'id_job' => $_config['job_id'],
                            'payload' => [
                                'engine' => $engine_type,
                                'code' => $t->getCode(),
                                'message' => "Lara quota exceeded. " . $t->getMessage()
                            ]
                        ]
                    ]);

                    if ($message === false) {
                        return new GetMemoryResponse(null);
                    }

                    $queueHandler = AMQHandler::getNewInstanceForDaemons();
                    $queueHandler->publishToNodeJsClients(
                        AppConfig::$SOCKET_NOTIFICATIONS_QUEUE_NAME,
                        new Message($message)
                    );

                    return new GetMemoryResponse(null);
                } elseif ($t->getCode() == 401 || $t->getCode() == 403) {
                    $this->logger->debug(["Missing or invalid authentication header.", $t->getMessage(), $t->getCode()]);
                    throw new LaraException(
                        "Lara credentials not valid, please verify their validity and try again",
                        $t->getCode(),
                        $t
                    );
                } else {
                    $this->logger->error(["Lara API Exception.", $t->getMessage(), $t->getCode(), $t->getTrace()]);
                }

                return $this->addQualityEstimationScore($_config, $this->GoogleTranslateFallback($_config));
            }
        } else {
            $reasoning = !is_bool($_config['reasoning']) || $_config['reasoning'];
            $translation = $_config['translation'];
            $this->logger->debug([
                'LARA THINK REQUEST' => 'from browser',
                'source' => $_config['source'],
                'target' => $_config['target'],
                'content_type' => 'application/xliff+xml',
                'multiline' => $multiline,
                'translation' => $translation,
                'reasoning' => $reasoning,
                'style' => $laraStyle ?? null,
                'style_guideline_id' => $laraStyleGuidelineId,
                'model' => $laraModel,
            ]);
        }

        $match = new Matches([
            'style' => $laraStyle ?? null,
            'source' => $_config['source'],
            'target' => $_config['target'],
            'raw_segment' => $_config['segment'],
            'raw_translation' => $translation,
            'match' => $this->getStandardMtPenaltyString(),
            'created-by' => $this->getMTName($this->engineRecord->name . ($laraModel === 'think' ? ' Think' : ($laraModel === 'prosa' ? ' Prosa' : ''))),
            'create-date' => date("Y-m-d"),
        ]);
        $match->featureSet($this->featureSet);

        $response = new GetMemoryResponse(null);
        $response->matches = [$match];

        return $this->addQualityEstimationScore($_config, $response);
    }

    /**
     * Lara translations are scored with ModernMT quality estimation inside the translate call,
     * with the Purfect model the project asks for, so the Lara quality estimator must not score them.
     */
    public function hasBuiltInQualityEstimation(): bool
    {
        return true;
    }

    /**
     * Sets the ModernMT quality estimation score on the first match when the config asks for it
     * with include_score. The Purfect model is mt_qe_engine_id, '2' when the config has none.
     *
     * Example: with ['include_score' => true, 'mt_qe_engine_id' => 3], a match "Ciao" for "Hello"
     * gets score 0.83.
     *
     * @param array<string, mixed> $_config
     */
    private function addQualityEstimationScore(array $_config, GetMemoryResponse $response): GetMemoryResponse
    {
        $match = $response->matches[0] ?? null;

        if (empty($_config['include_score'])
            || $response->responseStatus >= 400
            || !$match instanceof Matches
            || $match->raw_translation === ''
        ) {
            return $response;
        }

        $match->score = $this->getQualityEstimation(
            (string)$_config['source'],
            (string)$_config['target'],
            (string)$_config['segment'],
            $match->raw_translation,
            (string)($_config['mt_qe_engine_id'] ?? '2')
        );

        return $response;
    }

    /**
     * Scores a translation with ModernMT quality estimation and the given Purfect model.
     * Never throws: without a ModernMT license, or when ModernMT fails, it returns null and logs,
     * so a failed score never loses the translation.
     *
     * Example: $lara->getQualityEstimation('en-US', 'it-IT', 'Hello', 'Ciao', '3') returns 0.83.
     */
    public function getQualityEstimation(
        string $source,
        string $target,
        string $sentence,
        string $translation,
        string $mt_qe_engine_id = '2'
    ): ?float {
        $score = null;

        try {
            $mmtEngine = $this->getQualityEstimationEngine();

            if ($mmtEngine === null) {
                if (!$this->mmtLicenseMissingLogged) {
                    $this->mmtLicenseMissingLogged = true;
                    $this->logger->warning([
                        'MMT QUALITY ESTIMATION SKIPPED' => 'no ModernMT license on the Lara engine and no DEFAULT_MMT_KEY',
                        'engine_id' => $this->getEngineRecord()->id,
                    ]);
                }

                return null;
            }

            $score = $mmtEngine->getQualityEstimation($source, $target, $sentence, $translation, $mt_qe_engine_id);

            $this->logger->debug([
                'MMT QUALITY ESTIMATION' => 'GET https://api.modernmt.com/translate/qe',
                'source' => $source,
                'target' => $target,
                'segment' => $sentence,
                'translation' => $translation,
                'score' => $score,
                'purfect_version' => $mt_qe_engine_id
            ]);
        } catch (Throwable $exception) {
            $this->logger->warning([
                'MMT QUALITY ESTIMATION ERROR' => 'GET https://api.modernmt.com/translate/qe',
                'error' => $exception->getMessage(),
                'code' => $exception->getCode(),
            ]);
        }

        return $score;
    }

    /**
     * Returns the ModernMT engine that scores Lara translations: it uses the MMT license of the Lara
     * engine record, or AppConfig::$DEFAULT_MMT_KEY when the record has none. Returns null when both are empty.
     *
     * @throws Exception
     */
    protected function getQualityEstimationEngine(): ?MMTEngine
    {
        if ($this->mmt_QualityEstimation !== null) {
            return $this->mmt_QualityEstimation;
        }

        $extraParams = $this->getEngineRecord()->getExtraParamsAsArray();
        $license = !empty($extraParams['MMT-License']) ? $extraParams['MMT-License'] : AppConfig::$DEFAULT_MMT_KEY;

        if (empty($license)) {
            return null;
        }

        $mmtStruct = MMTStruct::getStruct();
        $mmtStruct->type = EngineConstants::MT;
        $mmtStruct->extra_parameters = [
            'MMT-License' => $license,
        ];

        /** @var MMTEngine $engine */
        $engine = EnginesFactory::createTempInstance($mmtStruct, $this->database);
        $this->mmt_QualityEstimation = $engine;

        return $this->mmt_QualityEstimation;
    }

    /**
     * @inheritDoc
     *
     * @param mixed $_config
     */
    public function set($_config)
    {
    }

    /**
     * @inheritDoc
     *
     * @param array<string, mixed> $_config
     * @throws Exception
     */
    public function update($_config)
    {
        $client = $this->_getClient();
        $_keys = $this->reMapKeyList($_config['keys'] ?? []);

        if (empty($_keys)) {
            $this->logger->debug(["LARA: update skipped. No keys provided."]);

            return true;
        }

        // temporary disable ur-Latn-PK
        if (isset($_config['target']) && $_config['target'] === "ur-Latn-PK") {
            return true;
        }

        // Send the selected memory IDs to Lara via a custom request header.
        $laraClient = $client->getHttpClient();
        $laraClient->setExtraHeader(Headers::LARA_MEMORIES_IDS, implode(',', $_keys));

        // Send the translation origin to Lara via a custom request header.
        if (!empty($_config['draft_translation'])) {
            $laraClient->setExtraHeader(Headers::LARA_DRAFT_TRANSLATION_HEADER, $_config['draft_translation']);
        }

        try {
            $time_start = microtime(true);
            $headers = new Headers($_config['tuid'], $_config['translation_origin']);
            // call lara
            $client->memories->addTranslation(
                $_keys,
                $_config['source'],
                $_config['target'],
                $_config['segment'],
                $_config['translation'],
                $_config['tuid'],
                $_config['context_before'],
                $_config['context_after'],
                $headers->getArrayCopy()
            );
            $time_end = microtime(true);
            $time = $time_end - $time_start;

            $this->logger->debug([
                'LARA REQUEST' => 'PUT https://api.laratranslate.com/memories/content',
                'timing' => ['Total Time' => $time, 'Get Start Time' => $time_start, 'Get End Time' => $time_end],
                'keys' => $_keys,
                'source' => $_config['source'],
                'target' => $_config['target'],
                'sentence' => $_config['segment'],
                'translation' => $_config['translation'],
                'tuid' => $_config['tuid'],
                'sentence_before' => $_config['context_before'],
                'sentence_after' => $_config['context_after'],
                'extra_headers' => $headers->getArrayCopy(),
            ]);
        } catch (Exception) {
            // for any exception (HTTP connection or timeout) requeue
            return false;
        }

//         let MMT to have the last word on requeue
        return empty($this->mmt_SET_PrivateLicense) || $this->mmt_SET_PrivateLicense->update($_config);
    }

    /**
     * @param MemoryKeyStruct $memoryKey
     *
     * @return array<string, mixed>|null
     * @throws LaraException
     * @throws Exception
     */
    public function memoryExists(MemoryKeyStruct $memoryKey): ?array
    {
        $clientMemories = $this->_getClient()->memories;
        $memory = $clientMemories->get('ext_my_' . trim($memoryKey->tm_key->key ?? ''));
        return $memory?->jsonSerialize();
    }

    /**
     * @throws LaraException
     * @throws Exception
     */
    public function deleteMemory(array $memoryKey): array
    {
        $clientMemories = $this->_getClient()->memories;
        try {
            if (!empty($this->mmt_SET_PrivateLicense)) {
                $memoryKeyToUpdate = new MemoryKeyStruct();
                $memoryKeyToUpdate->tm_key = new TmKeyStruct(['key' => str_replace('ext_my_', '', $memoryKey['externalId'])]);

                $memoryMMT = $this->mmt_SET_PrivateLicense->getMemoryIfMine($memoryKeyToUpdate);
                if (!empty($memoryMMT)) {
                    $this->mmt_SET_PrivateLicense->deleteMemory($memoryMMT);
                }
            }

            $time_start = microtime(true);
            $res = $clientMemories->delete(trim($memoryKey['id']))->jsonSerialize();
            $time_end = microtime(true);
            $time = $time_end - $time_start;

            $this->logger->debug([
                'LARA REQUEST' => "DELETE https://api.laratranslate.com/memories/{$memoryKey[ 'id' ]}",
                'timing' => ['Total Time' => $time, 'Get Start Time' => $time_start, 'Get End Time' => $time_end],
                'keys' => $memoryKey,
            ]);

            return $res;
        } catch (LaraApiException $e) {
            if ($e->getCode() == 404) {
                return [];
            }
            throw $e;
        }
    }

    /**
     * In 'Lara', there is no need to check the ownership of the memory because if a memory exists within an account, it definitely ALSO belongs to me and can be safely deleted (unlinked from my account).
     * Therefore, unlike ModernMT, this method is simply an alias of the memoryExists method.
     * @throws LaraException
     * @throws Exception
     */
    public function getMemoryIfMine(MemoryKeyStruct $memoryKey): ?array
    {
        return $this->memoryExists($memoryKey);
    }


    /**
     * @throws LaraException
     * @throws Exception
     */
    public function importMemory(string $filePath, string $memoryKey, UserStruct $user): void
    {
        $clientMemories = $this->_getClient()->memories;

        if (!$clientMemories->get('ext_my_' . trim($memoryKey))) {
            throw new RuntimeException('Lara: Memory ' . 'ext_my_' . trim($memoryKey) . ' 404 not found.');
        }

        $fp_out = gzopen("$filePath.gz", 'wb9');

        if (!$fp_out) {
            $fp_out = null;
            throw new RuntimeException('IOException. Unable to create temporary file.');
        }

        $tmpFileObject = new SplFileObject($filePath, 'r');

        while (!$tmpFileObject->eof()) {
            gzwrite($fp_out, $tmpFileObject->fgets());
        }

        $tmpFileObject = null;
        gzclose($fp_out);

        $res = $clientMemories->importTmx('ext_my_' . $memoryKey, "$filePath.gz", true);
        $this->logger->debug($res);

        $fp_out = null;

        if (!empty($this->mmt_SET_PrivateLicense)) {
            $this->mmt_SET_PrivateLicense->importMemory($filePath, $memoryKey, $user);
        }
    }

    /**
     * @param array<string, mixed> $projectRow
     * @param array<int, array<string, mixed>>|null $segments
     *
     * @return void
     */
    public function syncMemories(array $projectRow, ?array $segments = []): void
    {
        try {
            // get jobs keys
            $project = (new ProjectDao($this->database))->findById($projectRow['id']);
            if ($project === null) {
                return;
            }

            $user = (new UserDao($this->database))->getByEmail($projectRow['id_customer']);
            if ($user === null) {
                return;
            }

            foreach ((new JobDao($this->database))->getNotDeletedByProjectId((int) $project->id) as $job) {
                $keyIds = [];
                $jobKeyListRead = TmKeyManager::getJobTmKeys($job->tm_keys, 'r', 'tm', $user->uid);
                $jobKeyListWrite = TmKeyManager::getJobTmKeys($job->tm_keys, 'w', 'tm', $user->uid);
                $jobKeyList = array_merge($jobKeyListRead, $jobKeyListWrite);

                foreach ($jobKeyList as $memKey) {
                    if ($memKey->key !== null) {
                        $keyIds[] = $memKey->key;
                    }
                }

                $keyIds = $this->reMapKeyList(array_values(array_unique($keyIds)));
                $client = $this->_getClient();
                $res = $client->memories->connect($keyIds);
                $this->logger->debug("Keys connected: " . implode(',', $keyIds) . " -> " . json_encode($res));
            }
        } catch (Exception $e) {
            $this->logger->debug($e->getMessage());
            $this->logger->debug($e->getTraceAsString());
        }
    }

    /**
     * @inheritDoc
     *
     * @param mixed $_config
     */
    public function delete($_config): bool
    {
        return true;
    }

    /**
     * @param array<string> $_keys
     *
     * @return array<string>
     */
    public function reMapKeyList(array $_keys = []): array
    {
        return array_map(function ($key) {
            return 'ext_my_' . $key;
        }, $_keys);
    }

    /**
     * @return Glossary[]
     * @throws LaraException
     * @throws Exception
     */
    public function getGlossaries(): array
    {
        $client = $this->_getClient();
        $glossaries = $client->glossaries;

        if (empty($glossaries)) {
            return [];
        }

        return $glossaries->getAll();
    }

    /**
     * @inheritDoc
     */
    public static function getConfigurationParameters(): array
    {
        return [
            'enable_mt_analysis',
            'lara_style',
            'lara_style_guideline_id',
            'lara_glossaries',
        ];
    }

    /**
     * @param string $lara_style
     * @return string
     * @throws InvalidArgumentException
     */
    public static function validateLaraStyle(string $lara_style): string
    {
        if (!in_array($lara_style, self::ALLOWED_STYLES, true)) {
            throw new InvalidArgumentException("Invalid Lara style.", -1);
        }

        return $lara_style;
    }

    /**
     * Validates the given Lara model against a predefined list of allowed models.
     * If the model is not within the allowed list, an exception is thrown.
     *
     * @param string $model The Lara model to validate.
     * @return string The validated model.
     * @throws InvalidArgumentException If the provided model is not allowed.
     */
    public static function validateLaraModel(string $model): string
    {
        if (!in_array($model, self::ALLOWED_MODELS, true)) {
            throw new InvalidArgumentException("Invalid Lara model.", -1);
        }

        return $model;
    }
}
