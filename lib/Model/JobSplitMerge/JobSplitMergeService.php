<?php

namespace Model\JobSplitMerge;

use ArrayObject;
use DomainException;
use Exception;
use InvalidArgumentException;
use PDOException;
use Psr\Log\InvalidArgumentException as LogInvalidArgumentException;
use TypeError;
use Model\Analysis\AnalysisDao;
use Model\Concerns\LogsMessages;
use Model\DataAccess\IDatabase;
use Model\FeaturesBase\FeatureSet;
use Model\FeaturesBase\Hook\Event\Run\PostJobMergedEvent;
use Model\FeaturesBase\Hook\Event\Run\PostJobSplittedEvent;
use Model\Jobs\JobCredentialCacheInvalidator;
use Model\Jobs\JobDao;
use Model\Jobs\JobStruct;
use Model\Jobs\JobsMetadataMarshaller;
use Model\Jobs\MetadataDao;
use Model\LQA\ChunkReviewDao;
use Model\Projects\MetadataDao as ProjectsMetadataDao;
use Model\Projects\ProjectDao;
use Model\Translations\WarningDao;
use Model\Projects\ProjectsMetadataMarshaller;
use Model\Projects\ProjectStruct;
use Model\Translators\JobsTranslatorsDao;
use Model\Translators\TranslatorsModel;
use Model\Users\UserDao;
use Model\Users\UserStruct;
use Model\WordCount\CounterModel;
use ReflectionException;
use RuntimeException;
use Throwable;
use Utils\ActiveMQ\WorkerClient;
use Utils\AsyncTasks\Workers\JobsWorker;
use Utils\Logger\MatecatLogger;
use Utils\Registry\AppConfig;
use Utils\Session\SessionStore;
use Utils\Shop\Cart;
use Utils\TmKeyManagement\TmKeyManager;
use Utils\Tools\Utils;
use Utils\ActiveMQ\JobRoomRevoker;

/**
 * Encapsulates job split and merge logic that was previously embedded in
 * {@see ProjectManager}.
 *
 * This class is responsible for:
 *  - Computing split data (chunk boundaries, word counts)
 *  - Applying a split (cloning job rows for each chunk)
 *  - Merging all chunks back into a single job
 *
 * All mutations are performed on the {@see SplitMergeProjectData} DTO passed
 * to the public methods. FeatureSet hooks receive the SplitMergeProjectData
 * directly.
 */
class JobSplitMergeService
{
    use LogsMessages;

    private IDatabase $dbHandler;
    private FeatureSet $features;

    private ?SessionStore $session;

    public function __construct(
        IDatabase $dbHandler,
        FeatureSet $features,
        MatecatLogger $logger,
        ?SessionStore $session,
    ) {
        $this->dbHandler = $dbHandler;
        $this->features = $features;
        $this->logger = $logger;
        $this->session = $session;
    }

    // ── Factory methods (overridable in tests) ──────────────────────

    /**
     * Create a new JobDao instance.
     */
    protected function createJobDao(): JobDao
    {
        return new JobDao($this->dbHandler);
    }

    protected function createJobMetadataDao(): MetadataDao
    {
        // init JobsMetadataDao
        return new MetadataDao($this->dbHandler);
    }

    /**
     * Wrapper around the static JobDao::getByIdAndPassword() — overridable in tests.
     * @throws Exception
     * @throws ReflectionException
     */
    protected function getJobByIdAndPassword(int $id, string $password): ?JobStruct
    {
        return (new JobDao($this->dbHandler))->getByIdAndPassword($id, $password);
    }

