<?php

namespace Utils\AsyncTasks\Workers\Analysis;

use DateTime;
use Exception;
use InvalidArgumentException;
use LogicException;
use Model\Analysis\AnalysisDao;
use Model\Analysis\PayableRates as PayableRates;
use Model\DataAccess\Database;
use Model\DataAccess\IDatabase;
use Model\FeaturesBase\FeatureSet;
use Model\FeaturesBase\Hook\Event\Run\TmAnalysisDisabledEvent;
use Model\FilesStorage\AbstractFilesStorage;
use Model\FilesStorage\FilesStorageFactory;
use Model\Jobs\JobDao;
use Model\Jobs\JobSettingsResolver;
use Model\Jobs\JobsMetadataMarshaller;
use Model\Jobs\MetadataDao;
use Model\Jobs\MetadataStruct;
use Model\MTQE\Templates\DTO\MTQEWorkflowParams;
use Model\Projects\MetadataDao as ProjectMetadataDao;
use Model\Projects\ProjectDao;
use Model\Projects\ProjectsMetadataMarshaller;
use Model\Projects\ProjectStruct;
use Model\WordCount\CounterModel;
use Monolog\Formatter\LineFormatter;
use Monolog\Handler\StreamHandler;
use PDO;
use PDOException;
use ReflectionException;
use RuntimeException;
use Stomp\Exception\ConnectionException;
use Stomp\Transport\Message;
use Throwable;
use TypeError;
use UnexpectedValueException;
use Utils\ActiveMQ\AMQHandler;
use Utils\AsyncTasks\Workers\Analysis\MtQueue\MtQueueLoad;
use Utils\AsyncTasks\Workers\Analysis\MtQueue\MtQueueLoadReader;
use Utils\AsyncTasks\Workers\Analysis\MtQueue\MtQueueSelector;
use Utils\AsyncTasks\Workers\Traits\ProjectWordCount;
use Utils\Constants\ProjectStatus as ProjectStatus;
use Utils\Engines\AbstractEngine;
use Utils\Engines\EnginesFactory;
use Utils\Engines\Lara;
use Utils\Engines\MyMemory;
use Utils\Engines\NONE;
use Utils\Engines\Results\MyMemory\AnalyzeResponse;
use Utils\Logger\LoggerFactory;
use Utils\Redis\RedisLock;
use Utils\Registry\AppConfig;
use Utils\TaskRunner\Commons\AbstractDaemon;
use Utils\TaskRunner\Commons\Configuration;
use Utils\TaskRunner\Commons\Context;
use Utils\TaskRunner\Commons\Params;
use Utils\TaskRunner\Commons\QueueElement;
use Utils\TaskRunner\Exceptions\DaemonTerminatedException;

/**
 * Created by PhpStorm.
 * @author domenico domenico@translated.net / ostico@gmail.com
 * Date: 04/12/15
 * Time: 13.05
 */
class FastAnalysis extends AbstractDaemon
{

    use ProjectWordCount;

    /**
     * @throws RuntimeException if queue handler is not initialized
     */
    private function requireQueueHandler(): AMQHandler
    {
        if ($this->queueHandler === null) {
            throw new RuntimeException('Queue handler is not initialized');
        }

        return $this->queueHandler;
    }

    /**
     * Factory seam for the daemon's AMQ handler. Uses a private (non-shared) connection via
     * getNewInstanceForDaemons() so it can be fully replaced on failure and is unaffected by
     * WorkerClient's static-connection close(). Construction is I/O-free (STOMP connects
     * lazily on first send). Overridable in tests.
     *
     * @throws ConnectionException
     */
    protected function _newQueueHandler(): AMQHandler
    {
        return AMQHandler::getNewInstanceForDaemons();
    }

    /**
     * Discard the current AMQ handler and build a fresh one. A zombified Stomp\Client can never
     * self-heal: a single failed connect leaves Client::$isConnecting stuck true, so sendFrame()
     * never reconnects and every send throws "Not connected to any server". A brand-new handler
     * gives a fresh Client AND a fresh Connection, escaping both the stuck flag and the dead
     * socket, so the daemon recovers automatically once the broker is reachable again.
     *
     * This is the single internal entry point for (re)building the handler — the constructor and
     * the failure path both route through here, so _newQueueHandler() (the test seam) has exactly
     * one caller.
     *
     * @return AMQHandler the freshly built handler (also stored in $this->queueHandler)
     * @throws ConnectionException
     */
    private function _rebuildQueueHandler(): AMQHandler
    {
        // isset() (not ?->) so this is safe on cold start, when $this->queueHandler is still an
        // uninitialized typed property (the constructor routes through here too).
        if (isset($this->queueHandler)) {
            try {
                $this->queueHandler->close();
            } catch (Throwable $e) {
                // ignore: the whole point is to throw this unhealthy handler away
                $this->logger->debug("Discarding unhealthy AMQ handler: " . $e->getMessage());
            }
        }

        $this->queueHandler = $this->_newQueueHandler();
        $this->logger->debug("AMQ queue handler (re)built.");

        return $this->queueHandler;
    }

    /**
     * Classify a failure as infrastructure/transient versus a data/statement error.
     *
     * Infrastructure/transient (broker unreachable, DB gone away / cannot connect, deadlock,
     * lock-wait timeout, too many connections) should be retried WITHOUT counting toward the
     * per-project park cap, so a transient outage never mass-parks healthy projects. A
     * data/statement error (duplicate key, null in a NOT NULL column, syntax error, missing
     * table) is deterministic "poison" and MUST count, so the project is eventually parked as
     * NOT_TO_ANALYZE instead of looping forever.
     *
     * Differentiation uses PDOException::$errorInfo = [SQLSTATE, driverCode, message]: SQLSTATE
     * class 08 (connection exception) plus a set of MySQL driver codes for an unreachable/gone
     * or contended server. Any other PDOException is treated as a statement error.
     */
    /**
     * A broker-connection failure — thrown directly or wrapped as a previous exception. This is
     * the single detector for "the ActiveMQ broker is unreachable", which both zombifies the
     * Stomp client (→ needs a rebuild) and counts as an infrastructure failure (→ not retried
     * against the cap). Reused by _isInfrastructureFailure so the two never drift apart.
     */
    private function _isBrokerFailure(Throwable $e): bool
    {
        return $e instanceof ConnectionException
            || $e->getPrevious() instanceof ConnectionException;
    }

    private function _isInfrastructureFailure(Throwable $e): bool
    {
        // ActiveMQ broker unreachable
        if ($this->_isBrokerFailure($e)) {
            return true;
        }

        $previous = $e->getPrevious();

        $pdo = null;
        if ($e instanceof PDOException) {
            $pdo = $e;
        } elseif ($previous instanceof PDOException) {
            $pdo = $previous;
        }
        if ($pdo === null) {
            return false;
        }

        $errorInfo  = $pdo->errorInfo ?? [];
        $sqlState   = (string)($errorInfo[0] ?? $pdo->getCode());
        $driverCode = $errorInfo[1] ?? null;

        // SQLSTATE class 08 = connection exception (link failure / server unreachable)
        if (str_starts_with($sqlState, '08')) {
            return true;
        }

        // MySQL driver codes for an unreachable / gone / contended server — transient, retry.
        // NOT data/statement errors (1062 dup key, 1048 null, 1064 syntax, 1146 no table, ...).
        return in_array($driverCode, [
            2002, // CR_CONNECTION_ERROR    — cannot connect (socket)
            2003, // CR_CONN_HOST_ERROR     — cannot connect (host)
            2006, // CR_SERVER_GONE_ERROR   — server gone away
            2013, // CR_SERVER_LOST         — lost connection during query
            2055, // CR_SERVER_LOST_EXTENDED
            1040, // ER_CON_COUNT_ERROR     — too many connections
            1053, // ER_SERVER_SHUTDOWN
            1205, // ER_LOCK_WAIT_TIMEOUT   — transient contention
            1213, // ER_LOCK_DEADLOCK       — transient contention
        ], true);
    }

    /**
     * @var array<int|string, array<string, mixed>>
     */
    protected array $segments;

    /**
     * @var array<string, int|string>
     */
    protected array $segment_hashes;

    /**
     * @var array<string, mixed>
     */
    protected array $actual_project_row;

    /**
     * The release token of each processing lock taken by the current batch, keyed by project id.
     * Example: [1606 => '9f86d081884c7d65...'] after _lockNextProjectToAnalyze() locked project 1606.
     *
     * @var array<int, string>
     */
    private array $processingLockTokens = [];

    /**
     * @var AbstractFilesStorage
     */
    protected AbstractFilesStorage $files_storage;

    private IDatabase $db;

    /**
     * The DB handle for this daemon, injected by the entry point
     * (daemons/FastAnalysis.php) via {@see self::setDatabase()} after
     * Bootstrap::start(), then threaded into the DAOs this daemon builds. This
     * class never resolves the connection itself — neither Database::obtain()
     * nor Bootstrap::getDatabase().
     */
    protected function db(): IDatabase
    {
        return $this->db;
    }

    /**
     * Inject the per-process DB handle. Called by the daemon entry point
     * (composition root) immediately after Bootstrap::start().
     */
    public function setDatabase(IDatabase $db): void
    {
        $this->db = $db;
    }

    private ?ProjectDao $projectDao = null;

    private function getProjectDao(): ProjectDao
    {
        return $this->projectDao ??= new ProjectDao($this->db());
    }

    /**
     * Seam: build the FeatureSet used by a main() cycle. Extracted so the daemon
     * loop can be unit-tested without a live DB behind the feature dispatch.
     *
     * @throws Exception
     */
    protected function _newFeatureSet(): FeatureSet
    {
        return new FeatureSet($this->db());
    }

    /**
     * Seam: build the per-project metadata DAO. Extracted so the metadata
     * transaction in main() can be driven from tests without a live DB.
     */
    protected function _getProjectMetadataDao(): ProjectMetadataDao
    {
        return new ProjectMetadataDao($this->db());
    }

    /**
     * Seam: invalidate every cache tied to a just-finalized project. Extracted
     * from main() so the finalize tail can be covered without touching Redis.
     *
     * @throws PDOException
     * @throws ReflectionException
     */
    protected function _purgeProjectCaches(int $pid, string $password): void
    {
        (new JobDao($this->db()))->destroyCacheByProjectId($pid);
        $this->getProjectDao()->destroyCache($pid, $password);
        (new AnalysisDao($this->db()))->destroyCacheProjectStatsVolumeAnalysis($pid);
    }

    const int ERR_NO_SEGMENTS = 127;
    const int ERR_TOO_LARGE = 128;
    const int ERR_500 = 129;
    const int ERR_EMPTY_RESPONSE = 130;
    // A non-200 fast-analysis outcome that should be retried, not stalled at FAST_OK.
    // TRANSIENT (0 = transport error, 503/other 5xx = overload) is an outage → retried uncounted so
    // it does not mass-park projects; FAILED (4xx = malformed/misconfigured request) is per-project
    // poison → counted toward the attempt cap. Fast analysis has no auth/rate-limit, so 401/403/429
    // do not occur.
    const int ERR_ANALYSIS_TRANSIENT = 131;
    const int ERR_ANALYSIS_FAILED = 132;

