<?php

namespace Utils\Engines;

use Controller\API\Commons\Exceptions\AuthenticationError;
use Controller\API\Commons\Exceptions\ValidationError as ControllerValidationError;
use Exception;
use Model\DataAccess\IDatabase;
use Model\Analysis\Constants\InternalMatchesConstants;
use Model\Exceptions\NotFoundException;
use Model\Exceptions\ValidationError;
use Model\FeaturesBase\Hook\Event\Filter\FilterMyMemoryGetParametersEvent;
use Model\Jobs\JobsMetadataMarshaller;
use Model\Users\UserStruct;
use RuntimeException;
use TypeError;
use Utils\Constants\EngineConstants;
use Utils\Engines\Results\MyMemory\AnalyzeResponse;
use Utils\Engines\Results\MyMemory\AuthKeyResponse;
use Utils\Engines\Results\MyMemory\CheckGlossaryResponse;
use Utils\Engines\Results\MyMemory\CreateUserResponse;
use Utils\Engines\Results\MyMemory\DeleteGlossaryResponse;
use Utils\Engines\Results\MyMemory\DomainsResponse;
use Utils\Engines\Results\MyMemory\ExportResponse;
use Utils\Engines\Results\MyMemory\FileImportAndStatusResponse;
use Utils\Engines\Results\MyMemory\GetGlossaryResponse;
use Utils\Engines\Results\MyMemory\GetMemoryResponse;
use Utils\Engines\Results\MyMemory\KeysGlossaryResponse;
use Utils\Engines\Results\MyMemory\Matches;
use Utils\Engines\Results\MyMemory\SearchGlossaryResponse;
use Utils\Engines\Results\MyMemory\SetContributionResponse;
use Utils\Engines\Results\MyMemory\SetGlossaryResponse;
use Utils\Engines\Results\MyMemory\TagProjectionResponse;
use Utils\Engines\Results\MyMemory\UpdateContributionResponse;
use Utils\Engines\Results\MyMemory\UpdateGlossaryResponse;
use Utils\Engines\Results\TMSAbstractResponse;
use Utils\Network\MultiCurlHandler;
use Utils\Registry\AppConfig;
use Utils\TaskRunner\Exceptions\EndQueueException;
use Utils\TaskRunner\Exceptions\ReQueueException;

/**
 * Created by PhpStorm.
 * @author domenico domenico@translated.net / ostico@gmail.com
 * Date: 25/02/15
 * Time: 18.53
 *
 * @property string $contribute_relative_url
 */
class MyMemory extends AbstractEngine
{
    /**
     * Calls that write to the TM. A non-JSON answer to one of them is turned into a 502 error,
     * so the caller requeues the write instead of losing it.
     */
    private const array WRITE_FUNCTIONS = ['update_relative_url', 'contribute_relative_url'];

    /**
     * How much of an invalid body is kept in the error message.
     */
    private const int RAW_BODY_EXCERPT_LENGTH = 200;


    /**
     * @inheritdoc
     * @see AbstractEngine::$_isAdaptiveMT
     * @var bool
     */
    protected bool $_isAdaptiveMT = false;

    public function isTMS(): bool
    {
        return true;
    }

    /**
     * @var string
     */
    protected string $content_type = 'json';

    /** @var array<string, mixed> */
    protected array $_config = [
        'dataRefMap' => [],
        'segment' => null,
        'translation' => null,
        'tnote' => null,
        'source' => null,
        'target' => null,
        'email' => null,
        'prop' => null,
        'get_mt' => 1,
        'id_user' => null,
        'mt_key' => null,
        'mt_threshold' => null,
        'num_result' => 3,
        'mt_only' => false,
        'isConcordance' => false,
        'isGlossary' => false,
    ];

    /**
     * @param $engineRecord
     *
     * @throws Exception
     * @throws TypeError
     */
    public function __construct($engineRecord, IDatabase $database)
    {
        parent::__construct($engineRecord, $database);
        if ($this->getEngineRecord()->type != EngineConstants::TM) {
            throw new Exception("Engine {$this->getEngineRecord()->id} is not a TMS engine, found {$this->getEngineRecord()->type} -> {$this->getEngineRecord()->class_load}");
        }
    }