    /**
     * The cached outsource quote, which splitting or merging a job invalidates.
     *
     * Overridable in tests. These invalidations became effective again only once the UI's routes were
     * served by the stateful Controller\API\App\SplitJobController: with no session open the cart loaded
     * an empty array, cleared it and persisted nothing, so a split left the user's cached quote stale.
     * See Controller\API\V2\SplitJobController's class docblock for the history.
     */
    protected function getCart(): ?Cart
    {
        // Null when the caller has no session: the v2/v3 api-key routes have no per-browser cart, so
        // there is nothing to invalidate. Returning null rather than constructing a Cart over a
        // refusing store keeps that an explicit skip instead of an exception on a working endpoint.
        return $this->session === null
            ? null
            : new Cart('outsource_to_external_cache', $this->session);
    }

    /**
     * @throws PDOException
     * @throws ReflectionException
     */
    protected function destroyAnalysisCacheByProjectId(int $projectId): void
    {
        (new AnalysisDao($this->dbHandler))->destroyCacheProjectStatsVolumeAnalysis($projectId);
    }

    protected function createWarningDao(): WarningDao
    {
        return new WarningDao($this->dbHandler);
    }

    /**
     * Wrapper around static TmKeyManager call — overridable in tests.
     * @param array<int, string> $tmKeys
     * @return array<int, mixed> $tmKeys
     * @throws Exception
     */
    protected function getOwnerKeys(array $tmKeys): array
    {
        return TmKeyManager::getOwnerKeys(array_values($tmKeys));
    }

    /**
     * Wrapper around static JobDao::updateForMerge() — overridable in tests.
     * @throws Exception
     * @throws TypeError propagated from the password rotation, which carries the job metadata over
     */
    protected function updateForMerge(JobStruct $job, string $newPassword): void
    {
        (new JobDao($this->dbHandler))->updateForMerge($job, $newPassword);
    }

    /**
     * Wrapper around the job credential cache sweep — overridable in tests.
     *
     * @throws Exception
     * @throws PDOException
     * @throws ReflectionException
     * @throws TypeError
     */
    protected function sweepCredentialCaches(JobStruct $chunk, string $oldPassword, string $newPassword): void
    {
        (new JobCredentialCacheInvalidator(
            new JobDao($this->dbHandler),
            new ChunkReviewDao($this->dbHandler),
            new ProjectDao($this->dbHandler),
            new MetadataDao($this->dbHandler),
            JobRoomRevoker::onSocketQueue()
        ))->sweepAfterJobPasswordRotation($chunk, $oldPassword, $newPassword);
    }

    /**
     * Create a new CounterModel instance — overridable in tests.
     */
    protected function createCounterModel(): CounterModel
    {
        return new CounterModel($this->dbHandler);
    }

    /**
     * Create a new ProjectDao instance — overridable in tests.
     */
    protected function createProjectDao(): ProjectDao
    {
        return new ProjectDao($this->dbHandler);
    }

    /**
     * Create a new ProjectsMetadataDao instance — overridable in tests.
     */
    protected function createProjectsMetadataDao(): ProjectsMetadataDao
    {
        return new ProjectsMetadataDao($this->dbHandler);
    }

    /**
     * Create a new TranslatorsModel instance — overridable in tests.
     *
     * @throws TypeError
     * @throws Exception
     */
    protected function createTranslatorsModel(JobStruct $job): TranslatorsModel
    {
        return new TranslatorsModel($job, $this->dbHandler);
    }

    /**
     * Create a new UserDao instance — overridable in tests.
     */
    protected function createUserDao(): UserDao
    {
        return new UserDao($this->dbHandler);
    }

    /**
     * Generate a random string — overridable in tests for deterministic passwords.
     */
    protected function generateRandomString(): string
    {
        return Utils::randomString();
    }

    /**
     * Enqueue a worker job — overridable in tests.
     * @param array<string, mixed> $data
     * @throws DomainException
     * @throws InvalidArgumentException
     */
    protected function enqueueWorker(string $queue, string $workerClass, array $data): void
    {
        WorkerClient::enqueue($queue, $workerClass, $data, ['persistent' => WorkerClient::$_HANDLER->persistent]);
    }