    // Actions returned by _decideFetchFailureAction() and dispatched by main() when a fetch throws.
    const string ACTION_PARK = 'park';                       // NOT_TO_ANALYZE (project can't be analyzed)
    const string ACTION_RESET = 'reset';                     // back to NEW + release lock (dead ERR_EMPTY_RESPONSE)
    const string ACTION_RETRY_COUNTED = 'retry_counted';     // release for retry, count toward the cap
    const string ACTION_RETRY_UNCOUNTED = 'retry_uncounted'; // release for retry, do not count (transient/infra)
    const string ACTION_DONE = 'done';                       // finalize DONE (pre-translated, or disabled project)

    /**
     * Max consecutive countable (non-infrastructure) fast-analysis failures for a single
     * project before it is parked as NOT_TO_ANALYZE, so a poison project cannot loop forever.
     */
    const int MAX_FAST_ANALYSIS_ATTEMPTS = 5;

    /** Redis key prefix for the per-project fast-analysis failed-attempt counter. */
    const string FAILED_ATTEMPTS_KEY_PREFIX = '_fAttempts:';

    /** Redis key prefix for the per-project fast-analysis processing lock. */
    const string PROCESSING_LOCK_KEY_PREFIX = '_fPid:';

    /** How long a processing lock lives when nothing releases it: 24 hours. */
    const int PROCESSING_LOCK_TTL_SECONDS = 60 * 60 * 24;

    /**
     * The queues of the projects that do not use an MT queue, in fallback order: a project whose queue is
     * missing goes to the first one the config has. Every queue runs the same TM analysis worker.
     */
    const array ANALYSIS_QUEUE_KEYS = ['P1', 'P2', 'P3'];

    /**
     * Loads the queue settings from the task manager config: in the constructor, then in main() each time the
     * file changed, so a new cap, a queue drain or a removed queue needs no restart. See
     * _readChangedConfiguration() for when a version is used.
     *
     * Example: `P4[max_queued_segments]` changed from 25000 to 30000 is used from the pick after the save held
     * still for one check.
     *
     * @throws Exception
     * @throws TypeError
     */
    protected function _updateConfiguration(): void
    {
        $configuration = $this->_readChangedConfiguration();
        if ($configuration === null) {
            return;
        }

        $this->_queueContextList = $configuration->getContextList();
        $this->_logMtQueueSettings();

        // Projects meant for a missing queue go to another one meanwhile, which is slower: whoever changed the file
        // must see it
        $missing = array_values(array_diff(self::ANALYSIS_QUEUE_KEYS, array_keys($this->_queueContextList->list)));
        if ($missing !== []) {
            $this->logger->error('analysis_queues_missing', ['queues' => $missing]);
        }
    }

    /**
     * Refuses a config with none of P1, P2 and P3: projects that do not use an MT queue would have nowhere to go.
     * One of them is enough, as the others fall back to it.
     *
     * Example: a file with only P4 and P5 stops the daemon at start, and is skipped by a reload. The TaskManager
     * still applies such a file and stops the P1 to P3 workers: the messages fast keeps sending there wait in
     * the broker until the queue is back.
     *
     * @throws UnexpectedValueException
     */
    protected function _validateConfiguration(Configuration $configuration): void
    {
        if (array_intersect(self::ANALYSIS_QUEUE_KEYS, array_keys($configuration->getContextList()->list)) === []) {
            throw new UnexpectedValueException('The config has none of the analysis queues P1, P2 and P3');
        }
    }

    /**
     * @throws PDOException
     */
    protected function _checkDatabaseConnection(): void
    {
        $db = $this->db();
        if (!$db instanceof Database) {
            return;
        }
        try {
            // Probe inside a transaction so ProxySQL routes the health check to the master —
            // the same route the lock/BUSY writes actually use. A bare ping() is a plain read a
            // replica can answer while the master is down, giving a false green.
            $db->transaction(function () use ($db) {
                $db->ping();
            });
        } catch (Throwable $e) {
            $this->logger->debug($e->getMessage() . " - Trying to close and reconnect.");
            $db->close();
            //reconnect
            $db->getConnection();
        }
    }

    /**
     * @throws TypeError
     * @throws Exception
     * @throws InvalidArgumentException
     */
    protected function __construct(string $configFile = null, ?string $contextIndex = null)
    {
        parent::__construct($configFile, $contextIndex);

        $this->logger = LoggerFactory::getLogger('fast_analysis', 'fastAnalysis.log');
        if (AppConfig::$DEBUG) {
            $this->logger->pushHandler((new StreamHandler('php://stdout'))->setFormatter(new LineFormatter("[%datetime%] %channel%.%level_name%: %message% %context%\n")));
        }
        LoggerFactory::setAliases(['engines'], $this->logger);

        try {
            // Own a private (non-shared) connection so it can be fully rebuilt on failure and is
            // not torn down by WorkerClient's static-connection close(). _rebuildQueueHandler() is
            // the single (re)build entry point (safe on this cold start via its isset() guard).
            $this->_rebuildQueueHandler()->getRedisClient()->sadd(RedisKeys::FAST_PID_SET, [$this->myProcessPid . ":" . gethostname() . ":" . AppConfig::$INSTANCE_ID]);

            $this->_updateConfiguration();
        } catch (Exception $ex) {
            // Startup failure: log at error level (a debug line is invisible in production, so a
            // container crash-loop was mute) and exit non-zero so the supervisor sees the failure
            // instead of a clean exit code masking it (U5).
            $this->logger->error(str_pad(" " . $ex->getMessage() . " ", 60, "*", STR_PAD_BOTH));
            $this->logger->error(str_pad("EXIT", 60, " ", STR_PAD_BOTH));
            if (AppConfig::$ENV === 'testing') {
                throw new DaemonTerminatedException();
            }
            exit(1);
        }

        $this->files_storage = FilesStorageFactory::create();
    }