    /**
     * @param mixed $rawValue
     * @param array<string, mixed> $parameters
     * @param string|null $function
     *
     * @return TMSAbstractResponse
     * @throws TypeError
     * @throws Exception
     */
    protected function _decode(mixed $rawValue, array $parameters = [], ?string $function = null): TMSAbstractResponse
    {
        $functionName = $function;

        if (is_string($rawValue)) {
            $decoded = json_decode($rawValue, true);
        } else {
            $decoded = $rawValue; // already decoded in case of error
        }

        if (!is_array($decoded) && in_array($functionName, self::WRITE_FUNCTIONS, true)) {
            /*
             * A write answered with a body that is not a JSON object (e.g. HTTP 200 with the plain text
             * "Failed to connect to broker", or an HTML page from a proxy) is a server-side failure:
             * report it as a 502, so callers like SetContributionWorker requeue instead of crashing.
             * The start of the raw body is kept, so the log still shows what MyMemory answered.
             */
            $rawBody = is_string($rawValue) ? $rawValue : var_export($rawValue, true);
            $decoded = [
                'error' => [
                    'code' => -502,
                    'message' => " Invalid response from MyMemory, the body is not a JSON object: "
                        . mb_substr($rawBody, 0, self::RAW_BODY_EXCERPT_LENGTH)
                ],
                'responseStatus' => 502
            ];
        }

        $dataRefMap = $this->_config['dataRefMap'] ?? [];

        switch ($functionName) {
            case 'glossary_domains_relative_url':
                $result_object = DomainsResponse::getInstance($decoded, $this->featureSet, $dataRefMap);
                break;
            case 'glossary_check_relative_url':
                $result_object = CheckGlossaryResponse::getInstance($decoded, $this->featureSet, $dataRefMap);
                break;
            case 'glossary_update_relative_url':
                $result_object = UpdateGlossaryResponse::getInstance($decoded, $this->featureSet, $dataRefMap);
                break;
            case 'glossary_delete_relative_url':
                $result_object = DeleteGlossaryResponse::getInstance($decoded, $this->featureSet, $dataRefMap);
                break;
            case 'glossary_set_relative_url':
                $result_object = SetGlossaryResponse::getInstance($decoded, $this->featureSet, $dataRefMap);
                break;
            case 'glossary_get_relative_url':
                $result_object = GetGlossaryResponse::getInstance($decoded, $this->featureSet, $dataRefMap);
                break;
            case 'glossary_search_relative_url':
                $result_object = SearchGlossaryResponse::getInstance($decoded, $this->featureSet, $dataRefMap);
                break;
            case 'glossary_keys_relative_url':
                $result_object = KeysGlossaryResponse::getInstance($decoded, $this->featureSet, $dataRefMap);
                break;
            case 'tags_projection' :
                $result_object = TagProjectionResponse::getInstance($decoded, $this->featureSet, $dataRefMap);
                break;
            case 'api_key_check_auth_url':
                $result_object = AuthKeyResponse::getInstance($decoded, $this->featureSet, $dataRefMap);
                break;
            case 'api_key_create_user_url':
                $result_object = CreateUserResponse::getInstance($decoded, $this->featureSet, $dataRefMap);
                break;

            case 'glossary_import_relative_url':
            case 'tmx_import_relative_url':
            case 'tmx_status_relative_url':
                $result_object = FileImportAndStatusResponse::getInstance($decoded, $this->featureSet, $dataRefMap);
                break;
            case 'tmx_export_email_url' :
            case 'glossary_export_relative_url' :
                $result_object = ExportResponse::getInstance($decoded, $this->featureSet, $dataRefMap);
                break;
            case 'analyze_url':
                $result_object = AnalyzeResponse::getInstance($decoded, $this->featureSet, $dataRefMap);
                break;
            case 'contribute_relative_url':
                $result_object = SetContributionResponse::getInstance($decoded, $this->featureSet, $dataRefMap);
                break;
            case 'update_relative_url':
                $result_object = UpdateContributionResponse::getInstance($decoded, $this->featureSet, $dataRefMap);
                break;
            default:

                if (!empty($decoded['matches'])) {
                    foreach ($decoded['matches'] as $pos => $match) {
                        $decoded['matches'][$pos]['segment']     = $match['segment'] ?? '';
                        $decoded['matches'][$pos]['translation'] = $match['translation'] ?? '';
                        $decoded['matches'][$pos]['target_note'] = $match['target_note'] ?? '';
                        $decoded['matches'][$pos]['source']      = $match['source'] ?? $this->_config['source'] ?? '';
                        $decoded['matches'][$pos]['target']      = $match['target'] ?? $this->_config['target'] ?? '';
                    }
                }

                $result_object = GetMemoryResponse::getInstance($decoded, $this->featureSet, $dataRefMap);
                break;
        }

        return $result_object;
    }