    /**
     * Retrieve the ProjectStruct for a given job — used for cache invalidation.
     *
     * Wraps JobStruct::getProject() so tests can override without DB access.
     *
     * @throws ReflectionException
     */
    protected function getProjectForCacheInvalidation(JobStruct $job): ProjectStruct
    {
        return $job->getProject(new ProjectDao($this->dbHandler), 60 * 10);
    }

    // ── Public API ──────────────────────────────────────────────────

    /**
     * Compute split data: chunk boundaries and word counts.
     *
     * Analyze the job segments and decide how to distribute them across
     * $num_split chunks, either evenly or according to the caller-specified
     * $requestedWordsPerSplit distribution.
     *
     * @param int $num_split Number of chunks (minimum 2)
     * @param array<int, float|int> $requestedWordsPerSplit Optional per-chunk word targets
     * @param string $count_type Which word-count column to use
     *
     * @return ArrayObject<string, mixed> The split result (also stored in $data->splitResult)
     *
     * @throws Exception
     */
    public function getSplitData(
        SplitMergeProjectData $data,
        int $num_split = 2,
        array $requestedWordsPerSplit = [],
        string $count_type = ProjectsMetadataMarshaller::SPLIT_EQUIVALENT_WORD_TYPE->value
    ): ArrayObject {
        if ($num_split < 2) {
            throw new Exception('Minimum chunk number for split is 2.', -2);
        }

        if (!empty($requestedWordsPerSplit) && count($requestedWordsPerSplit) != $num_split) {
            throw new Exception("Requested words per chunk and number of chunks not consistent.", -3);
        }

        if (!empty($requestedWordsPerSplit) && !AppConfig::$VOLUME_ANALYSIS_ENABLED) {
            throw new Exception("Requested words per chunk available only for Matecat PRO version", -4);
        }

        $rows = $this->createJobDao()->getSplitData((int)$data->jobToSplit, (string)$data->jobToSplitPass);

        if (empty($rows)) {
            throw new Exception('No segments found for job ' . $data->jobToSplit, -5);
        }

        $row_totals = array_pop($rows); //get the last row (ROLLUP)
        unset($row_totals['id']);

        if (empty($row_totals['job_first_segment']) || empty($row_totals['job_last_segment'])) {
            throw new Exception('Wrong job id or password. Job segment range not found.', -6);
        }

        $total_words = $row_totals[$count_type];

        // if the requested $count_type is empty (for example, equivalent raw count = 0),
        // switch to the other one
        if ($total_words < $num_split) {
            $new_count_type = ($count_type === ProjectsMetadataMarshaller::SPLIT_EQUIVALENT_WORD_TYPE->value) ? ProjectsMetadataMarshaller::SPLIT_RAW_WORD_TYPE->value : ProjectsMetadataMarshaller::SPLIT_EQUIVALENT_WORD_TYPE->value;
            $total_words = $row_totals[$new_count_type];
            $count_type = $new_count_type;
        }

        // if the total number of words is < the number of chunks, throw an exception
        if ($total_words < $num_split) {
            throw new Exception('The number of words is insufficient for the requested amount of chunks.', -6);
        }

        if (empty($requestedWordsPerSplit)) {
            /*
             * Simple Split with a pretty equivalent number of words per chunk
             */
            $words_per_job = array_fill(0, $num_split, round($total_words / $num_split));
        } else {
            /*
             * User defined words per chunk, needs some checks and control structures
             */
            $words_per_job = $requestedWordsPerSplit;
        }

        $counter = [];
        $chunk = 0;

        $reverse_count = ['standard_word_count' => 0, 'eq_word_count' => 0, 'raw_word_count' => 0];

        foreach ($rows as $row) {
            if (!array_key_exists($chunk, $counter)) {
                $counter[$chunk] = [
                    'standard_word_count' => 0,
                    'eq_word_count' => 0,
                    'raw_word_count' => 0,
                    'segment_start' => $row['id'],
                    'segment_end' => 0,
                    'last_opened_segment' => 0,
                ];
            }

            $counter[$chunk]['standard_word_count'] += $row['standard_word_count'];
            $counter[$chunk]['eq_word_count'] += $row['eq_word_count'];
            $counter[$chunk]['raw_word_count'] += $row['raw_word_count'];
            $counter[$chunk]['segment_end'] = $row['id'];

            //if the last_opened segment is not set and if that segment can be shown in cattool
            //set that segment as the default last visited
            ($counter[$chunk]['last_opened_segment'] == 0 && $row['show_in_cattool'] == 1 ? $counter[$chunk]['last_opened_segment'] = $row['id'] : null);

            //check for wanted words per job.
            //create a chunk when we reach the requested number of words,
            //and we are below the requested number of splits.
            //in this manner, we add to the last chunk all rests
            if ($counter[$chunk][$count_type] >= $words_per_job[$chunk] && $chunk < $num_split - 1 /* chunk is zero-based */) {
                $counter[$chunk]['standard_word_count'] = (int)$counter[$chunk]['standard_word_count'];
                $counter[$chunk]['eq_word_count'] = (int)$counter[$chunk]['eq_word_count'];
                $counter[$chunk]['raw_word_count'] = (int)$counter[$chunk]['raw_word_count'];

                $reverse_count['standard_word_count'] += (int)$counter[$chunk]['standard_word_count'];
                $reverse_count['eq_word_count'] += (int)$counter[$chunk]['eq_word_count'];
                $reverse_count['raw_word_count'] += (int)$counter[$chunk]['raw_word_count'];

                $chunk++;
            }
        }

        if ($total_words > $reverse_count[$count_type]) {
            if (!empty($counter[$chunk])) {
                $counter[$chunk]['standard_word_count'] = round($row_totals['standard_word_count'] - $reverse_count['standard_word_count']);
                $counter[$chunk]['eq_word_count'] = round($row_totals['eq_word_count'] - $reverse_count['eq_word_count']);
                $counter[$chunk]['raw_word_count'] = round($row_totals['raw_word_count'] - $reverse_count['raw_word_count']);
            } else {
                $counter[$chunk - 1]['standard_word_count'] += round($row_totals['standard_word_count'] - $reverse_count['standard_word_count']);
                $counter[$chunk - 1]['eq_word_count'] = ($counter[$chunk - 1]['eq_word_count'] ?? 0) + round(($row_totals['eq_word_count'] ?? 0) - $reverse_count['eq_word_count']);
                $counter[$chunk - 1]['raw_word_count'] = ($counter[$chunk - 1]['raw_word_count'] ?? 0) + round(($row_totals['raw_word_count'] ?? 0) - $reverse_count['raw_word_count']);
            }
        }

        if (count($counter) < 2) {
            throw new Exception('The requested number of words for the first chunk is too large. I cannot create 2 chunks.', -7);
        }

        $chunk = $this->getJobByIdAndPassword((int)$data->jobToSplit, (string)$data->jobToSplitPass);
        if ($chunk === null) {
            throw new Exception('Job not found for id ' . $data->jobToSplit, -5);
        }
        $row_totals['standard_analysis_count'] = $chunk->standard_analysis_wc;

        $result = array_merge($row_totals->getArrayCopy(), ['chunks' => $counter]);

        $data->splitResult = new ArrayObject($result);

        return $data->splitResult;
    }