    /**
     * @param array<int, string>|null $args
     *
     * @return void
     * @throws Throwable
     */
    public function main(array $args = null): void
    {
        do {
            if (!$this->requireQueueHandler()->getRedisClient()->sismember(RedisKeys::FAST_PID_SET, $this->myProcessPid . ":" . gethostname() . ":" . AppConfig::$INSTANCE_ID)) {
                // suicide gracefully
                $this->RUNNING = false;
                continue;
            }

            // One md5 when the file is unchanged, so it runs at every cycle: a new cap or a drain applies to the next pick
            $this->_updateConfiguration();

            try {
                $this->_checkDatabaseConnection();
                $projects_list = $this->_lockNextProjectToAnalyze();
            } catch (PDOException $e) {
                $this->logger->debug($e->getMessage() . " - Error again. Try to reconnect in next cycle.");
                sleep(3); // wait for reconnection
                continue; // next cycle, reload projects.
            }

            if (empty($projects_list)) {
//                $this->logger->debug( "No projects: wait 3 seconds." );
                sleep(3);
                continue;
            }

            $this->logger->debug("Projects found", ['projects' => $projects_list]);

            $featureSet = $this->_newFeatureSet();

            foreach ($projects_list as $project_row) {
                $this->actual_project_row = $project_row;

                $pid = (int)$this->actual_project_row['id'];
                $this->logger->debug("Analyzing $pid, querying data...");

                try {
                    $perform_Tms_Analysis = true;
                    $status = ProjectStatus::STATUS_FAST_OK;

                    // disable TM analysis

                    $disable_Tms_Analysis = $this->actual_project_row['id_tms'] == 0 && $this->actual_project_row['id_mt_engine'] == 0;

                    if ($disable_Tms_Analysis) {
                        /**
                         * MyMemory disabled and MT Disabled Too
                         * So don't perform TMS Analysis ( don't send segments in queue ), only fill segment_translation table
                         */
                        $perform_Tms_Analysis = false;
                        $status = ProjectStatus::STATUS_DONE;

                        $featureSet->dispatch(new TmAnalysisDisabledEvent($pid));

                        $this->logger->debug('Perform Analysis FALSE');
                    }

                    try {
                        $fastReport = $this->_fetchMyMemoryFast($pid);
                        $this->logger->debug("Fast $pid result: " . count($fastReport->responseData) . " segments.");
                    } catch (Exception $e) {
                        // All decision logic lives in _decideFetchFailureAction() (unit-tested); here we
                        // only dispatch the returned action.
                        switch ($this->_decideFetchFailureAction($e, $perform_Tms_Analysis)) {
                            case self::ACTION_PARK:
                                self::_updateProject($pid, ProjectStatus::STATUS_NOT_TO_ANALYZE);
                                continue 2; // next project
                            case self::ACTION_RESET:
                                // dead ERR_EMPTY_RESPONSE path, kept to remember how to reset the status
                                $this->logger->debug($e->getMessage());
                                self::_updateProject($pid, ProjectStatus::STATUS_NEW);
                                $this->_releaseProcessingLock($pid);
                                sleep(3);
                                continue 2; // next project
                            case self::ACTION_RETRY_COUNTED:
                                $this->logger->error($e->getMessage() . " Releasing pid $pid for retry.");
                                $this->_releaseFailedProject($pid, $e->getMessage());
                                continue 2; // next project
                            case self::ACTION_RETRY_UNCOUNTED:
                                $this->logger->error($e->getMessage() . " Releasing pid $pid for retry (uncounted).");
                                $this->_releaseFailedProject($pid, $e->getMessage(), false);
                                continue 2; // next project
                            case self::ACTION_DONE:
                            default:
                                // pre-translated, or a disabled project: finalize DONE
                                $status = ProjectStatus::STATUS_DONE;
                                break;
                        }
                    }

                    // Past here $fastReport is set only on a 200 response; otherwise an exception already
                    // decided the terminal status (DONE) and we proceed with empty data.
                    $fastResultData = isset($fastReport) ? $fastReport->responseData : [];

                    unset($fastReport);

                    foreach ($fastResultData as $k => $v) {
                        if ($v['type'] == "50%-74%") {
                            $fastResultData[$k]['type'] = "NO_MATCH";
                        }

                        $this->segments[$this->segment_hashes[$k]]['wc'] = $fastResultData[$k]['wc'];
                        $this->segments[$this->segment_hashes[$k]]['match_type'] = strtoupper($fastResultData[$k]['type']);
                    }
                    //clean the reverse lookup array
                    $this->segment_hashes = [];

                    // INSERT DATA
                    $this->logger->debug("Inserting segments...");

                    $projectStruct = new ProjectStruct();

                    // Infrastructure/transient failures (broker or DB unreachable, deadlock, ...)
                    // must not count toward the per-project attempt cap, so an outage does not
                    // mass-park projects. A broker-connection failure additionally needs the STOMP
                    // handler rebuilt (the client zombifies); a DB failure does not.
                    $insertFailureIsInfra  = false;
                    $insertFailureIsBroker = false;

                    try {
                        /**
                         * Ensure we have fresh data from the master node
                         */
                        $metadataResult = $this->db()->transaction(function () use ($pid) {
                            $projectStruct = $this->getProjectDao()->findById($pid);
                            if ($projectStruct === null) {
                                return null;
                            }

                            return [
                                'project' => $projectStruct,
                                'metadata' => $this->_getProjectMetadataDao()
                                    ->setCacheTTL(3600)
                                    ->allByProjectIdAsKeyValue((int)$projectStruct->id),
                            ];
                        });

                        if ($metadataResult === null) {
                            // The project row no longer exists on master (deleted mid-analysis): it
                            // will not reappear, so skip it. There is no row to hold a BUSY status;
                            // just drop the (now inert) processing lock left by the picker.
                            $this->logger->error("Fast analysis skipped: project $pid no longer exists.");
                            $this->_releaseProcessingLock($pid);
                            continue;
                        }

                        $projectStruct = $metadataResult['project'];
                        $allMetadata = $metadataResult['metadata'];
                        $projectFeaturesString = $allMetadata[ProjectsMetadataMarshaller::FEATURES_KEY->value] ?? '';
                        $mt_evaluation = isset($allMetadata[ProjectsMetadataMarshaller::MT_EVALUATION->value])
                            ? (bool)$allMetadata[ProjectsMetadataMarshaller::MT_EVALUATION->value]
                            : null;
                        $mt_qe_workflow_enabled = isset($allMetadata[ProjectsMetadataMarshaller::MT_QE_WORKFLOW_ENABLED->value])
                            ? (bool)$allMetadata[ProjectsMetadataMarshaller::MT_QE_WORKFLOW_ENABLED->value]
                            : null;
                        $mt_qe_workflow_parameters_raw = $allMetadata[ProjectsMetadataMarshaller::MT_QE_WORKFLOW_PARAMETERS->value] ?? null;
                        $mt_qe_workflow_parameters_decoded = $mt_qe_workflow_parameters_raw !== null
                            ? json_decode($mt_qe_workflow_parameters_raw, true)
                            : null;
                        $mt_qe_workflow_parameters = is_array($mt_qe_workflow_parameters_decoded)
                            ? new MTQEWorkflowParams($mt_qe_workflow_parameters_decoded)
                            : null;
                        $mt_quality_value_in_editor = (int)($allMetadata[ProjectsMetadataMarshaller::MT_QUALITY_VALUE_IN_EDITOR->value]
                            ?? JobsMetadataMarshaller::DEFAULT_MT_QUALITY_VALUE);
                        $subfiltering_handlers = $allMetadata[ProjectsMetadataMarshaller::SUBFILTERING_HANDLERS->value] ?? [];
                        $subfiltering_handlers = is_array($subfiltering_handlers) ? $subfiltering_handlers : [];
                        $icu_enabled = (bool)($allMetadata[ProjectsMetadataMarshaller::ICU_ENABLED->value] ?? false);
                        // Projects created before these options existed carry no such keys: each one
                        // stays null and the TM analysis worker applies its default.
                        $pretranslate_101 = isset($allMetadata[ProjectsMetadataMarshaller::PRE_TRANSLATE_101->value])
                            ? (bool)$allMetadata[ProjectsMetadataMarshaller::PRE_TRANSLATE_101->value]
                            : null;
                        $pretranslate_101_status = isset($allMetadata[ProjectsMetadataMarshaller::PRE_TRANSLATE_101_STATUS->value])
                            ? (string)$allMetadata[ProjectsMetadataMarshaller::PRE_TRANSLATE_101_STATUS->value]
                            : null;
                        $pretranslate_101_lock = isset($allMetadata[ProjectsMetadataMarshaller::PRE_TRANSLATE_101_LOCK->value])
                            ? (bool)$allMetadata[ProjectsMetadataMarshaller::PRE_TRANSLATE_101_LOCK->value]
                            : null;
                        $pretranslate_100_status = isset($allMetadata[ProjectsMetadataMarshaller::PRE_TRANSLATE_100_STATUS->value])
                            ? (string)$allMetadata[ProjectsMetadataMarshaller::PRE_TRANSLATE_100_STATUS->value]
                            : null;
                        $pretranslate_100_lock = isset($allMetadata[ProjectsMetadataMarshaller::PRE_TRANSLATE_100_LOCK->value])
                            ? (bool)$allMetadata[ProjectsMetadataMarshaller::PRE_TRANSLATE_100_LOCK->value]
                            : null;

                        $insertReportRes = $this->_insertFastAnalysis(
                            $projectStruct,
                            $projectFeaturesString,
                            PayableRates::$DEFAULT_PAYABLE_RATES,
                            $featureSet,
                            $perform_Tms_Analysis,
                            $mt_evaluation,
                            $mt_qe_workflow_enabled,
                            $mt_qe_workflow_parameters,
                            $mt_quality_value_in_editor,
                            $subfiltering_handlers,
                            $icu_enabled,
                            $pretranslate_101,
                            $pretranslate_101_status,
                            $pretranslate_101_lock,
                            $pretranslate_100_status,
                            $pretranslate_100_lock
                        );
                    } catch (Throwable $e) {
                        $insertReportRes = -1;
                        // Transient infrastructure (broker/DB unreachable, deadlock) vs poison data
                        // (dup key, null, syntax) — only the former is retried without counting.
                        $insertFailureIsInfra  = $this->_isInfrastructureFailure($e);
                        // Only a broker-connection failure zombifies the Stomp client and needs a rebuild.
                        $insertFailureIsBroker = $this->_isBrokerFailure($e);
                        $this->logger->debug($e->getMessage() . " " . $e->getTraceAsString());
                    }

                    if ($insertReportRes < 0) {
                        // Reverse the BUSY status + _fPid lock so the project is re-picked next
                        // cycle instead of being stranded. On retry _insertFastAnalysis re-queues
                        // only the not-yet-analyzed segments (see _getAlreadyAnalyzedSegments).
                        $this->logger->debug("InsertFastAnalysis failed for pid $pid. Releasing for retry.");
                        // $insertFailureIsInfra indicates if the failure was caused by infrastructure issues (e.g. broker unreachable).
                        // It is used to decide whether to increment the failure counter: infra failures don't count toward the limit.
                        $this->_releaseFailedProject($pid, 'insert/publish failed', !$insertFailureIsInfra);
                        // A broker-connection failure zombifies the Stomp client for the life of the
                        // process; rebuild it (the Redis ops above use a separate connection and still
                        // work) so this cycle's remaining projects — and the released one on its retry —
                        // use a healthy handler instead of a permanently stuck one. A DB failure does
                        // not touch the Stomp client, so it must not trigger a rebuild.
                        if ($insertFailureIsBroker) {
                            $this->_rebuildQueueHandler();
                        }
                        continue;
                    }

                    $this->logger->debug("done");
                    // INSERT DATA

                    self::_updateProject($pid, $status);
                    // processing succeeded: clear the failed-attempt counter
                    $this->requireQueueHandler()->getRedisClient()->del([self::FAILED_ATTEMPTS_KEY_PREFIX . $pid]);
                    $fs = $this->files_storage;
                    $fs->deleteFastAnalysisFile((string)$pid);

                    $this->_purgeProjectCaches($pid, $projectStruct->password);
                } catch (Throwable $e) {
                    // U3 safety net: an unexpected Error/TypeError raised anywhere while
                    // processing this project (malformed MyMemory payload, metadata parse,
                    // status write, cache purge, ...) must not escape and kill the daemon,
                    // which would strand every project locked in this batch as BUSY. Recover
                    // just this one and carry on with the next: release it for retry, counted
                    // unless it is an infrastructure failure — so a transient outage never
                    // mass-parks healthy projects, while a genuinely poison project still parks
                    // after MAX_FAST_ANALYSIS_ATTEMPTS.
                    $this->logger->error(
                        "Unexpected failure while processing fast analysis for pid $pid: "
                        . $e->getMessage() . "\n" . $e->getTraceAsString()
                    );
                    $this->_releaseFailedProject($pid, $e->getMessage(), !$this->_isInfrastructureFailure($e));
                }
            }
        } while ($this->RUNNING);

        $this->cleanShutDown();
    }

    /**
     * @param int $pid
     *
     * @return AnalyzeResponse
     * @throws Exception
     * @throws TypeError
     */
    protected function _fetchMyMemoryFast(int $pid): AnalyzeResponse
    {
        // S4: reset per-project state up front. These members are reused across the daemon loop, so
        // a throw before they are reassigned (e.g. the EnginesFactory failure below) must not leave
        // the PREVIOUS project's segments visible to _insertFastAnalysis (cross-project contamination).
        $this->segments       = [];
        $this->segment_hashes = [];

        $myMemory = EnginesFactory::getInstance(1, $this->db(), MyMemory::class);
        if (!$myMemory instanceof MyMemory) {
            throw new Exception("Expected MyMemory engine for id=1, got " . $myMemory::class);
        }

        $fs = $this->files_storage;

        try {
            $this->logger->debug("Fetching data from disk");
            $this->segments = $fs->getFastAnalysisData($pid);
        } catch (UnexpectedValueException) {
            $this->logger->debug("Error fetching data from disk. Fallback to database.");

            try {
                $this->segments = $this->_getSegmentsForFastVolumeAnalysis($pid);
            } catch (PDOException) {
                throw new Exception("Error fetching data for project. Too large. Skip.", self::ERR_TOO_LARGE);
            }
        }

        if (count($this->segments) == 0) {
            //there is no analysis on that file, it is all pre-translated
            $exceptionMsg = 'There is no analysis on that file, it is all pre-translated';
            $this->logger->debug($exceptionMsg);
            throw new Exception($exceptionMsg, self::ERR_NO_SEGMENTS);
        }

        //compose a lookup array
        $this->segment_hashes = [];

        $total_source_words = 0;
        $fastSegmentsRequest = [];
        foreach ($this->segments as $pos => $segment) {
            $fastSegmentsRequest[$pos]['jsid'] = $segment['jsid'];
            $fastSegmentsRequest[$pos]['segment'] = $segment['segment'];
            $fastSegmentsRequest[$pos]['segment_hash'] = $segment['segment_hash'];
            $fastSegmentsRequest[$pos]['source'] = $segment['source'];
            $fastSegmentsRequest[$pos]['count'] = $segment['raw_word_count'];

            //set a reverse lookup array to get the right segment is by its position
            $this->segment_hashes[$segment['jsid']] = $pos;

            $total_source_words += $segment['raw_word_count'];
            if ($total_source_words > AppConfig::$MAX_SOURCE_WORDS) {
                throw new Exception("Project too large. Skip.", self::ERR_TOO_LARGE);
            }
        }

        $this->logger->debug("Done.");
        $this->logger->debug("Pid $pid: " . count($this->segments) . " segments");
        $this->logger->debug("Sending query to Matches analysis...");

        $result = $myMemory->fastAnalysis(array_values($fastSegmentsRequest));

        // Single classifier: return on 200, otherwise throw a typed code so main() never has to
        // inspect the status (and never falls through to zero-wc processing → FAST_OK stall).
        $this->_assertFastAnalysisSucceeded((int)$result->responseStatus, $result->error->code ?? null, $pid);

        return $result;
    }