    private function possiblyOverrideMtPenalty(): void
    {
        if (!empty($this->result->matches)) {
            /** @var Matches $match */
            foreach ($this->result->matches as $match) {
                if (!$match instanceof Matches) {
                    continue;
                }

                if (stripos($match->created_by, InternalMatchesConstants::MT) !== false) {
                    $match->match = $this->getStandardMtPenaltyString();
                }
            }
        }
    }


    /**
     * @param array<string, mixed> $_config
     *
     * @return GetMemoryResponse
     * @throws AuthenticationError
     * @throws EndQueueException
     * @throws NotFoundException
     * @throws ReQueueException
     * @throws ValidationError
     */
     /**
      * @param array<string, mixed> $_config
      *
      * @return GetMemoryResponse
      * @throws RuntimeException
      * @throws AuthenticationError
      * @throws NotFoundException
      * @throws ValidationError
      * @throws ControllerValidationError
      * @throws EndQueueException
      * @throws ReQueueException
      */
     public function get(array $_config): GetMemoryResponse
     {
        $parameters = [];
        $parameters['q'] = $_config['segment'];
        $parameters['langpair'] = $_config['source'] . "|" . $_config['target'];
        $parameters['de'] = $_config['email'];
        $parameters['mt'] = $_config['get_mt'];
        $parameters['numres'] = $_config['num_result'];
        $parameters['client_id'] = $_config['uid'] ?? 0;

        // TM prioritization
        $parameters['priority_key'] = (isset($_config['priority_key']) && $_config['priority_key']) ? 1 : 0;

        // public_tm_penalty
        if (isset($_config['public_tm_penalty']) && is_numeric($_config['public_tm_penalty'])) {
            $_config['penalty_key'][] = [
                'key' => 'public',
                'penalty' => $_config['public_tm_penalty'] / 100,
            ];
        }

        if (!empty($_config['penalty_key'])) {
            $parameters['penalty_key'] = json_encode($_config['penalty_key']);
        }

        if (isset($_config['dialect_strict'])) {
            $parameters['dialect_strict'] = $_config['dialect_strict'];
        }

        // Only the listed variants of the target are searched, each with its own penalty.
        if (empty($_config['dialect_strict']) && !empty($_config['dialect_variants'])) {
            $parameters['dialect_penalty'] = json_encode(
                array_map(fn(int $penalty): float|int => $penalty / 100, $_config['dialect_variants'])
            );
        }

        (!empty($_config['onlyprivate']) ? $parameters['onlyprivate'] = 1 : null);
        (!empty($_config['isConcordance']) ? $parameters['conc'] = 'true' : null);
        (!empty($_config['isConcordance']) ? $parameters['extended'] = '1' : null);
        (!empty($_config['mt_only']) ? $parameters['mtonly'] = '1' : null);

        // The project's MT application threshold, so MyMemory can decide whether to call the MT and where to rank it.
        // The editor allows up to 101; MyMemory accepts 0-100.
        if (!empty($parameters['mt']) && isset($_config['mt_threshold']) && is_numeric($_config['mt_threshold'])) {
            $parameters['mt_threshold'] = max(0, min(100, (int)$_config['mt_threshold']));
        }

        if (isset($_config['context_after']) || isset($_config['context_before'])) {
            $parameters['context_after'] = $_config['context_after'] ?? '';
            $parameters['context_before'] = $_config['context_before'] ?? '';
        }

        $this->addKeyParameters($parameters, $_config);

        // Here we pass the subfiltering configuration to the API.
        // This value can be an array or null, if null, no filters will be loaded, if the array is empty, the default filters list will be loaded.
        // We use the JSON to pass a nullable value.
        $parameters[JobsMetadataMarshaller::SUBFILTERING_HANDLERS->value] = json_encode(
            $_config[JobsMetadataMarshaller::SUBFILTERING_HANDLERS->value] ?? null
        ); // null coalescing operator to avoid warnings, we want to propagate null when it is not set.

        $filterMyMemoryGetParametersEvent = new FilterMyMemoryGetParametersEvent($parameters, $_config);
        $this->featureSet->dispatch($filterMyMemoryGetParametersEvent);
        $parameters = $filterMyMemoryGetParametersEvent->getParameters();

        $this->call("translate_relative_url", $parameters, true);

        $this->possiblyOverrideMtPenalty();

        return $this->result;
    }