    /**
     * Apply a new structure of the job: empty the cart, then split inside a transaction scope.
     *
     * The cart is emptied first and stays outside the scope: it lives in the session, not in the
     * database, so a rollback would not put it back and there is nothing to gain by holding it open.
     *
     * @param UserStruct $actingUser The user performing the split, and the one re-inviting its translator
     *
     * @throws Exception
     * @throws TypeError
     * @throws Throwable the split runs inside a transaction scope, which aborts the transaction on
     *                   any throw and re-throws the original, whatever its type
     */
    public function applySplit(SplitMergeProjectData $data, UserStruct $actingUser): void
    {
        $this->getCart()?->emptyCart();

        $chunks = $this->dbHandler->transaction(
            fn(): array => $this->splitJob($data, $actingUser)
        );

        // Queued once the split has committed. From inside the scope the broker round trip kept the
        // transaction, and the job rows it locks, open for as long as it took; and a worker quick
        // enough to take the frame before the commit recounted the job the split was replacing.
        $this->enqueuePeeRecount($chunks);
    }

    /**
     * Do the split based on previous getSplitData analysis.
     * It clones the original job in the right number of chunks and fills these rows with:
     * first/last segments of every chunk, last opened segment as the first segment of the new job,
     * and the timestamp of creation.
     *
     * @param UserStruct $actingUser The user performing the split, and the one re-inviting its translator
     *
     * @return list<JobStruct> the chunks written, for the PEE recount applySplit() queues after the commit
     *
     * @throws Exception
     * @throws TypeError
     */
    public function splitJob(SplitMergeProjectData $data, UserStruct $actingUser): array
    {
        // init JobDao
        $jobDao = $this->createJobDao();

        // job to split
        $jobToSplit = $this->getJobByIdAndPassword((int)$data->jobToSplit, (string)$data->jobToSplitPass);
        if ($jobToSplit === null) {
            throw new Exception('Job not found for id ' . $data->jobToSplit, -8);
        }

        // Read before the chunks are written, because the association is keyed by the password the
        // job still has. Whether to act on it is decided after, once the first chunk's password is
        // known.
        $translatorModel = $this->createTranslatorsModel($jobToSplit);
        $jTranslatorStruct = $translatorModel->getTranslator(0); // no cache

        if ($data->splitResult === null) {
            throw new Exception('Split result not available. Call getSplitData() first.', -8);
        }

        $chunks = $data->splitResult['chunks'];

        // update the first chunk of the job to split
        $jobDao->updateStdWcAndTotalWc((int)$jobToSplit->id, (string)$jobToSplit->password, $chunks[0]['standard_word_count'], $chunks[0]['raw_word_count']);

        $jobsMetadataDao = $this->createJobMetadataDao();

        // Read once, before the loop. job_metadata is keyed by (id_job, password, key), so a chunk
        // that gets a fresh password gets an empty address: whatever is not copied onto it is gone.
        // The read binds the password of the job being split, which leaves out the rows under the
        // empty password: the retired ModernMT engine wrote its MT context there, shared by every chunk.
        $sourceMetadata = $this->inheritableMetadata(
            $jobToSplit->id ?? throw new RuntimeException('Missing job id'),
            $jobsMetadataDao->getRawMapByJobIdAndPassword(
                $jobToSplit->id,
                $jobToSplit->password ?? throw new RuntimeException('Missing job password')
            )
        );

        $newJobList = [];

        // create the other chunks of the job to split
        foreach ($chunks as $contents) {
            $newJob = clone $jobToSplit;

            //IF THIS IS NOT the original job, UPDATE relevant fields
            if ($contents['segment_start'] != $data->splitResult['job_first_segment']) {
                //next insert
                $newJob['password'] = $this->generateRandomString();
                $newJob['create_date'] = date('Y-m-d H:i:s');
                $newJob['avg_post_editing_effort'] = 0;
                $newJob['total_time_to_edit'] = 0;
            }

            $newJob['last_opened_segment'] = $contents['last_opened_segment'];
            $newJob['job_first_segment'] = $contents['segment_start'];
            $newJob['job_last_segment'] = $contents['segment_end'];
            $newJob['standard_analysis_wc'] = $contents['standard_word_count'];
            $newJob['total_raw_wc'] = $contents['raw_word_count'];

            $stmt = $jobDao->getSplitJobPreparedStatement($newJob);
            $stmt->execute();

            $wCountManager = $this->createCounterModel();
            $wCountManager->initializeJobWordCount((int)$newJob->id, (string)$newJob->password);

            if ($this->dbHandler->rowCount() == 0) {
                $msg = "Failed to split job into " . count($data->splitResult['chunks']) . " chunks\n";
                $msg .= "Tried to perform SQL: \n" . print_r($stmt->queryString, true) . " \n\n";
                $msg .= "Failed Statement is: \n" . print_r($newJob, true) . "\n";
                $this->log($msg);
                throw new Exception('Failed to insert job chunk, project damaged.', -8);
            }

            $newJobList[] = $newJob;

            // Every valid key the job carries goes to the chunk, not a chosen few: they are all
            // configuration of the same piece of work, and a chunk that answers with the default for
            // one of them is a silent behaviour change — dialect_strict and public_tm_penalty reach
            // MyMemory, tm_prioritization orders the suggestions, mandatory_issues gates delivery.
            //
            // The chunk that kept the password of the job being split is skipped: its rows are
            // already at that address, and the copy would be a self-upsert.
            if ($newJob->password !== $jobToSplit->password) {
                $jobsMetadataDao->bulkSet(
                    $newJob->id ?? throw new RuntimeException('Missing new job id'),
                    $newJob->password ?? throw new RuntimeException('Missing new job password'),
                    $sourceMetadata
                );
            }

            $stmt->closeCursor();
            unset($stmt);

            //add here the job id to list
            $data->jobList->append((int)$data->jobToSplit);
            //add here passwords to list
            $data->jobPass->append($newJob['password']);

            $data->jobSegments->offsetSet($data->jobToSplit . "-" . $newJob['password'], new ArrayObject([
                $contents['segment_start'],
                $contents['segment_end']
            ]));
        }

        // Tell the job's translator only if the split moved the link they hold.
        //
        // It usually does not: the first chunk keeps the original id and password — only the chunks
        // after it get a fresh one, at the `segment_start != job_first_segment` test above — so a
        // translator carries on working, on a smaller piece, and the remaining chunks are free to be
        // given to somebody else. Telling them then would be noise, and rotating their password to
        // do it would break a link that works.
        //
        // When the first chunk's password does move, the opposite is true: their link stops
        // resolving and nothing else would say so. The new password is what gets sent — the previous
        // shape of this block generated a third, unrelated one — and passing it to
        // TranslatorsModel::update() is what reaches its "split" mail.
        //
        // Withdrawing a translator's access stays the project manager's explicit act, through a
        // password change; it is not a silent consequence of reorganising the work.
        $firstChunk = $newJobList[0] ?? null;
        if (!empty($jTranslatorStruct) && $firstChunk !== null && $firstChunk->password !== $jobToSplit->password) {
            $translatorModel
                ->setUserInvite($actingUser)
                ->setDeliveryDate($jTranslatorStruct->delivery_date)
                ->setJobOwnerTimezone($jTranslatorStruct->job_owner_timezone)
                ->setEmail($jTranslatorStruct->email)
                ->setNewJobPassword((string)$firstChunk->password);

            $translatorModel->update();
        }

        $this->createJobDao()->destroyCacheByProjectId($data->idProject);

        $projectStruct = $this->getProjectForCacheInvalidation($jobToSplit);
        $this->createProjectDao()->destroyCache($projectStruct->id ?? throw new RuntimeException('Missing project id'), $projectStruct->password);
        $this->destroyAnalysisCacheByProjectId($data->idProject);
        // Split and merge move segments between chunks without touching segment_translations, so the
        // cached warnings of a chunk would keep listing segments it no longer owns.
        $this->createWarningDao()->destroyCachesByJobId((int)$jobToSplit->id);

        $this->getCart()?->deleteCart();

        $this->features->dispatch(new PostJobSplittedEvent($data, $actingUser));

        return $newJobList;
    }