    /**
     * Classify a fast-analysis response: return quietly on HTTP 200, otherwise throw a typed code.
     * Fast analysis has no authentication and no rate limit, so 401/403/429 do not occur; the
     * realistic non-200 set is 0 (transport error), 4xx (malformed/misconfigured request) and 5xx
     * (server/gateway).
     *
     * @param int             $responseStatus HTTP status (0 when the transport failed before a response)
     * @param int|string|null $errorCode      curl error code (negated errno), if any
     * @param int             $pid
     *
     * @return void
     * @throws Exception ERR_TOO_LARGE | ERR_500 | ERR_ANALYSIS_TRANSIENT | ERR_ANALYSIS_FAILED
     */
    protected function _assertFastAnalysisSucceeded(int $responseStatus, int|string|null $errorCode, int $pid): void
    {
        if ($responseStatus === 200) {
            return;
        }

        if ($errorCode == -28 || $responseStatus === 504) { // curl / gateway timeout
            throw new Exception("Fast analysis timed out (pid $pid).", self::ERR_TOO_LARGE);
        }
        if ($responseStatus === 500 || $responseStatus === 502) { // upstream server error
            throw new Exception("Fast analysis server error (pid $pid, status $responseStatus).", self::ERR_500);
        }

        // 0 = transport failure (connection refused / DNS / SSL / reset), 503 / other 5xx = overload:
        // a transient outage → retried WITHOUT counting toward the cap, so an outage does not
        // mass-park projects. Any remaining 4xx is a malformed/misconfigured request → counted.
        if ($responseStatus === 0 || $responseStatus >= 500) {
            throw new Exception("Fast analysis transient failure (pid $pid, status $responseStatus).", self::ERR_ANALYSIS_TRANSIENT);
        }

        throw new Exception("Fast analysis client error (pid $pid, status $responseStatus).", self::ERR_ANALYSIS_FAILED);
    }

    /**
     * Decide how main() must react when _fetchMyMemoryFast() throws. All fetch-failure decision
     * logic is centralised (and unit-tested) here; main() only dispatches the returned action.
     *
     * @param Throwable $e                  the exception thrown by the fetch
     * @param bool      $performTmsAnalysis whether TM/MT analysis is enabled for this project
     *
     * @return string one of the self::ACTION_* tokens
     */
    protected function _decideFetchFailureAction(Throwable $e, bool $performTmsAnalysis): string
    {
        switch ($e->getCode()) {
            case self::ERR_TOO_LARGE:
            case self::ERR_500:
                return self::ACTION_PARK;

            case self::ERR_EMPTY_RESPONSE:
                return self::ACTION_RESET;

            case self::ERR_ANALYSIS_TRANSIENT:
                return $performTmsAnalysis ? self::ACTION_RETRY_UNCOUNTED : self::ACTION_DONE;

            case self::ERR_ANALYSIS_FAILED:
                return $performTmsAnalysis ? self::ACTION_RETRY_COUNTED : self::ACTION_DONE;

            case self::ERR_NO_SEGMENTS:
                // all segments pre-translated → nothing to analyze, legitimately DONE
                return self::ACTION_DONE;

            default:
                // S3: a truly unexpected error (engine build, decode, library fault, …). Never fake
                // DONE when analysis is enabled — retry instead (infra/transient uncounted, real
                // fault counted so it eventually parks). Disabled projects keep the prior DONE.
                if (!$performTmsAnalysis) {
                    return self::ACTION_DONE;
                }

                return $this->_isInfrastructureFailure($e) ? self::ACTION_RETRY_UNCOUNTED : self::ACTION_RETRY_COUNTED;
        }
    }

    /**
     * @throws ReflectionException
     * @throws RuntimeException
     * @throws Exception
     */
    public function cleanShutDown(): void
    {
        $this->RUNNING = false;
        $this->myProcessPid = 0;

        //SHUTDOWN
        $this->requireQueueHandler()->getRedisClient()->srem(RedisKeys::FAST_PID_SET, getmypid() . ":" . gethostname() . ":" . AppConfig::$INSTANCE_ID);

        $msg = str_pad(" FAST ANALYSIS " . getmypid() . ":" . gethostname() . ":" . AppConfig::$INSTANCE_ID . " HALTED GRACEFULLY ", 50, "-", STR_PAD_BOTH);
        $this->logger->debug($msg);

        $this->requireQueueHandler()->getRedisClient()->disconnect();

        $this->requireQueueHandler()->getClient()->disconnect();
        $this->queueHandler = null;
    }

    /**
     * @throws PDOException
     * @throws ReflectionException
     */
    protected function _updateProject(int $pid, string $status): void
    {
        // Atomic conditional write: never overwrite a DONE set by a concurrent TM worker. A late
        // FAST_OK/BUSY write here would strand the project "analyzing" forever. One conditional
        // UPDATE is routed to the master by ProxySQL (it is a write), so there is no read-then-write
        // race and no transaction is needed — unlike the previous select-then-update, whose
        // non-locking snapshot read left a lost-update window open under REPEATABLE READ.
        $affected = $this->getProjectDao()->changeProjectStatusIfNotDone($pid, $status);
        if ($affected === 0) {
            // 0 rows = the project is already DONE (a TM worker finished first) or gone. Skipping is
            // correct; logging keeps the concurrency observable instead of silently swallowed.
            $this->logger->debug("*** Project $pid: status update to '$status' matched 0 rows — already DONE (a TM worker finished first) or the project is gone; skipping.");
        } else {
            $this->logger->debug("*** Project $pid: $status");
        }
    }

    /**
     * Reverse the BUSY status + processing lock taken in _lockNextProjectToAnalyze
     * so a project that failed mid-processing is not stranded forever. The picker selects
     * only STATUS_NEW and the _fPid lock would otherwise block re-pickup for its full 24h
     * TTL, so both must be undone here.
     *
     * The project is released back to NEW for a later retry. A project that keeps failing on
     * countable (non-infrastructure) errors is parked as NOT_TO_ANALYZE once it reaches
     * MAX_FAST_ANALYSIS_ATTEMPTS, so a poison project cannot loop forever. Infrastructure
     * failures (e.g. the broker being unreachable) pass $countTowardCap = false and do NOT
     * increment the counter, so a transient outage never mass-parks healthy projects.
     *
     * @param int $pid The project ID of the failed project.
     * @param string $reason The reason for the failure.
     * @param bool $countTowardCap Whether to increment the failure attempts counter for the project. Default is true.
     *
     * @return void
     * @throws ReflectionException
     * @throws Throwable
     */
    private function _releaseFailedProject(int $pid, string $reason, bool $countTowardCap = true): void
    {
        $redis       = $this->requireQueueHandler()->getRedisClient();
        $attemptsKey = self::FAILED_ATTEMPTS_KEY_PREFIX . $pid;

        if ($countTowardCap) {
            $attempts = (int)$redis->incr($attemptsKey);
            $redis->expire($attemptsKey, 60 * 60 * 24);
        } else {
            $attempts = (int)$redis->get($attemptsKey);
        }

        if ($countTowardCap && $attempts >= self::MAX_FAST_ANALYSIS_ATTEMPTS) {
            $this->logger->error('fast_analysis_parked', ['pid' => $pid, 'attempts' => $attempts, 'reason' => $reason]);
            $this->_updateProject($pid, ProjectStatus::STATUS_NOT_TO_ANALYZE);
            $redis->del([$attemptsKey]);
        } else {
            $this->logger->debug('fast_analysis_released_for_retry', ['pid' => $pid, 'attempts' => $attempts, 'reason' => $reason]);
            $this->_updateProject($pid, ProjectStatus::STATUS_NEW);
        }

        // release the processing lock in both branches so the next cycle can re-pick it
        $this->_releaseProcessingLock($pid);
    }

    /**
     * Release the processing lock this batch took on $pid, so the next cycle can re-pick the project.
     * It does nothing when the lock expired and another daemon took it, or when this batch never took it.
     *
     * @throws ReflectionException
     * @throws Exception
     */
    private function _releaseProcessingLock(int $pid): void
    {
        $token = $this->processingLockTokens[$pid] ?? null;
        if ($token === null) {
            return;
        }

        // Forget the token only once the release went through, so a retry after a Redis error can still release.
        $this->_processingLock()->release(self::PROCESSING_LOCK_KEY_PREFIX . $pid, $token);
        unset($this->processingLockTokens[$pid]);
    }

    /**
     * Built on every call: _rebuildQueueHandler() can replace the handler, and with it the Redis client.
     *
     * @throws ReflectionException
     * @throws Exception
     */
    private function _processingLock(): RedisLock
    {
        return new RedisLock($this->requireQueueHandler()->getRedisClient());
    }