     /**
      * @param array<string, mixed> $_config
      *
      * @return SetContributionResponse|null
      * @throws RuntimeException
      */
     public function set($_config): ?SetContributionResponse
     {
        $parameters = $this->buildContributeParameters($_config);

        $this->call('contribute_relative_url', $parameters, true);

        return $this->result;
    }

    /**
     * Send multiple TM contributions in parallel via MultiCurlHandler.
     *
     * Fire-and-forget: individual request failures are silently ignored.
     * Configs are chunked into batches of $batchSize parallel requests.
     *
     * @param array<int, array<string, mixed>> $configsList
     * @param int $batchSize
     * @throws Exception
     */
    public function setMulti(array $configsList, int $batchSize = 20): void
    {
        if (empty($configsList)) {
            return;
        }

        if ($batchSize < 1) {
            $batchSize = 1;
        }

        $url = "{$this->engineRecord['base_url']}/" . $this->contribute_relative_url;

        foreach (array_chunk($configsList, $batchSize) as $batch) {
            $mh = new MultiCurlHandler($this->logger);
            $mh->verbose = true;

            foreach ($batch as $config) {
                $parameters = $this->buildContributeParameters($config);

                $curlOpt = $this->curl_additional_params + [
                        CURLOPT_POSTFIELDS  => $parameters,
                        CURLINFO_HEADER_OUT => true,
                        CURLOPT_TIMEOUT     => 10,
                    ];

                $mh->createResource($url, $curlOpt);
            }

            $mh->multiExec();
        }
    }

    /**
     * Build POST parameters for a TM contribution request.
     *
     * @param array<string, mixed> $config
     *
     * @return array<string, mixed>
     */
    private function buildContributeParameters(array $config): array
    {
        $parameters = [];
        $parameters['seg'] = $config['segment'] ?? '';
        $parameters['tra'] = $config['translation'] ?? '';
        $parameters['tnote'] = $config['tnote'];
        $parameters['langpair'] = $config['source'] . "|" . $config['target'];
        $parameters['de'] = $config['email'];
        $parameters['mt'] = $config['set_mt'] ?? true;
        $parameters['client_id'] = $config['uid'] ?? 0;
        $parameters['prop'] = $config['prop'];

        if (isset($config['context_after']) || isset($config['context_before'])) {
            $parameters['context_after'] = $config['context_after'] ?? '';
            $parameters['context_before'] = $config['context_before'] ?? '';
        }

        $this->addKeyParameters($parameters, $config);

        return $parameters;
    }

    /**
     * Add the TM key parameters to a MyMemory request.
     *
     * `key` holds every key the current user can use on the job: the owner's keys and the user's own.
     * `mt_key` holds only the keys the job owner linked to the job, so MyMemory can tell them apart.
     * Both are comma-separated lists and are left out when empty.
     *
     * @param array<string, mixed> $parameters
     * @param array<string, mixed> $config
     */
    private function addKeyParameters(array &$parameters, array $config): void
    {
        foreach (['key' => 'id_user', 'mt_key' => 'mt_key'] as $parameter => $configKey) {
            if (!empty($config[$configKey])) {
                $parameters[$parameter] = implode(",", (array)$config[$configKey]);
            }
        }
    }