    /**
     * Async worker to re-count avg-PEE and total-TTE for the chunks of a split job.
     *
     * A chunk that could not be queued is logged and skipped: the split has already committed.
     *
     * @param list<JobStruct> $chunks
     *
     * @throws Exception only from the logger, for a log level it does not know
     */
    private function enqueuePeeRecount(array $chunks): void
    {
        foreach ($chunks as $job) {
            try {
                $this->enqueueWorker('JOBS', JobsWorker::class, $job->getArrayCopy());
            } catch (Exception $e) {
                # Handle the error, logging, ...
                $output = "**** Job Split PEE recount request failed. AMQ Connection Error. ****\n\t";
                $output .= "{$e->getMessage()}";
                $output .= var_export($job, true);
                $this->log($output, $e);
            }
        }
    }

    /**
     * The part of a job's stored metadata its chunks inherit.
     *
     * What the chunks get is what the marshaller vouches for, not whatever the table holds: a key it
     * does not know or a value that would not pass the write path today stays on the job being split
     * instead of being multiplied across every chunk. The keys left behind are logged by name only.
     *
     * @param array<string, string> $storedMetadata
     *
     * @return array<string, string>
     * @throws LogInvalidArgumentException
     */
    private function inheritableMetadata(int $idJob, array $storedMetadata): array
    {
        $inheritable = JobsMetadataMarshaller::sanitizeRawMap($storedMetadata);

        $droppedKeys = array_keys(array_diff_key($storedMetadata, $inheritable));
        if (!empty($droppedKeys)) {
            $this->log("Job split: metadata not copied to the chunks of job $idJob, not valid job metadata: " . implode(', ', $droppedKeys));
        }

        return $inheritable;
    }