    /**
     * Return the set of (segment, job) pairs to SKIP when publishing, as a lookup map keyed
     * "id_segment:id_job". Deliberately cheap on the common path: on the first attempt nothing
     * has been analyzed yet, so the .ser payload already is the authoritative to-do list — we
     * publish it whole and issue NO DB query (this is exactly why the .ser exists).
     *
     * Only on a retry (the S1a _fAttempts counter is > 0, i.e. a previous attempt failed) do we
     * read, from the master node, the rows the TM workers already finished. The key is
     * "id_segment:id_job", NOT id_segment alone: the same source segment is inserted once per
     * job and published once per job/target-language (segment_translations PK is
     * (id_segment, id_job)), and each language must be analyzed — a per-segment skip would drop
     * the second language.
     *
     * This is a retry traffic optimisation, not a correctness requirement: re-publishing is
     * already absorbed idempotently by the TM worker (PR #4670). The DB is touched only after a
     * failure, never on the common first-attempt path.
     *
     * @return array<string, true> membership map "id_segment:id_job" => true (test with isset())
     * @throws Throwable
     */
    private function _getAlreadyAnalyzedSegments(int $pid): array
    {
        // first attempt → nothing analyzed yet → publish the whole .ser, no DB query
        if ((int)$this->requireQueueHandler()->getRedisClient()->get(self::FAILED_ATTEMPTS_KEY_PREFIX . $pid) === 0) {
            return [];
        }

        return $this->db()->transaction(function () use ($pid): array {
            $stmt = $this->db()->getConnection()->prepare(
                "SELECT st.id_segment, st.id_job
                   FROM segment_translations st
                   JOIN jobs j ON j.id = st.id_job
                  WHERE j.id_project = :pid
                    AND st.tm_analysis_status IN ('DONE', 'SKIPPED')"
            );
            $stmt->execute([':pid' => $pid]);

            $alreadyAnalyzed = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $alreadyAnalyzed[(int)$row['id_segment'] . ':' . (int)$row['id_job']] = true;
            }
            $stmt->closeCursor();

            return $alreadyAnalyzed;
        });
    }

    /**
     * @param list<string> $tuple_list
     * @param list<mixed> $bind_values
     *
     * @throws PDOException
     */
    protected function _executeInsert(array $tuple_list, array $bind_values): void
    {
        $db = $this->db();
        $query_st = "INSERT INTO `segment_translations` ( 
                                      id_job, 
                                      id_segment, 
                                      segment_hash, 
                                      match_type, 
                                      eq_word_count, 
                                      standard_word_count 
                                 ) VALUES "
            . implode(", ", $tuple_list) .
            " ON DUPLICATE KEY UPDATE
                        match_type          = IF( tm_analysis_status IN ( 'SKIPPED', 'DONE' ), match_type, VALUES( match_type ) ),
                        eq_word_count       = IF( tm_analysis_status IN ( 'SKIPPED', 'DONE' ), eq_word_count, VALUES( eq_word_count ) ),
                        standard_word_count = IF( tm_analysis_status IN ( 'SKIPPED', 'DONE' ), standard_word_count, VALUES( standard_word_count ) )
                ";

        $this->logger->debug("Executed " . (count($tuple_list)));
        $stmt = $db->getConnection()->prepare($query_st);
        $stmt->execute($bind_values);
        $stmt->closeCursor();
    }

    /**
     * The per-job settings the analysis needs, resolved once per (id_job, password) pair.
     *
     * The MT application threshold is job-scoped since it became editable after project creation, so
     * it cannot be read once for the whole project like the rest of the analysis configuration. It is
     * returned already reduced to the value the queue element should carry, rather than as a raw row,
     * so the precedence lives here and not spliced through the publish loop.
     *
     * Three legs, in order: the job row, then the project row through the resolver, then
     * $projectMtQualityValue.
     *
     * The project row has to be consulted here even though main() already read the project
     * metadata, because this read is the one that can miss. It runs in the publish loop, outside
     * any transaction, so ProxySQL is free to route it to a read replica that has not caught up
     * with a project created seconds earlier (@see \Model\ProjectCreation\JobCreationService for
     * the same hazard, documented). With the project leg switched off, such a miss fell through to
     * a hard-coded 85 and silently analysed at a threshold the owner never chose.
     *
     * $projectMtQualityValue stays as the last resort rather than the second one: it is the value
     * main() materialised for this project, but it is not the fresher of the two — that read goes
     * through setCacheTTL(3600), so it can be answered from Redis without touching the master at
     * all.
     *
     * @param int|null $idProject the project the job belongs to, or null when it is not known
     * @param int|null $projectMtQualityValue the project-wide threshold main() read for this project
     *
     * @return array{
     *     tm_prioritization: ?MetadataStruct,
     *     dialect_strict: ?MetadataStruct,
     *     dialect_variants: ?MetadataStruct,
     *     public_tm_penalty: ?MetadataStruct,
     *     mt_quality_value_in_editor: int|false
     * }
     * @throws Exception
     * @throws PDOException
     * @throws ReflectionException
     * @see JobSettingsResolver
     */
    protected function resolveJobAnalysisMetadata(int $idJob, string $password, ?int $idProject, ?int $projectMtQualityValue): array
    {
        $jobsMetadataDao = new MetadataDao($this->db());

        $jobMtQualityValue = (new JobSettingsResolver($this->db()))->resolve(
            $idJob,
            $password,
            $idProject,
            JobsMetadataMarshaller::MT_QUALITY_VALUE_IN_EDITOR->value,
            10 * 60
        );

        return [
            'tm_prioritization' => $jobsMetadataDao->get($idJob, $password, JobsMetadataMarshaller::TM_PRIORITIZATION->value, 10 * 60),
            'dialect_strict' => $jobsMetadataDao->get($idJob, $password, JobsMetadataMarshaller::DIALECT_STRICT->value, 10 * 60),
            'dialect_variants' => $jobsMetadataDao->get($idJob, $password, JobsMetadataMarshaller::DIALECT_VARIANTS->value, 10 * 60),
            'public_tm_penalty' => $jobsMetadataDao->get($idJob, $password, JobsMetadataMarshaller::PUBLIC_TM_PENALTY->value, 10 * 60),
            // `??`, not `?:`: a stored 0 is a real answer the owner chose and has to win over the
            // project value, and `false` is what the queue element carries when nothing is set at all.
            'mt_quality_value_in_editor' => $jobMtQualityValue ?? $projectMtQualityValue ?? false,
        ];
    }

    /**
     * @param ProjectStruct $projectStruct
     * @param string $projectFeaturesString
     * @param array<string, int|float> $equivalentWordMapping
     * @param FeatureSet $featureSet
     * @param bool $perform_Tms_Analysis
     * @param bool|null $mt_evaluation
     * @param bool|null $mt_qe_workflow_enabled
     * @param MTQEWorkflowParams|null $mt_qe_workflow_parameters
     * @param int|null $mt_quality_value_in_editor
     * @param array<int, string>|null $subfiltering_handlers
     * @param bool $icu_enabled
     * @param bool|null $pretranslate_101
     * @param string|null $pretranslate_101_status
     * @param bool|null $pretranslate_101_lock
     * @param string|null $pretranslate_100_status
     * @param bool|null $pretranslate_100_lock
     * @return int
     * @throws Throwable
     */
    protected function _insertFastAnalysis(
        ProjectStruct       $projectStruct,
        string              $projectFeaturesString,
        array               $equivalentWordMapping,
        FeatureSet          $featureSet,
        bool                $perform_Tms_Analysis = true,
        ?bool               $mt_evaluation = false,
        ?bool               $mt_qe_workflow_enabled = false,
        ?MTQEWorkflowParams $mt_qe_workflow_parameters = null,
        ?int                $mt_quality_value_in_editor = JobsMetadataMarshaller::DEFAULT_MT_QUALITY_VALUE,
        ?array              $subfiltering_handlers = [],
        bool                $icu_enabled = false,
        ?bool               $pretranslate_101 = null,
        ?string             $pretranslate_101_status = null,
        ?bool               $pretranslate_101_lock = null,
        ?string             $pretranslate_100_status = null,
        ?bool               $pretranslate_100_lock = null
    ): int
    {
        $pid = $projectStruct->id;
        if ($pid === null) {
            throw new RuntimeException('ProjectStruct has no ID');
        }
        $total_eq_wc = 0;
        $total_standard_wc = 0;

        $tuple_list = [];
        $bind_values = [];
        $totalSegmentsToAnalyze = 0;
        foreach ($this->segments as $k => $v) {
            $jid_pass = explode("-", $v['jsid']);

            // only to remember the meaning of $k
            // EX: 21529088-42593:b433193493c6,42594:b4331aacf3d4
            //$id_segment = $jid_fid[ 0 ];

            $list_id_jobs_password = $jid_pass[1];

            [$eq_word, $standard_words, $match_type] = $this->_getWordCountForSegment($v, $equivalentWordMapping);

            $total_eq_wc += $eq_word;
            /** @noinspection PhpUnusedLocalVariableInspection */
            $total_standard_wc += $standard_words;

            $list_id_jobs_password = explode(',', $list_id_jobs_password);
            foreach ($list_id_jobs_password as $id_job) {
                [$id_job,] = explode(":", $id_job);

                $bind_values[] = (int)$id_job;
                $bind_values[] = (int)$v['id'];
                $bind_values[] = $v['segment_hash'];
                $bind_values[] = $match_type;
                $bind_values[] = ((float)$eq_word > $v['raw_word_count']) ? $v['raw_word_count'] : (float)$eq_word;
                $bind_values[] = ((float)$standard_words > $v['raw_word_count']) ? $v['raw_word_count'] : (float)$standard_words;

                $tuple_list[] = "( ?,?,?,?,?,? )";
                $totalSegmentsToAnalyze++;

                //WE TRUST ON THE FAST ANALYSIS RESULTS FOR THE WORD COUNT
                //here we are pruning the segments that must not be sent to the engines for the TM analysis
                //because we multiply the word_count with the equivalentWordMapping ( and this can be 0 for some values )
                //we must check if the value of $fastReport[ $k ]['wc'] and not $data[ 'eq_word_count' ]
                if ($this->segments[$k]['wc'] > 0 && $perform_Tms_Analysis) {
                    /**
                     *
                     * IMPORTANT
                     * id_job will be taken from languages ( 80415:fr-FR,80416:it-IT )
                     */
                    $this->segments[$k]['pid'] = $pid;
                    $this->segments[$k]['ppassword'] = $projectStruct->password;
                    $this->segments[$k]['date_insert'] = (new DateTime())->format('Y-m-d H:i:s');
                    $this->segments[$k]['eq_word_count'] = ((float)$eq_word > $v['raw_word_count']) ? $v['raw_word_count'] : (float)$eq_word;
                    $this->segments[$k]['standard_word_count'] = ((float)$standard_words > $v['raw_word_count']) ? $v['raw_word_count'] : (float)$standard_words;
                    $this->segments[$k]['match_type'] = $match_type;
                    $this->segments[$k]['fast_exact_match_type'] = $v['match_type'];
                } elseif ($perform_Tms_Analysis) {
                    $this->logger->debug('Skipped Fast Segment: ' . var_export($this->segments[$k], true));
                    // this segment must not be sent to the TM analysis queue
                    unset($this->segments[$k]);
                } else {
                    //In this case the TM analysis is disabled
                    //ALL segments must not be sent to the TM analysis queue
                    //do nothing, but $perform_Tms_Analysis is false, so we want delete all elements after the end of the loop
                }

                if (($totalSegmentsToAnalyze % 200) == 0) {
                    // Let a PDOException propagate to main()'s catch (Throwable): it classifies the
                    // failure (infra / deadlock / lock-timeout → uncounted retry) via
                    // _isInfrastructureFailure. Swallowing it into a return code here dropped that
                    // classification and, on a non-numeric SQLSTATE, made `getCode() * -1` raise a
                    // TypeError inside the catch (U4).
                    $this->_executeInsert($tuple_list, $bind_values);
                    $tuple_list = [];
                    $bind_values = [];
                }
            }

            //anyway, this key must be removed because he is no more needed and we want not to send it to the queue
            unset($this->segments[$k]['wc']);
            if (!$perform_Tms_Analysis) {
                unset($this->segments[$k]);
            }
        }

        if (($totalSegmentsToAnalyze % 200) != 0) {
            // PDOException propagates to main()'s catch (Throwable) for correct classification (U4).
            $this->_executeInsert($tuple_list, $bind_values);
        }

        unset($tuple_list);

        $data2 = ['fast_analysis_wc' => $total_eq_wc];
        $where = ["id" => $pid];

        // PDOException from the transaction propagates to main()'s catch (Throwable) for correct
        // classification (infra / deadlock → uncounted retry) instead of being swallowed into a
        // return code that, on a non-numeric SQLSTATE, made `getCode() * -1` raise a TypeError (U4).
        $project_creation_success = $this->db()->transaction(function () use ($perform_Tms_Analysis, $pid, $data2, $where) {
            /*
             * IF NO TM ANALYSIS, update the jobs global word count
             */
            if (!$perform_Tms_Analysis) {
                $_details = $this->getProjectSegmentsTranslationSummary($pid);

                $this->logger->debug("--- trying to initialize job total word count.");

                /** @noinspection PhpUnusedLocalVariableInspection */
                $query_rollup = array_pop($_details); //Don't remove, needed to remove rollup row

                foreach ($_details as $job_info) {
                    $counter = new CounterModel($this->db());
                    $counter->initializeJobWordCount($job_info['id_job'], $job_info['password']);
                }
            }
            /* IF NO TM ANALYSIS, upload the jobs global word count */

            return $this->db()->update('projects', $data2, $where);
        });

        // the projects row was written outside the DAO, so evict its id-keyed cache by hand
        $this->getProjectDao()->destroyCache($pid);

        $engine = EnginesFactory::getInstance($this->actual_project_row['id_mt_engine'], $this->db(), AbstractEngine::class);
        if ($engine->isAdaptiveMT()) {
            $engine->syncMemories($this->actual_project_row, array_values($this->segments));
        }

        if ($totalSegmentsToAnalyze) {
            $queueInfo = $this->_getQueueAddressesByPriority($totalSegmentsToAnalyze, $engine);

            $this->logger->debug("Publish Segment Translations to the queue --> $queueInfo->queue_name: $totalSegmentsToAnalyze");
            $this->logger->debug("Elements: $totalSegmentsToAnalyze");

            try {
                $this->_setTotal(['pid' => $pid, 'queueInfo' => $queueInfo]);
            } catch (Exception $e) {
                $this->logger->debug($e->getMessage() . " " . $e->getTraceAsString());
                throw $e;
            }

            // Marked as still publishing until the loop ends, so a publish that stops part way does not make the
            // queue look full with segments never sent
            $this->_registerOnMtQueue($pid, $queueInfo, MtQueueLoadReader::PUBLISHING);

            $time_start = microtime(true);

            /**
             * Reset the indexes of the list to get the context easily
             */
            $this->segments = array_values($this->segments);

            /**
             * Idempotent publish (cheap): on the first attempt this is empty and we publish
             * the whole .ser; only when an earlier attempt counted a failure does it hold the
             * (segment, job) pairs the TM workers already analysed (DONE or SKIPPED rows, read from
             * the DB), so a partial-publish crash does not re-queue segments that were already
             * processed. A retry after an infra failure republishes them, and the worker skips them.
             */
            $alreadyAnalyzed = $this->_getAlreadyAnalyzedSegments($pid);

            // Pre-fetch metadata cache — values are per (id_job, password) pair,
            // identical across all segments of the same job/language
            $metadataCache = [];
            foreach ($this->segments as $k => $queue_element) {
                $queue_element['pid'] = $pid;
                $queue_element['id_segment'] = $queue_element['id'];
                $queue_element['pretranslate_100'] = $this->actual_project_row['pretranslate_100'];
                $queue_element[ProjectsMetadataMarshaller::PRE_TRANSLATE_100_STATUS->value] = $pretranslate_100_status;
                $queue_element[ProjectsMetadataMarshaller::PRE_TRANSLATE_100_LOCK->value] = $pretranslate_100_lock;
                $queue_element[ProjectsMetadataMarshaller::PRE_TRANSLATE_101->value] = $pretranslate_101;
                $queue_element[ProjectsMetadataMarshaller::PRE_TRANSLATE_101_STATUS->value] = $pretranslate_101_status;
                $queue_element[ProjectsMetadataMarshaller::PRE_TRANSLATE_101_LOCK->value] = $pretranslate_101_lock;
                $queue_element['tm_keys'] = $this->actual_project_row['tm_keys'];
                $queue_element['id_tms'] = $this->actual_project_row['id_tms'];
                $queue_element['id_mt_engine'] = $this->actual_project_row['id_mt_engine'];
                $queue_element['features'] = $projectFeaturesString;
                $queue_element['only_private'] = $this->actual_project_row['only_private_tm'];
                $queue_element['context_before'] = $this->segments[$k - 1]['segment'] ?? null;
                $queue_element['context_after'] = $this->segments[$k + 1]['segment'] ?? null;

                $jobId_segmentId = explode("-", $queue_element['jsid']); // 749-49:7acfb82b8168,50:47c70434fe78,51:f3f5551e9c4f
                $passwordMap = $this->_mapJobPasswords($jobId_segmentId[1]); // id_job => password (see R4 below)

                /**
                 * remove some unuseful fields
                 */
                unset($queue_element['id']);
                unset($queue_element['jsid']);

                try {
                    //store the payable_rates array
                    $jobs_payable_rates = $queue_element['payable_rates'];

                    $languages_job = explode(",", $queue_element['target']);  //now target holds more than one language ex: ( 80415:fr-FR,80416:it-IT )
                    //in memory replacement avoid duplication of the segment list
                    //send in queue every element * number of languages
                    foreach ($languages_job as $_language) {
                        [$id_job, $language] = explode(":", $_language, 2);
                        // One copy per job: a setting of one language must not reach the next one.
                        $job_element = $queue_element;
                        // R4: resolve the password BY job id, not by array position. `jsid` and
                        // `target` are two DISTINCT GROUP_CONCATs with no guaranteed matching row
                        // order, so positional pairing could assign a job another job's password.
                        $password = $passwordMap[$id_job];

                        $job_element['password'] = $password;
                        $job_element['target'] = $language;
                        $job_element['id_job'] = $id_job;
                        $job_element['payable_rates'] = $jobs_payable_rates[$id_job]; // assign the right payable rate for the current job

                        $cacheKey = "$id_job:$password";
                        if (!isset($metadataCache[$cacheKey])) {
                            $metadataCache[$cacheKey] = $this->resolveJobAnalysisMetadata((int)$id_job, $password, $pid, $mt_quality_value_in_editor);
                        }
                        $tm_prioritization = $metadataCache[$cacheKey]['tm_prioritization'];
                        $dialect_strict = $metadataCache[$cacheKey]['dialect_strict'];
                        $dialect_variants = $metadataCache[$cacheKey]['dialect_variants'];
                        $public_tm_penalty = $metadataCache[$cacheKey]['public_tm_penalty'];

                        if (!empty($public_tm_penalty)) {
                            $job_element['public_tm_penalty'] = (int)$public_tm_penalty->value;
                        }

                        if ($tm_prioritization !== null) {
                            $job_element['tm_prioritization'] = $tm_prioritization->value == 1;
                        }

                        if ($mt_evaluation) {
                            $job_element['mt_evaluation'] = $mt_evaluation;
                        }

                        if ($dialect_strict) {
                            $job_element['dialect_strict'] = $dialect_strict->value == 1;
                        }

                        if ($dialect_variants) {
                            $job_element['dialect_variants'] = JobsMetadataMarshaller::unMarshall($dialect_variants);
                        }

                        $job_element['mt_qe_workflow_enabled'] = $mt_qe_workflow_enabled ?? false;
                        if ($mt_qe_workflow_enabled) {
                            $job_element['mt_qe_workflow_parameters'] = $mt_qe_workflow_parameters;
                        }
                        $job_element['mt_quality_value_in_editor'] = $metadataCache[$cacheKey]['mt_quality_value_in_editor'];

                        $job_element[JobsMetadataMarshaller::SUBFILTERING_HANDLERS->value] = $subfiltering_handlers;
                        $job_element[ProjectsMetadataMarshaller::ICU_ENABLED->value] = $icu_enabled;

                        // Idempotent publish: skip a (segment, job) the TM workers already
                        // analyzed on a previous crashed attempt so it is not re-queued
                        // (empty on the first attempt → publish everything).
                        if (isset($alreadyAnalyzed[(int)$job_element['id_segment'] . ':' . (int)$id_job])) {
                            continue;
                        }

                        $element = new QueueElement();
                        $element->params = new Params($job_element);
                        $element->classLoad = TMAnalysisWorker::class;

                        $this->requireQueueHandler()->publishToQueues($queueInfo->queue_name, new Message($element, ['persistent' => $this->requireQueueHandler()->persistent]));

                        if ($k % 100 == 0 || ($k + 1) == count($this->segments)) {
                            $this->logger->debug("AMQ Set Executed " . ($k + 1) . " Language: $language");
                        }
                    }
                } catch (Exception $e) {
                    $this->logger->debug($e->getMessage() . " " . $e->getTraceAsString());
                    throw $e;
                }
            }

            $this->_registerOnMtQueue($pid, $queueInfo, MtQueueLoadReader::PUBLISHED);

            $this->logger->debug('Done in ' . (microtime(true) - $time_start) . " seconds.");
        }

        return $project_creation_success;
    }

    /**
     * @param array<string, mixed> $segmentArray
     * @param array<string, int|float> $equivalentWordMapping
     *
     * @return array{float|int, float|int, string}
     */
    protected function _getWordCountForSegment(array $segmentArray, array $equivalentWordMapping): array
    {
        switch ($segmentArray['match_type']) {
            case '75%-84%':
            case '85%-94%':
            case '95%-99%':
                $eq_word = ($segmentArray['wc'] * $equivalentWordMapping['INTERNAL'] / 100);
                $match_type = 'INTERNAL';
                break;
            case(array_key_exists($segmentArray['match_type'], $equivalentWordMapping)):
                $eq_word = ($segmentArray['wc'] * $equivalentWordMapping[$segmentArray['match_type']] / 100);
                $match_type = $segmentArray['match_type'];
                break;
            default:
                $eq_word = $segmentArray['wc'];
                $match_type = "NO_MATCH";
                break;
        }

        //Set the industry word count equals to the equivalent word count, here we have no machine translation.
        // - The word count for Industry is by definition equal to the word count for Equivalent, except for machine translation (next phase).
        $standard_words = $eq_word;

        return [$eq_word, $standard_words, $match_type];
    }

    /**
     * Parse the `jsid` column's "id_job:password,id_job:password,..." payload into a map keyed by
     * job id, so the password is resolved by id rather than by array position. The `jsid` and
     * `target` columns are two independent GROUP_CONCAT(DISTINCT ...) with no guaranteed matching
     * row order, so pairing them positionally could hand a job another job's password (R4).
     *
     * @param string $jobPasswordCsv e.g. "49:passA,50:passB,51:passC"
     *
     * @return array<string, string> id_job => password
     */
    private function _mapJobPasswords(string $jobPasswordCsv): array
    {
        $map = [];
        foreach (explode(",", $jobPasswordCsv) as $entry) {
            [$idJob, $password] = explode(":", $entry, 2);
            $map[$idJob] = $password;
        }

        return $map;
    }

    /**
     * @param int $pid
     *
     * @return array<int, array<string, mixed>>
     * @throws Exception
     */
    protected function _getSegmentsForFastVolumeAnalysis(int $pid): array
    {
        //Fallback used only when the serialized .ser payload is missing: it must reconstruct
        //the SAME set ProjectManager writes to the .ser (see writeFastAnalysisData /
        //SegmentStorageService::cleanSegmentsMetadata), i.e. every segment shown in cattool.
        //It must NOT drop locked/ICE segments: the .ser includes segments later marked
        //ICE/locked by pre-translation, and the completion gate
        //(ProjectCompletionRepository::getProjectSegmentsTranslationSummary) counts all
        //show_in_cattool=1 rows, so excluding them here would desync the two paths and could
        //strand a project.

        $query = <<<HD
            SELECT concat( s.id, '-', group_concat( distinct concat( j.id, ':' , j.password ) ) ) AS jsid, s.segment, 
                j.source, s.segment_hash, 
                s.id as id,
                s.raw_word_count,
                GROUP_CONCAT( DISTINCT CONCAT( j.id, ':' , j.target ) ) AS target,
                CONCAT( '{', GROUP_CONCAT( DISTINCT CONCAT( '"', j.id, '"', ':' , j.payable_rates ) SEPARATOR ',' ), '}' ) AS payable_rates
            FROM segments AS s
            INNER JOIN files_job AS fj ON fj.id_file = s.id_file
            INNER JOIN jobs as j ON fj.id_job = j.id
                WHERE j.id_project = ?
                AND s.show_in_cattool = 1
            GROUP BY s.id
            ORDER BY s.id
HD;

        $db = $this->db();
        try {
            $connection = $db->getConnection();
            // The payable_rates JSON + the password/target concats can exceed MySQL's default
            // group_concat_max_len (1024 bytes) on multi-job / multi-language projects. A silent
            // truncation yields invalid JSON (json_decode → null → array_map(null) TypeError) and a
            // misparsed password/target map, so raise the session limit (64 MB) before the query (D1).
            $connection->exec("SET SESSION group_concat_max_len = 67108864");
            $stmt = $connection->prepare($query);
            $stmt->setFetchMode(PDO::FETCH_ASSOC);
            $stmt->execute([$pid]);
            $results = $stmt->fetchAll();
        } catch (PDOException $e) {
            $this->logger->error($e->getMessage());
            throw $e;
        }

        return array_map(function ($segment) {
            $segment['payable_rates'] = array_map(function ($rowPayable) {
                return json_encode($rowPayable);
            }, json_decode($segment['payable_rates'], true));

            return $segment;
        }, $results);
    }

    /**
     * How many segments are in queue before this?
     *
     * @param array{total?: int|null, pid?: int|null, queueInfo?: Context|null} $config
     * @throws Exception
     */
    protected function _setTotal(
        array $config = [
            'total' => null,
            'pid' => null,
            'queueInfo' => null
        ]
    ): void
    {
        if (empty($config['pid'])) {
            throw new Exception('Cannot set a Total without a Queue ID.');
        }

        if (!empty($config['total'])) {
            $_total = $config['total'];
        } else {
            if (empty($config['queueInfo'])) {
                throw new Exception('Need a queue name to get it\'s total or you must provide one');
            }

            $_total = $this->requireQueueHandler()->getQueueLength($config['queueInfo']->queue_name);
        }

        $this->requireQueueHandler()->getRedisClient()->setex(RedisKeys::TOTAL_SEGMENTS_TO_WAIT . $config['pid'], 60 * 60 * 24 /* 24 hours TTL */, $_total);

        $queueInfo = $config['queueInfo'] ?? null;
        if ($queueInfo === null) {
            throw new Exception('Need a queueInfo to track queue position');
        }

        // D3: a released project re-runs _setTotal on every bounded retry (S1a), so drop any stale
        // entry for this pid before appending — otherwise it lands in the position list once per
        // attempt and inflates the queue-position/ETA estimate for everyone behind it.
        $redis = $this->requireQueueHandler()->getRedisClient();
        $redis->lrem($queueInfo->redis_key, 0, (string)$config['pid']);
        $redis->rpush($queueInfo->redis_key, [$config['pid']]);
    }

    /**
     * Engines whose projects are analysed on the MT queue.
     *
     * Example: a project with a Lara job goes to P4.
     *
     * @var list<class-string<AbstractEngine>>
     */
    private const array MT_QUEUE_ENGINES = [Lara::class];

    /**
     * Tells whether the engine's projects go to the MT queues.
     *
     * Example: a Lara engine gives true; DeepL, MyMemory or no engine at all gives false.
     */
    protected function _usesMtQueue(?AbstractEngine $engine): bool
    {
        foreach (self::MT_QUEUE_ENGINES as $class) {
            if ($engine instanceof $class) {
                return true;
            }
        }

        return false;
    }

    /**
     * Names of the MT queue engines as the `engines.class_load` column may hold them: full class name and short name.
     *
     * Each engines row keeps `class_load` as it was written when the engine was added: older rows hold the
     * short name, newer ones the full class name, and EnginesFactory loads the same engine from both. The pick
     * query compares the column as text, so it must list both forms.
     *
     * Note: a subclass of an engine must be listed in MT_QUEUE_ENGINES by its own name. `_usesMtQueue()`
     * matches it through `instanceof`; this list matches only the names written here.
     *
     * Example: [Lara::class] gives ['Utils\Engines\Lara', 'Lara'].
     *
     * @return list<string>
     */
    public static function mtQueueEngineClassLoads(): array
    {
        $names = [];
        foreach (self::MT_QUEUE_ENGINES as $class) {
            $names[] = $class;
            $names[] = basename(str_replace('\\', '/', $class));
        }

        return $names;
    }

    /** Reads the MT queue loads; built on first use, then kept for its warning rate limit. */
    private ?MtQueueLoadReader $mtQueueLoadReader = null;

    /**
     * Current Unix time; tests replace it to move the clock.
     */
    protected function _now(): int
    {
        return time();
    }

    /**
     * MT analysis queues in the context list, P4 then P5, whatever their order in the config.
     *
     * Example: a list with P1, P3 and P4 gives ['P4' => <P4 context>].
     *
     * @return array<string, Context>
     */
    protected function _mtQueueContexts(): array
    {
        $contexts = [];
        foreach (['P4', 'P5'] as $key) {
            if (isset($this->_queueContextList->list[$key])) {
                $contexts[$key] = $this->_queueContextList->list[$key];
            }
        }

        return $contexts;
    }

    /**
     * Logs the caps of the MT queues at start and after each config reload, plus each setting the config rejected.
     *
     * Example: `P5[max_queued_segments] = 25.000` logs `mt_queue_setting_invalid` and P5 runs with no segment cap.
     */
    protected function _logMtQueueSettings(): void
    {
        $settings = [];
        foreach ($this->_mtQueueContexts() as $key => $context) {
            $settings[$key] = [
                'max_queued_segments' => $context->max_queued_segments,
                'max_queued_projects' => $context->max_queued_projects,
                'accept_new_projects' => $context->accept_new_projects,
                'max_executors'       => $context->max_executors,
            ];

            foreach ($context->invalid_settings as $setting => $value) {
                $this->logger->error('mt_queue_setting_invalid', ['queue' => $key, 'key' => $setting, 'value' => $value]);
            }
        }

        if ($settings !== []) {
            $this->logger->info('mt_queue_settings', $settings);
        }
    }

    /**
     * How busy each MT queue is now, P4 first, for the hold and routing decisions.
     *
     * Unknown values never make a queue full. _setTotal() still needs Jolokia, so during a Jolokia outage
     * publishing fails exactly as it did before this check.
     *
     * Example: P4 with 500 messages in the broker and 60 segments left in its live projects gives segmentLoad 500.
     *
     * @return list<MtQueueLoad>
     * @throws RuntimeException
     */
    protected function _readMtQueueLoads(): array
    {
        return $this->_mtQueueLoadReader()->read($this->requireQueueHandler(), $this->_mtQueueContexts());
    }

    /** Seconds between two `mt_queues_full` logs while the MT queues stay full. */
    private const int MT_QUEUES_FULL_LOG_INTERVAL_SECONDS = 60;

    /**
     * When `mt_queues_full` was last logged; null while the MT queues are not holding projects back.
     *
     * Example: queues full since 1000 and logged then gives 1000; once a queue opens again it goes back to null.
     */
    private ?int $mtQueuesFullLoggedAt = null;

    /**
     * Tells whether Lara projects must wait in NEW because no MT queue can take a project now.
     *
     * NEW is the waiting room: when no MT queue can take a project, Lara projects stay NEW in id order and
     * projects with other engines are still picked. With every cap off and every MT queue accepting new
     * projects it reads nothing and never holds. It logs `mt_queues_full` when the queues fill up, then at most
     * once a minute while they stay full, and `mt_queues_open` once when a queue can take projects again. Every
     * change is logged at once, so queues that open and fill again on each published project log each change.
     * With no MT queue in the config it holds too, and `mt_queues_full` says `reason: no_mt_queue`.
     *
     * Example: P4 and P5 both at their segment cap gives true.
     *
     * @throws RuntimeException
     */
    protected function _mtQueuesHold(): bool
    {
        $wasHolding = $this->mtQueuesFullLoggedAt !== null;

        // P4 and P5 both removed from the config: a Lara project picked now would have no queue, fail each of its
        // attempts within seconds and be parked for good, so it waits in NEW until a queue is back
        if ($this->_mtQueueContexts() === []) {
            $this->_logMtQueuesFull(['queues' => [], 'reason' => 'no_mt_queue']);

            return true;
        }

        // With no limit set, no MT queue can be full: skip the load read and its Jolokia and Redis calls
        if (!$this->_mtQueueLimitsInUse()) {
            // A config reload turned the limits off while the queues were full: the held projects go now
            if ($wasHolding) {
                $this->logger->info('mt_queues_open', ['queues' => [], 'reason' => 'limits_off']);
                $this->mtQueuesFullLoggedAt = null;
            }

            return false;
        }

        $loads = $this->_readMtQueueLoads();
        $hold  = MtQueueSelector::holds($loads);

        if ($hold) {
            $this->_logMtQueuesFull(['queues' => $this->_mtQueuesForLog($loads)]);
        } elseif ($wasHolding) {
            $this->logger->info('mt_queues_open', ['queues' => $this->_mtQueuesForLog($loads)]);
            $this->mtQueuesFullLoggedAt = null;
        }

        return $hold;
    }

    /**
     * Logs `mt_queues_full` when the hold starts, then at most once a minute while it lasts.
     *
     * Example: a hold seen at 1000, 1010 and 1060 logs at 1000 and 1060.
     *
     * @param array<string, mixed> $context
     */
    private function _logMtQueuesFull(array $context): void
    {
        $now = $this->_now();
        if ($this->mtQueuesFullLoggedAt === null || $now - $this->mtQueuesFullLoggedAt >= self::MT_QUEUES_FULL_LOG_INTERVAL_SECONDS) {
            $this->logger->info('mt_queues_full', $context);
            $this->mtQueuesFullLoggedAt = $now;
        }
    }

    /**
     * Tells whether any MT queue has a cap set or refuses new projects, the only cases where a queue can be full.
     *
     * Example: P4 and P5 with both caps at 0 and accept_new_projects on give false.
     */
    private function _mtQueueLimitsInUse(): bool
    {
        foreach ($this->_mtQueueContexts() as $context) {
            if ($context->max_queued_segments > 0 || $context->max_queued_projects > 0 || !$context->accept_new_projects) {
                return true;
            }
        }

        return false;
    }

    /**
     * The loads of the MT queues by queue key, for the `mt_queues_full` and `mt_queues_open` logs.
     *
     * Example: one P4 load gives ['P4' => ['segment_load' => 500, ...]].
     *
     * @param list<MtQueueLoad> $loads
     *
     * @return array<string, array<string, mixed>>
     */
    private function _mtQueuesForLog(array $loads): array
    {
        $queues = [];
        foreach ($loads as $load) {
            $queues[$load->key] = $load->toLogArray();
        }

        return $queues;
    }

    /**
     * Records a project being published, or published, to an MT queue, so the queue counts it as live; other
     * queues are skipped.
     *
     * Example: pid 11 published to P4 becomes a field of 'analysis_queue_P4_live_pids'; on P1 nothing happens.
     *
     * @param int $pid
     * @param Context $queueInfo
     * @param MtQueueLoadReader::PUBLISHING|MtQueueLoadReader::PUBLISHED $state
     *
     * @throws RuntimeException
     */
    protected function _registerOnMtQueue(int $pid, Context $queueInfo, string $state): void
    {
        $key = array_search($queueInfo, $this->_mtQueueContexts(), true);
        if ($key !== false) {
            $this->_mtQueueLoadReader()->register($this->requireQueueHandler(), $key, $queueInfo, $pid, $state);
        }
    }

    private function _mtQueueLoadReader(): MtQueueLoadReader
    {
        return $this->mtQueueLoadReader ??= new MtQueueLoadReader($this->db(), $this->logger, fn (): int => $this->_now());
    }

    /**
     * Chooses the MT queue for the project being published and logs the choice as `mt_project_routed`.
     *
     * With a single MT queue there is nothing to choose, so it reads no load. With P4 and P5 it reads both
     * loads, and MtQueueSelector::pick() keeps a retried project on its queue, else takes the lightest
     * available queue. The log's `age_seconds` counts from the project's creation, so it includes the wait in
     * NEW and the fast analysis, and on a retry the earlier publish too; null when create_date is missing.
     * `segments_to_publish` is the caller's count: one per segment and job, taken before 0-word segments are
     * dropped, so it can be a little above the messages actually sent.
     *
     * Example: P4 at 5000 segments and P5 at 100 sends project 301 to P5 and logs
     * ['pid' => 301, 'queue' => 'P5', 'age_seconds' => 300, 'segments_to_publish' => 42, 'queues' => [...]].
     *
     * @throws RuntimeException
     * @throws LogicException
     */
    protected function _routeMtProject(int $segmentsToPublish): Context
    {
        $contexts = $this->_mtQueueContexts();
        if ($contexts === []) {
            // Never reached: _mtQueuesHold() keeps Lara projects in NEW while the config has no MT queue
            throw new LogicException('No MT queue for a Lara project');
        }

        $pid = (int)$this->actual_project_row['id'];

        // With one MT queue there is nothing to choose, so no load is read and $loads stays []. With two, the
        // reader gives one load per queue, so pick() never gets an empty list.
        $loads = count($contexts) > 1 ? $this->_readMtQueueLoads() : [];
        $key   = $loads === [] ? array_key_first($contexts) : MtQueueSelector::pick($loads, $pid)->key;

        // PHP writes create_date with date(), in the time zone strtotime() parses it in, so the difference is
        // real seconds; max(0, ...) hides a clock that went back
        $created = strtotime((string)($this->actual_project_row['create_date'] ?? ''));

        $log = [
            'pid'                 => $pid,
            'queue'               => $key,
            'age_seconds'         => $created === false ? null : max(0, $this->_now() - $created),
            'segments_to_publish' => $segmentsToPublish,
        ];
        if ($loads !== []) {
            $log['queues'] = $this->_mtQueuesForLog($loads);
        }
        $this->logger->info('mt_project_routed', $log);

        // The context list's own object: _registerOnMtQueue() finds the queue by identity
        return $contexts[$key];
    }

    /**
     * Chooses the queue for the project being published, from its engine and the number of segments to publish.
     *
     * Lara projects go to an MT queue, chosen by _routeMtProject(); other MT engines go to P3; projects with no
     * MT engine go to P1, or to P2 from 10000 segments.
     *
     * When the config lacks P1, P2 or P3, the project goes to another of them (see _analysisQueue()).
     *
     * Example: a DeepL project gives P3; a project with no engine and 20000 segments gives P2.
     *
     * @throws RuntimeException
     * @throws LogicException
     */
    protected function _getQueueAddressesByPriority(int $queueLen, AbstractEngine $mtEngine): Context
    {
        return match (true) {
            $this->_usesMtQueue($mtEngine) => $this->_routeMtProject($queueLen),
            !$mtEngine instanceof MyMemory && !$mtEngine instanceof NONE => $this->_analysisQueue('P3'),
            $queueLen >= 10000 => $this->_analysisQueue('P2'),
            default => $this->_analysisQueue('P1'),
        };
    }

    /**
     * The queue $wanted, or when the config lacks it, the first of P1, P2 and P3 it has, logged as
     * `analysis_queue_fallback`. Any of them analyses the project, as they all run the same worker: only
     * the workers that share the load change.
     *
     * Example: with no P3 in the config, a DeepL project goes to P1.
     *
     * @throws LogicException
     */
    private function _analysisQueue(string $wanted): Context
    {
        $contextList = $this->_queueContextList->list;
        if (isset($contextList[$wanted])) {
            return $contextList[$wanted];
        }

        foreach (self::ANALYSIS_QUEUE_KEYS as $key) {
            if (isset($contextList[$key])) {
                $this->logger->warning('analysis_queue_fallback', ['pid' => (int)$this->actual_project_row['id'], 'queue' => $wanted, 'used' => $key]);

                return $contextList[$key];
            }
        }

        // Never reached: _validateConfiguration() refuses a config with none of them
        throw new LogicException('None of the analysis queues P1, P2 and P3 in the config');
    }

    /**
     * Picks the NEW project with the lowest id and takes its Redis processing lock; [] when none can be taken.
     *
     * It takes one project at a time on purpose. The MT queue hold check runs once per pick, before the
     * project is chosen, so each Lara project is checked against fresh queue loads and a queue goes at most
     * one project past its cap for each fast daemon of the instance: two daemons on two machines can both
     * see room and publish one project each. With several projects per pick, all of them would go in on the
     * same check.
     * The result is still a list, empty or with one row, so main() keeps a single loop over it.
     *
     * Example: with NEW projects 11 and 12 waiting, it gives [<row of project 11>].
     *
     * @return array<int, array<string, mixed>>
     * @throws Throwable
     */
    protected function _lockNextProjectToAnalyze(): array
    {
        // Read the MT queue loads before the transaction opens. The read can wait on Jolokia up to 3 s per
        // queue, and a failed DB read inside an open transaction would mark it unable to commit.
        $holdMtProjects = $this->_mtQueuesHold();

        // Every instance, 0 included, picks only the projects it created. Each instance keeps its processing
        // locks in its own Redis database, so a daemon cannot see the lock another instance holds on a
        // project: picking another instance's projects could analyse the same project twice.
        $bindParams = [
            'project_status' => ProjectStatus::STATUS_NEW,
            'instance_id'    => AppConfig::$INSTANCE_ID,
        ];

        // While no MT queue can take a project, skip every project with a job on an MT engine; the others go on.
        // A skipped project stays NEW, so the next cycle tries it again. One MT job is enough to hold the whole
        // project: project creation gives every job the same engine, and holding a mixed one errs on the safe side.
        // Cost: MySQL walks the NEW projects in id order and runs this check on each one until it finds a project
        // it may pick, so every held Lara project older than that one is checked again on each pick. The work
        // grows with the projects waiting in NEW, not with the projects table, and is paid only while held.
        $and_NotMtProject = null;
        if ($holdMtProjects) {
            $placeholders = [];
            foreach (self::mtQueueEngineClassLoads() as $i => $classLoad) {
                $placeholders[]            = ":mt_class_$i";
                $bindParams["mt_class_$i"] = $classLoad;
            }
            $and_NotMtProject = ' AND NOT EXISTS (
                SELECT 1 FROM jobs mt_jobs INNER JOIN engines mt_engines ON mt_engines.id = mt_jobs.id_mt_engine
                WHERE mt_jobs.id_project = p.id AND mt_engines.class_load IN (' . implode(', ', $placeholders) . ')
            ) ';
        }

        $query = "
        SELECT p.id, id_tms, id_mt_engine, tm_keys, p.pretranslate_100, GROUP_CONCAT( DISTINCT j.id ) AS jid_list, j.only_private_tm, p.id_customer, p.create_date
            FROM projects p
            INNER JOIN jobs j ON j.id_project=p.id
            WHERE status_analysis = :project_status AND instance_id = :instance_id $and_NotMtProject
            GROUP BY p.id
        ORDER BY id LIMIT 1";

        $db = $this->db();
        // Needed to address the query to the master database if exists
        $results = $db->transaction(function () use ($db, $query, $bindParams) {
            $stmt = $db->getConnection()->prepare($query);
            $stmt->execute($bindParams);

            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        });

        // The previous batch is finished: none of its tokens is needed any more.
        $this->processingLockTokens = [];

        foreach ($results as $position => $project) {
            $pid = (int)$project['id'];
            $token = $this->_processingLock()->acquire(self::PROCESSING_LOCK_KEY_PREFIX . $pid, self::PROCESSING_LOCK_TTL_SECONDS);
            if ($token === null) {
                unset($results[$position]);
            } else {
                $this->processingLockTokens[$pid] = $token;

                try {
                    $this->_updateProject($pid, ProjectStatus::STATUS_BUSY);
                } catch (Throwable $e) {
                    // The BUSY write failed: release the processing lock AND drop the project
                    // from this batch. Leaving it in $results would hand main() a project that is
                    // still STATUS_NEW and no longer lock-protected — this process would analyze
                    // it lockless while another daemon could re-pick it (double analysis / TM
                    // counter pollution). Catch Throwable, not just Exception: a TypeError/Error
                    // from the DAO path must still release the lock, never strand it for the 24h TTL.
                    $this->logger->debug("*** Project {$project['id']}: BUSY update failed ({$e->getMessage()}). Releasing lock, skipping this cycle.");
                    $this->_releaseProcessingLock($pid);
                    unset($results[$position]);
                }
            }
        }

        return $results;
    }

}