    /**
     * @param array<string, mixed> $_config
     *
     * @throws Exception
     */
    public function update($_config): UpdateContributionResponse
    {
        $parameters = [];
        $parameters['seg'] = $_config['segment'] ?? '';
        $parameters['tra'] = $_config['translation'] ?? '';
        $parameters['newseg'] = $_config['newsegment'] ?? '';
        $parameters['newtra'] = $_config['newtranslation'] ?? '';
        $parameters['langpair'] = $_config['source'] . "|" . $_config['target'];
        $parameters['prop'] = $_config['prop'];
        $parameters['client_id'] = $_config['uid'] ?? 0;
        $parameters['de'] = $_config['email'];
        $parameters['mt'] = $_config['set_mt'] ?? true;
        $parameters['spiceMatch'] = $_config['spiceMatch'];

        if (isset($_config['context_after']) || isset($_config['context_before'])) {
            $parameters['context_after'] = $_config['context_after'] ?? '';
            $parameters['context_before'] = $_config['context_before'] ?? '';
        }

        $this->addKeyParameters($parameters, $_config);

        $this->call("update_relative_url", $parameters, true);

        // Let the caller handle the error management.
        return $this->result;
    }

     /**
      * @param array<string, mixed> $_config
      *
      * @return bool
      * @throws RuntimeException
      */
     public function delete($_config): bool
     {
        $parameters = [];
        $parameters['langpair'] = $_config['source'] . "|" . $_config['target'];
        $parameters['de'] = $_config['email'];

        if (isset($_config['segment']) and isset($_config['translation'])) {
            $parameters['seg'] = $_config['segment'];
            $parameters['tra'] = $_config['translation'];
        }

        if (isset($_config['id_match'])) {
            $parameters['id'] = $_config['id_match'];
        }

        if (!empty($_config['id_user'])) {
            if (!is_array($_config['id_user'])) {
                $_config['id_user'] = [$_config['id_user']];
            }
            $parameters['key'] = implode(",", $_config['id_user']);
        }

        $this->call("delete_relative_url", $parameters, true);

        if ($this->result->responseStatus != "200" &&
            ($this->result->responseStatus != "404" ||
                $this->result->responseDetails != "NO ID FOUND")
        ) {
            return false;
        }

        return true;
    }

     /**
      * Check the entry status on myMemory
      *
      * @param string $uuid
      *
      * @return TMSAbstractResponse
      * @throws RuntimeException
      * @throws Exception
      */
     public function entryStatus(string $uuid): TMSAbstractResponse
     {
        // 1 second timeout
        $this->_setAdditionalCurlParams([
                CURLOPT_TIMEOUT => 1
            ]
        );

        $this->call("glossary_entry_status_relative_url", ['uuid' => $uuid]);

        // call() leaves a plain array in $this->result when the engine record has no such url
        if (!$this->result instanceof TMSAbstractResponse) {
            throw new Exception("MyMemory entry status url is not configured");
        }

        return $this->result;
    }

     /**
      * Post a file to myMemory
      *
      * Remove the first line from csv (source and target)
      * and rewrite the csv because MyMemory doesn't want the header line
      *
      * @param string $file
      * @param string $key
      * @param string $name
      *
      * @return FileImportAndStatusResponse
      * @throws RuntimeException
      */
     public function glossaryImport(string $file, string $key, string $name = ''): FileImportAndStatusResponse
     {
        $postFields = [
            'glossary' => $this->getCurlFile($file),
            'key' => trim($key),
            'de' => AppConfig::$MYMEMORY_API_KEY,
        ];

        if ($name !== '') {
            $postFields['key_name'] = $name;
        }

        $this->call("glossary_import_relative_url", $postFields, true);

        /**
         * @var FileImportAndStatusResponse
         */
        return $this->result;
    }

     /**
      * @param string $key
      * @param string $keyName
      * @param string $userEmail
      * @param string $userName
      *
      * @return ExportResponse
      * @throws RuntimeException
      */
     public function glossaryExport(string $key, string $keyName, string $userEmail, string $userName): ExportResponse
     {
        $this->call('glossary_export_relative_url', [
            'key' => $key,
            'key_name' => $keyName,
            'user_name' => $userName,
            'user_email' => $userEmail,
        ], true);

        return $this->result;
    }

     /**
      * @param string $source
      * @param string $target
      * @param string $sourceLanguage
      * @param string $targetLanguage
      * @param array<string>|null $keys
      *
      * @return CheckGlossaryResponse
      * @throws RuntimeException
      */
     public function glossaryCheck(string $source, string $target, string $sourceLanguage, string $targetLanguage, ?array $keys = []): CheckGlossaryResponse
     {
        $payload = [
            'de' => AppConfig::$MYMEMORY_API_KEY,
            'source' => $source,
            'target' => $target,
            'source_language' => $sourceLanguage,
            'target_language' => $targetLanguage,
            'keys' => $keys,
        ];
        $this->call("glossary_check_relative_url", $payload, true, true);

        return $this->result;
    }