    /**
     * Merge all job chunks back into a single job.
     *
     * @param JobStruct[] $jobStructs
     *
     * @throws Exception
     * @throws TypeError
     * @throws Throwable the merge runs inside a transaction scope, which aborts the transaction on
     *                   any throw and re-throws the original, whatever its type
     */
    public function mergeALL(SplitMergeProjectData $data, array $jobStructs, UserStruct $actingUser): void
    {
        $jobsMetadataDao = $this->createJobMetadataDao();

        //get the min and
        $first_job = reset($jobStructs);
        if ($first_job === false) {
            throw new Exception('No job chunks to merge.', -9);
        }

        //the max segment from the job list
        $last_job = end($jobStructs);
        if ($last_job === false) {
            throw new Exception('No job chunks to merge.', -9);
        }
        $job_last_segment = $last_job['job_last_segment'];

        //change values of the first job
        $first_job['job_last_segment'] = $job_last_segment;

        //get the min and
        $total_raw_wc = 0;
        $standard_word_count = 0;

        //merge TM keys: preserve only owner's keys
        $tm_keys = [];
        foreach ($jobStructs as $chunk_info) {
            $tm_keys[] = $chunk_info['tm_keys'];
            $total_raw_wc = $total_raw_wc + $chunk_info['total_raw_wc'];
            $standard_word_count = $standard_word_count + $chunk_info['standard_analysis_wc'];
        }

        try {
            $owner_tm_keys = $this->getOwnerKeys($tm_keys);

            foreach ($owner_tm_keys as $i => $owner_key) {
                $owner_key->complete_format = true;
                $owner_tm_keys[$i] = $owner_key->toArray();
            }

            $first_job['tm_keys'] = json_encode($owner_tm_keys);
        } catch (Exception $e) {
            $this->log(__METHOD__ . " -> Merge Jobs error - TM key problem", $e);
        }

        $totalAvgPee = 0;
        $totalTimeToEdit = 0;

        // The merge revokes credentials: deleteChunk() drops the row of every chunk but the first,
        // and the first one's password is rotated when it had a translator. Read them before the write,
        // the structs are the ones it mutates.
        $mergedPasswords = [];

        foreach ($jobStructs as $_jStruct) {
            $totalAvgPee += $_jStruct->avg_post_editing_effort;
            $totalTimeToEdit += $_jStruct->total_time_to_edit;
            $mergedPasswords[] = (string)$_jStruct->password;
        }

        $first_job['avg_post_editing_effort'] = $totalAvgPee;
        $first_job['total_time_to_edit'] = $totalTimeToEdit;

        $this->dbHandler->transaction(function () use ($data, $jobStructs, $actingUser, $first_job, $jobsMetadataDao, $mergedPasswords, $standard_word_count, $total_raw_wc): void {
            // The loop below deletes the row of every chunk but the first. Their metadata is
            // keyed by the password that row carries, so it would outlive them as rows nothing can
            // reach — every key, not the three this used to name. Inside the scope, because a merge
            // that fails after this point must not leave the settings already deleted.
            foreach ($jobStructs as $i => $_jStruct) {
                if ($i > 0) {
                    $jobsMetadataDao->deleteByJobIdAndPassword(
                        $_jStruct->id ?? throw new RuntimeException('Missing job id'),
                        $_jStruct->password ?? throw new RuntimeException('Missing job password')
                    );
                }
            }

            // The first chunk keeps its own rows, and JobDao::changePassword() carries them over when
            // the rotation below renames the credential they are keyed by.
            if ($first_job->getTranslator(new JobsTranslatorsDao($this->dbHandler))) {
                //Update the password in the struct and in the database for the first job
                $this->updateForMerge($first_job, $this->generateRandomString());
                $this->getCart()?->emptyCart();
            } else {
                $this->updateForMerge($first_job, '');
            }

            $jobDao = $this->createJobDao();

            // Every chunk but the first, each by its own credential. They were read holding the job, so
            // one that is gone means the merge works on rows that changed under it: refuse it whole.
            foreach ($jobStructs as $i => $_jStruct) {
                if ($i > 0 && $jobDao->deleteChunk($_jStruct) === 0) {
                    throw new RuntimeException('A chunk of job ' . $_jStruct->id . ' is gone: merge aborted');
                }
            }

            $wCountManager = $this->createCounterModel();
            $wCountManager->initializeJobWordCount((int)$first_job['id'], (string)$first_job['password']);

            $chunk = new JobStruct($first_job->toArray());

            // Every password the merge revoked keeps resolving out of the cache until its entry expires,
            // and the surviving one now answers with the pre-merge row. The sweep reads the database, so
            // it has to run once the merge is committed: while the transaction is open another connection
            // could still read the old rows and cache them again behind an eviction. Registered from
            // inside the scope it is queued and runs right after the commit; registered outside it would
            // find no open transaction and run inline, which would silently discard `critical`. It is
            // critical because a revoked job credential still answering out of the cache is a security
            // problem, not the stale read an ordinary eviction failure leaves behind. The sweep covers
            // the project data and the project's job list too, which publish the passwords in their value.
            // Registered before the PostJobMergedEvent dispatch, so it drains after the merge's own
            // evictions but ahead of the hooks' deferred work (a render and a broker publish per chunk
            // review), which would otherwise delay the sweep, or skip it altogether when that work dies of
            // a fatal error the drain cannot catch, such as the memory or time limit.
            foreach ($mergedPasswords as $mergedPassword) {
                $this->dbHandler->onCommit(
                    fn() => $this->sweepCredentialCaches($chunk, $mergedPassword, (string)$chunk->password),
                    critical: true
                );
            }

            $this->features->dispatch(new PostJobMergedEvent($data, $chunk, $actingUser));

            $jobDao->updateStdWcAndTotalWc((int)$first_job['id'], (string)$first_job['password'], $standard_word_count, $total_raw_wc);

            // These stay inside the scope so the DAOs' own deferral applies to them. Outside it they
            // would fire the moment they are called, which is right while the merge owns the outermost
            // transaction and wrong the first time it runs nested inside a larger one.
            $projectStruct = $this->getProjectForCacheInvalidation($jobStructs[0]);
            $this->createProjectDao()->destroyCache($projectStruct->id ?? throw new RuntimeException('Missing project id'), $projectStruct->password);
            $this->destroyAnalysisCacheByProjectId($data->idProject);
            $this->createWarningDao()->destroyCachesByJobId((int)$jobStructs[0]->id);
        });
    }
}