     /**
      * @param array<string>|null $keys
      *
      * @return DomainsResponse
      * @throws RuntimeException
      */
     public function glossaryDomains(?array $keys = []): DomainsResponse
     {
        $payload = [
            'de' => AppConfig::$MYMEMORY_API_KEY,
            'keys' => $keys,
        ];
        $this->call("glossary_domains_relative_url", $payload, true, true);

        return $this->result;
    }

     /**
      * @param string $idSegment
      * @param string $idJob
      * @param string $password
      * @param array<string, mixed> $term
      *
      * @return DeleteGlossaryResponse
      * @throws RuntimeException
      */
     public function glossaryDelete(string $idSegment, string $idJob, string $password, array $term): DeleteGlossaryResponse
     {
        $payload = [
            'de' => AppConfig::$MYMEMORY_API_KEY,
            "id_segment" => $idSegment,
            "id_job" => $idJob,
            "password" => $password,
            "term" => $term,
        ];
        $this->call("glossary_delete_relative_url", $payload, true, true);

        return $this->result;
    }

     /**
      * @param string $id_job
      * @param string $id_segment
      * @param string $source
      * @param string $sourceLanguage
      * @param string $targetLanguage
      * @param array<string>|null $keys
      *
      * @return GetGlossaryResponse
      * @throws RuntimeException
      */
     public function glossaryGet(string $id_job, string $id_segment, string $source, string $sourceLanguage, string $targetLanguage, ?array $keys = []): GetGlossaryResponse
     {
        $payload = [
            'de' => AppConfig::$MYMEMORY_API_KEY,
            "id_job" => $id_job,
            "id_segment" => $id_segment,
            "source" => $source,
            "source_language" => $sourceLanguage,
            "target_language" => $targetLanguage,
            "keys" => $keys,
        ];

        $this->call("glossary_get_relative_url", $payload, true, true);

        return $this->result;
    }

     /**
      * @param string $source
      * @param string $sourceLanguage
      * @param string $targetLanguage
      * @param array<string>|null $keys
      *
      * @return SearchGlossaryResponse
      * @throws RuntimeException
      */
     public function glossarySearch(string $source, string $sourceLanguage, string $targetLanguage, ?array $keys = []): SearchGlossaryResponse
     {
        $payload = [
            'de' => AppConfig::$MYMEMORY_API_KEY,
            "source" => $source,
            "source_language" => $sourceLanguage,
            "target_language" => $targetLanguage,
            "keys" => $keys,
        ];

        $this->call("glossary_search_relative_url", $payload, true, true);

        return $this->result;
    }

     /**
      * @param string $sourceLanguage
      * @param string $targetLanguage
      * @param array<string>|null $keys
      *
      * @return KeysGlossaryResponse
      * @throws RuntimeException
      */
     public function glossaryKeys(string $sourceLanguage, string $targetLanguage, ?array $keys = []): KeysGlossaryResponse
     {
        $payload = [
            'de' => AppConfig::$MYMEMORY_API_KEY,
            'source_language' => $sourceLanguage,
            'target_language' => $targetLanguage,
            'keys' => $keys,
        ];
        $this->call("glossary_keys_relative_url", $payload, true, true);

        return $this->result;
    }

     /**
      * @param string $idSegment
      * @param string $idJob
      * @param string $password
      * @param array<string, mixed> $term
      *
      * @return SetGlossaryResponse
      * @throws RuntimeException
      */
     public function glossarySet(string $idSegment, string $idJob, string $password, array $term): SetGlossaryResponse
     {
        $payload = [
            'de' => AppConfig::$MYMEMORY_API_KEY,
            "id_segment" => $idSegment,
            "id_job" => $idJob,
            "password" => $password,
            "term" => $term,
        ];

        $this->call("glossary_set_relative_url", $payload, true, true);

        return $this->result;
    }

     /**
      * @param string $idSegment
      * @param string $idJob
      * @param string $password
      * @param array<string, mixed> $term
      *
      * @return UpdateGlossaryResponse
      * @throws RuntimeException
      */
     public function glossaryUpdate(string $idSegment, string $idJob, string $password, array $term): UpdateGlossaryResponse
     {
        $payload = [
            'de' => AppConfig::$MYMEMORY_API_KEY,
            "id_segment" => $idSegment,
            "id_job" => $idJob,
            "password" => $password,
            "term" => $term,
        ];
        $this->call("glossary_update_relative_url", $payload, true, true);

        return $this->result;
    }

     /**
      *
      * @param string $filePath
      * @param string $memoryKey
      * @param UserStruct $user * Not used
      * @param bool $mtImport true asks MyMemory to also import the TMX into Lara with its own license.
      *                       Example: `true` → `mt_import=true`.
      *
      * @return FileImportAndStatusResponse
      * @throws RuntimeException
      */
     public function importMemory(string $filePath, string $memoryKey, UserStruct $user, bool $mtImport = false): FileImportAndStatusResponse
     {
        $postFields = [
            'tmx'       => $this->getCurlFile($filePath),
            'key'       => trim($memoryKey),
            // MyMemory expects the literal strings: a bool in multipart becomes "1" or "".
            'mt_import' => $mtImport ? 'true' : 'false',
        ];

        $this->call("tmx_import_relative_url", $postFields, true);

        return $this->result;
    }

     /**
      * @param string $uuid
      *
      * @return FileImportAndStatusResponse
      * @throws RuntimeException
      */
     public function getImportStatus(string $uuid): FileImportAndStatusResponse
     {
        $parameters = ['uuid' => trim($uuid)];
        $this->call('tmx_status_relative_url', $parameters);

        return $this->result;
    }

    /**
     * Calls the MyMemory endpoint to send the TMX download URL to the user e-mail
     *
     * @param string $key
     * @param string $name
     * @param string $userEmail
     * @param string $userName
     * @param string $userSurname
     * @param bool|null $strip_tags
     *
     * @return ExportResponse
     * @throws Exception
     */
    public function emailExport(string $key, string $name, string $userEmail, string $userName, string $userSurname, ?bool $strip_tags = false): ExportResponse
    {
        $parameters = [];

        $parameters['key'] = trim($key);
        $parameters['user_email'] = trim($userEmail);
        $parameters['user_name'] = trim($userName) . " " . trim($userSurname);
        (!empty($name) ? $parameters['zip_name'] = $name : $parameters['zip_name'] = $key);
        $parameters['zip_name'] = $parameters['zip_name'] . ".zip";

        if ($strip_tags) {
            $parameters['strip_tags'] = 1;
        }

        $this->call('tmx_export_email_url', $parameters);

        /**
         * $result ExportResponse
         */
        if ($this->result->responseStatus >= 400) {
            throw new Exception($this->result->error->message, $this->result->responseStatus);
        }

        $this->logger->debug('TMX exported to E-mail.');

        return $this->result;
    }

    /*****************************************/
    /**
     * @throws Exception
     * @return mixed
     */
    public function createMyMemoryKey()
    {
        //query db
        $this->call('api_key_create_user_url');

        if (!$this->result instanceof CreateUserResponse) {
            throw new Exception("Private TM key .", -1);
        }

        unset($this->result->responseStatus);
        unset($this->result->responseDetails);
        unset($this->result->responseData);

        return $this->result;
    }

    /**
     * Checks for MyMemory Api Key correctness
     *
     * Filter Validate returns true/false for correct/not correct key and NULL is returned for all non-boolean values. ( 404, html, etc. )
     *
     * @param string $apiKey
     *
     * @return bool|null
     * @throws Exception
     */
    public function checkCorrectKey(string $apiKey): ?bool
    {
        $postFields = [
            'key' => trim($apiKey)
        ];

        $this->call('api_key_check_auth_url', $postFields);

        if ($this->result->responseStatus != 200) {
            $error = is_array($this->result->responseData) ? ($this->result->responseData['error'] ?? []) : [];
            $this->logger->debug("Error: The check for MyMemory private key correctness failed: " . ($error['message'] ?? '') . " ErrNum: " . ($error['code'] ?? ''));
            throw new Exception("Error: The private TM key you entered ($apiKey) appears to be invalid. Please check that the key is correct.", -2);
        }

        $isValidKey = filter_var($this->result->responseData, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

        if ($isValidKey === null) {
            throw new Exception("Error: The private TM key you entered seems to be invalid: $apiKey", -3);
        }

        return $isValidKey;
    }

    /******************************************/
     /**
      * Calls the MyMemory Fast Analysis endpoint to analyze a document
      *
      * @param array<int, array<string, mixed>> $segs_array
      *
      * @return AnalyzeResponse
      * @throws Exception
      * @throws TypeError
      */
    public function fastAnalysis(array $segs_array): AnalyzeResponse
    {
        $this->_setAdditionalCurlParams([
                CURLOPT_TIMEOUT => 300,
                CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1
            ]
        );

        $this->getEngineRecord()['base_url'] = "https://analyze.mymemory.translated.net/api/v1";

        $this->callAnalyzeUrl(array_values($segs_array));

        return $this->result;
    }

    /**
     * @param list<array<string, mixed>> $segments
     *
     * @throws RuntimeException
     * @throws TypeError
     * @throws Exception
     */
    private function callAnalyzeUrl(array $segments): void
    {
        $analyzePath = $this->__get('analyze_url');
        if (!is_string($analyzePath) || $analyzePath === '') {
            throw new RuntimeException('Analyze endpoint is not configured');
        }

        $url = "{$this->engineRecord['base_url']}/" . $analyzePath;

        $rawValue = $this->_call($url, [
            CURLOPT_POSTFIELDS => json_encode($segments),
            CURLINFO_HEADER_OUT => true,
            CURLOPT_TIMEOUT => 120,
        ]);

        $this->result = $this->_decode($rawValue, [], 'analyze_url');
    }

     /**
      * MyMemory private endpoint
      *
      * @param array<string, mixed> $config
      *
      * @return TagProjectionResponse
      * @throws RuntimeException
      */
     public function getTagProjection(array $config): TagProjectionResponse
     {
        // set dataRefMap needed to instance
        // TagProjectionResponse class
        $this->_config['dataRefMap'] = $config['dataRefMap'] ?? [];

        //tag replace
        $source_string = $config['source'];
        $target_string = $config['target'];

        //formatting strip
        $re = '(&#09;|\p{Zs}|&#10;|\n|\t|⇥|\xc2\xa0|\xE2|\x81|\xA0)+';
        //trim chars that would have been lost with the guess tag
        preg_match("/" . $re . '$/', $target_string, $r_matches, PREG_OFFSET_CAPTURE);
        preg_match("/^" . $re . '/', $target_string, $l_matches, PREG_OFFSET_CAPTURE);
        $rightOffset = $r_matches[0][1] ?? null;
        $leftOffset = $l_matches[0][1] ?? null;
        $leftString = $l_matches[0][0] ?? '';

        $r_index = is_int($rightOffset) ? $rightOffset : mb_strlen($target_string);
        $l_index = is_int($leftOffset) ? $leftOffset + mb_strlen($leftString) : 0;
        $r_matches = $r_matches[0][0] ?? '';
        $l_matches = $leftString;

        $parameters = [];
        $parameters['s'] = $source_string;
        $parameters['t'] = mb_substr($target_string, $l_index, $r_index - $l_index);
        $parameters['hint'] = $config['suggestion'];

        $this->_setAdditionalCurlParams([
            CURLOPT_FOLLOWLOCATION => true,
        ]);

        $engineRecord = $this->getEngineRecord();
        $baseUrl = $engineRecord->base_url ?? '';
        $parsedHost = parse_url($baseUrl, PHP_URL_HOST);
        $host = is_string($parsedHost) && $parsedHost !== '' ? $parsedHost : $baseUrl;
        $engineRecord->base_url = $host . ":10000";

        $others = is_array($engineRecord->others) ? $engineRecord->others : [];
        $tagsProjection = isset($others['tags_projection']) && is_string($others['tags_projection']) ? $others['tags_projection'] : '';
        $sourceLang = (string)($config['source_lang'] ?? '');
        $targetLang = (string)($config['target_lang'] ?? '');
        $others['tags_projection'] = rtrim($tagsProjection, '/') . '/' . $sourceLang . '/' . $targetLang . '/';
        $engineRecord->others = $others;
        $this->call('tags_projection', $parameters);

        if (!empty($this->result->responseData)) {
            $this->result->responseData = $l_matches . $this->result->responseData . $r_matches;
        }

        return $this->result;
    }

    /**
     * @inheritDoc
     */
    public static function getConfigurationParameters(): array
    {
        return [];
    }
}
