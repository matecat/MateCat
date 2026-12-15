<?php

namespace Controller\API\App;

use Controller\Abstracts\AbstractStatefulKleinController;
use Controller\API\Commons\Exceptions\AuthenticationError;
use Controller\API\Commons\Validators\ChunkPasswordValidator;
use Controller\API\Commons\Validators\LoginValidator;
use Controller\Traits\PublishesSocketNotificationsTrait;
use DivisionByZeroError;
use DomainException;
use Exception;
use InvalidArgumentException;
use LogicException;
use Matecat\ICU\MessagePatternComparator;
use Matecat\ICU\MessagePatternValidator;
use Matecat\SubFiltering\Filters\CtrlCharsPlaceHoldToAscii;
use Matecat\SubFiltering\MateCatFilter;
use Model\Analysis\Constants\InternalMatchesConstants;
use Model\DataAccess\ShapelessConcreteStruct;
use Model\EditLog\EditLogSegmentStruct;
use Model\Exceptions\NotFoundException;
use Model\Exceptions\ValidationError;
use Model\FeaturesBase\Hook\Event\Filter\FilterContributionStructOnMTSetEvent;
use Model\FeaturesBase\Hook\Event\Filter\FilterContributionStructOnSetTranslationEvent;
use Model\FeaturesBase\Hook\Event\Filter\RewriteContributionContextsEvent;
use Model\FeaturesBase\Hook\Event\Run\PostAddSegmentTranslationEvent;
use Model\FeaturesBase\Hook\Event\Run\SetTranslationCommittedEvent;
use Model\Files\FilesPartsDao;
use Model\Jobs\JobDao;
use Model\Jobs\JobSettingsResolver;
use Model\Jobs\JobsMetadataMarshaller;
use Model\Jobs\JobStruct;
use Model\Jobs\MetadataDao as JobsMetadataDao;use Model\Projects\MetadataDao as ProjectMetadataDao;
use Model\Projects\ProjectDao;
use Model\Projects\ProjectsMetadataMarshaller;
use Model\Projects\ProjectStruct;
use Model\Propagation\PropagationResult;
use Model\Segments\SegmentDao;
use Model\Segments\SegmentDisabledService;
use Model\Segments\SegmentMetadataDao;
use Model\Segments\SegmentMetadataMarshaller;
use Model\Segments\SegmentOriginalDataDao;
use Model\Segments\SegmentStruct;
use Model\Translations\SegmentTranslationDao;
use Model\Translations\SegmentTranslationStruct;
use Model\TranslationsSplit\SegmentSplitStruct;
use Model\TranslationsSplit\SplitDAO;
use Model\WordCount\WordCountStruct;
use PDOException;use Plugins\Features\TranslationVersions;
use Plugins\Features\TranslationVersions\StoreTranslationEventParams;
use Plugins\Features\TranslationVersions\VersionHandlerInterface;
use ReflectionException;
use RuntimeException;
use Throwable;
use TypeError;
use Utils\ActiveMQ\DatabaseClock;
use Utils\ActiveMQ\NotificationContext;
use Utils\ActiveMQ\SegmentsUpdatedMessage;
use Utils\ActiveMQ\WorkerClient;
use Utils\AsyncTasks\Workers\PropagationWorker;
use Utils\Constants\EngineConstants;
use Utils\Constants\JobStatus;
use Utils\Constants\ProjectStatus;
use Utils\Constants\SourcePages;
use Utils\Constants\TranslationStatus;
use Utils\Contribution\Set;
use Utils\Contribution\SetContributionRequest;
use Utils\LQA\ICUSourceSegmentDetector;
use Utils\LQA\QA;
use Utils\Redis\RedisHandler;
use Utils\Registry\AppConfig;
use Utils\TaskRunner\Exceptions\EndQueueException;
use Utils\TaskRunner\Exceptions\ReQueueException;
use Utils\Tools\CatUtils;
use Utils\Tools\Utils;

class SetTranslationController extends AbstractStatefulKleinController
{
    use PublishesSocketNotificationsTrait;

    /**
     * Whether the stored source of this segment is valid ICU. Decided in validateTheRequest()
     * and read by setSubFilteringBehavior() and setQaChecks(), which run later in the same
     * request: the handler set the segment is converted with and the QA check that grades the
     * translation have to agree on it.
     */
    private bool $segmentContainsIcu = false;

    /** The source-side pattern the QA comparator is built against, kept for the same reason. */
    private ?MessagePatternValidator $icuSourceValidator = null;

    /**
     * @var array{
     *  id_job: string,
     *  password: string,
     *  id_segment: string,
     *  time_to_edit: int|string,
     *  id_translator: string,
     *  translation: string,
     *  segment: ?SegmentStruct,
     *  segmentString: string,
     *  version: string|null,
     *  chosen_suggestion_index: int|string|null,
     *  suggestion_array: string|null,
     *  splitStatuses: string|null,
     *  context_before: string,
     *  context_after: string,
     *  id_before: string|null,
     *  id_after: string|null,
     *  sourcePage: int,
     *  guess_tag_used: bool|null,
     *  characters_counter: string|null,
     *  propagate: bool|null,
     *  client_target_version: int|string,
     *  status: string,
     *  split_statuses: array<int, string>,
     *  chunk: JobStruct,
     *  project: ProjectStruct,
     *  id_project: int,
     *  segment_contains_icu: bool,
     *  split_num: string|null,
     *  split_chunk_lengths: array<mixed>|null
     * }
     */
    protected array $data;

    protected ?string $password = null;

    protected int $id_job = 0;

    /**
     * @var JobStruct
     */
    protected JobStruct $chunk;

    /**
     * @var SegmentStruct|null
     */
    protected ?SegmentStruct $segment = null;  // this comes from DAO

    /**
     * @var MateCatFilter
     */
    protected MateCatFilter $filter;

    /**
     * @var ?VersionHandlerInterface
     */
    protected ?VersionHandlerInterface $VersionsHandler = null;

    /** When the save was written, read under its row lock (readSavedAsOf()); returned as `as_of`. */
    private ?string $savedAsOf = null;

    protected function registerValidators(): void
    {
        $this->appendValidator(new LoginValidator($this));

        // Resolve the job and its revision phase from the presented credential (password), not from a
        // client-declared revision_number or a spoofable Referer. ChunkPasswordValidator stamps
        // source_page onto the chunk from whichever password (translate or review) matched.
        $chunkValidator = new ChunkPasswordValidator($this);
        $chunkValidator->onSuccess(function () use ($chunkValidator) {
            $this->chunk = $chunkValidator->getChunk();
        });
        $this->appendValidator($chunkValidator);
    }

    /**
     * The revision phase is derived from the credential-resolved source_page stamped on the chunk
     * (see registerValidators), never from the request Referer.
     */
    private function isRevision(): bool
    {
        return ($this->data['sourcePage'] ?? SourcePages::SOURCE_PAGE_TRANSLATE) !== SourcePages::SOURCE_PAGE_TRANSLATE;
    }

    /**
     * @throws AuthenticationError
     * @throws EndQueueException
     * @throws NotFoundException
     * @throws ReQueueException
     * @throws ReflectionException
     * @throws ValidationError
     * @throws Exception
     * @throws PDOException
     * @throws RuntimeException
     * @throws TypeError
     * @throws DivisionByZeroError
     * @throws Throwable the write runs inside a transaction scope, which aborts the transaction
     *                   on any throw and re-throws the original, whatever its type
     */
    public function translate(): void
    {
        $db = $this->getDatabase();

        $prepared = $this->prepareTranslation();
        $translation = $prepared['translation'];
        $check = $prepared['check'];
        $err_json = $prepared['err_json'];

        /*
         * begin stat counter
         *
         * It works well with default InnoDB Isolation level
         *
         * REPEATABLE-READ offering a row level lock for this id_segment
         *
         */
        [$new_translation, $old_translation, $propagationTotal] = $db->transaction(function () use ($translation, $err_json, $check): array {
            $translations    = $this->buildNewTranslation($translation, $err_json, $check);
            $new_translation = $translations['new'];
            $old_translation = $translations['old'];

            $propagationTotal = $this->persistTranslation($new_translation, $old_translation, $translation, $err_json, $check);

            return [$new_translation, $old_translation, $propagationTotal];
        });

        // Everything below reports work that is already durable, so it stays outside the scope where
        // the commit used to put it. The try/catch that used to wrap the whole method existed only to
        // roll back; the scope does that itself and re-throws the original.
        $this->response->json($this->finishCommittedSave($new_translation, $old_translation, $propagationTotal, $check));
    }

    /**
     * The work that follows a committed save, and the response. The hand-offs of the save come
     * first, so a later failure cannot skip them; a broker failure still lets the TM contribution
     * and the job completion run before it reaches the editor.
     *
     * @return array<string, mixed>
     * @throws AuthenticationError
     * @throws EndQueueException
     * @throws NotFoundException
     * @throws ReQueueException
     * @throws ReflectionException
     * @throws ValidationError
     * @throws Exception
     * @throws DivisionByZeroError
     * @throws TypeError
     */
    private function finishCommittedSave(
        SegmentTranslationStruct $newTranslation,
        SegmentTranslationStruct $oldTranslation,
        PropagationResult $propagationTotal,
        QA $check
    ): array {
        $this->publishSavedSegment($newTranslation->id_segment);
        try {
            $this->enqueuePropagation($propagationTotal);
        } finally {
            $result = $this->buildResult($newTranslation, $oldTranslation, $propagationTotal, $check);

            $this->finalizeTranslation($newTranslation, $oldTranslation, $propagationTotal, $result);
        }

        return $result;
    }

    /**
     * When the segment was saved, on the clock of `as_of` in segments_updated. The tab's own echo is
     * skipped by its origin, so without this the tab would hold no `as_of` for the segment and apply
     * an older remote update that arrives after its own save.
     *
     * Read at the end of persistTranslation(), inside the save's transaction, on the primary, while
     * the segment's row lock is held: a
     * competing save of the segment commits after this one and reads a later clock, so the tab never
     * drops it as stale. A clock that cannot be read gives null; it must not abort the save.
     */
    protected function readSavedAsOf(): ?string
    {
        try {
            return DatabaseClock::now($this->getDatabase());
        } catch (Throwable $e) {
            $this->logger->error('Cannot read the database clock for the saved segment: ' . $e->getMessage());

            return null;
        }
    }

    /**
     * Hands the repetitions to the propagation worker, once the save has committed: the worker must
     * never write a translation the save rolled back, nor read the segment before the commit.
     *
     * A broker failure is thrown, not logged: the save is committed but its repetitions are not, and
     * only the caller can know. translate() finishes the save first, then the editor reports it as
     * failed, and saving the segment again propagates again.
     *
     * @throws Exception
     */
    protected function enqueuePropagation(PropagationResult $propagation): void
    {
        if ($propagation->workerTask === null) {
            return;
        }

        WorkerClient::enqueue('PROPAGATION', PropagationWorker::class, $propagation->workerTask);
    }

    /**
     * Every other tab on the chunk shows the saved segment. The propagated repetitions follow in
     * their own message, once the propagation worker has written them.
     */
    protected function publishSavedSegment(int $idSegment): void
    {
        $this->publishSegmentsUpdated($this->chunk, SegmentsUpdatedMessage::ACTION_SET_TRANSLATION, [$idSegment]);
    }

    /**
     * Phase 1-3: Validate request, set up filters, run QA checks, and prepare the cleaned translation.
     *
     * @return array{segment: string, translation: string, check: QA, err_json: string}
     * @throws Exception
     * @throws PDOException
     * @throws \TypeError
     */
    private function prepareTranslation(): array
    {
        $this->data = $this->validateTheRequest();
        $this->checkIfSegmentIsNotDisabled();
        $this->setSubFilteringBehavior();
        $this->checkSegmentSplitData();
        $this->initVersionHandler();
        $this->getContexts();

        if ($this->data['segment'] === null) {
            throw new Exception('Segment not found for id_segment: ' . $this->data['id_segment']);
        }

        $segment = $this->filter->fromLayer0ToLayer1($this->data['segment']['segment']);
        $translation = (empty($this->data['translation']) and !is_numeric($this->data['translation'])) ? "" : $this->filter->fromLayer2ToLayer1(
            $this->data['translation']
        );

        $check = $this->setQaChecks($segment, $translation);
        $check->performConsistencyCheck();

        if ($check->thereAreWarnings()) {
            $err_json = $check->getWarningsJSON();
            $translation = $this->filter->fromLayer1ToLayer0($translation);
        } else {
            $err_json = '';
            $targetNormalized = $check->getTrgNormalized();
            $translation = $this->filter->fromLayer1ToLayer0($targetNormalized);
        }

        //PATCH TO FIX BOM INSERTIONS
        $translation = Utils::stripBOM($translation);

        return [
            'segment'     => $segment,
            'translation' => $translation,
            'check'       => $check,
            'err_json'    => $err_json,
        ];
    }

    /**
     * Phase 4-6: Fetch old translation, build new SegmentTranslationStruct, apply suggestion logic.
     *
     * @param string $translation The cleaned translation string
     * @param string $errJson Serialized QA warnings (or empty string)
     * @param QA $check The QA checker instance
     *
     * @return array{new: SegmentTranslationStruct, old: SegmentTranslationStruct}
     * @throws ReflectionException
     * @throws Exception
     * @throws RuntimeException
     * @throws TypeError
     */
    private function buildNewTranslation(string $translation, string $errJson, QA $check): array
    {
        $old_translation = $this->getOldTranslation();

        $client_suggestion_array = json_decode($this->data['suggestion_array'] ?? '[]', true);
        $chosenIndex = $this->data['chosen_suggestion_index'] !== null ? (int)$this->data['chosen_suggestion_index'] : null;
        $client_chosen_suggestion_params = ($chosenIndex !== null && isset($client_suggestion_array[$chosenIndex - 1])) ? $client_suggestion_array[$chosenIndex - 1] : [];
        $client_chosen_suggestion = new ShapelessConcreteStruct($client_chosen_suggestion_params);

        $new_translation = new SegmentTranslationStruct();
        $new_translation->id_segment = (int)$this->data['id_segment'];
        $new_translation->id_job = (int)$this->data['id_job'];
        $new_translation->status = $this->data['status'];

        if ($this->data['segment'] === null) {
            throw new RuntimeException('Segment must not be null in buildNewTranslation');
        }
        $new_translation->segment_hash = $this->data['segment']->segment_hash;
        $new_translation->translation = $translation;
        $new_translation->serialized_errors_list = $errJson;
        $new_translation->suggestions_array = ($chosenIndex !== null ? $this->data['suggestion_array'] : $old_translation->suggestions_array);
        $new_translation->suggestion_position = ($chosenIndex !== null ? $chosenIndex : $old_translation->suggestion_position);
        $new_translation->warning = $check->thereAreWarnings();
        $new_translation->translation_date = date("Y-m-d H:i:s");
        $new_translation->suggestion = $old_translation->suggestion; //IMPORTANT: raw_translation is in layer 0 and suggestion too
        $new_translation->suggestion_source = $old_translation->suggestion_source;
        $new_translation->suggestion_match = $old_translation->suggestion_match;

        // update suggestion
        if ($this->canUpdateSuggestion($new_translation, $client_chosen_suggestion)) {
            $new_translation->suggestion = !empty($client_chosen_suggestion->raw_translation) ? $client_chosen_suggestion->raw_translation : $old_translation->suggestion; //IMPORTANT: raw_translation is in layer 0 and suggestion too

            // update suggestion match
            if ($client_chosen_suggestion->match == EngineConstants::MT) {
                /** @var ProjectStruct $project */
                $project = $this->data['project'];
                // case 1. is MT
                // The MT application threshold is overridable per job so the project owner can
                // change it after creation. A job row exists only where it was overridden; every
                // other job answers from the project's creation-time value.
                // @see JobSettingsResolver
                $new_translation->suggestion_match = (string)((new JobSettingsResolver($this->getDatabase()))->resolve(
                    $this->id_job,
                    $this->password,
                    (int)$project->id,
                    JobsMetadataMarshaller::MT_QUALITY_VALUE_IN_EDITOR->value,
                    3600
                ) ?? 85);
                $new_translation->suggestion_source = EngineConstants::MT;
            } elseif ($client_chosen_suggestion->match == InternalMatchesConstants::NO_MATCH) {
                // case 2. no match
                $new_translation->suggestion_source = InternalMatchesConstants::NO_MATCH;
            } else {
                // case 3. otherwise is TM
                $new_translation->suggestion_match = (string)(int)$client_chosen_suggestion->match; // cast '71%' to int 71
                $new_translation->suggestion_source = EngineConstants::TM;
            }
        }

        $new_translation->time_to_edit = (int)$this->data['time_to_edit'];

        // Warn (and persist a QA warning, like a tag order mismatch) when a fuzzy TM match
        // is confirmed verbatim, i.e. without any modification by the translator.
        if (QA::isUnmodifiedFuzzyMatchConfirmation(
            $new_translation->status,
            $new_translation->suggestion_source,
            $new_translation->suggestion_match,
            $new_translation->suggestion,
            $new_translation->translation
        )) {
            $check->addError(QA::ERR_FUZZY_UNCHANGED);
            $new_translation->serialized_errors_list = $check->getWarningsJSON();
            $new_translation->warning = $check->thereAreWarnings();
        }

        return [
            'new' => $new_translation,
            'old' => $old_translation,
        ];
    }

    /**
     * Phase 7-15: Persist translation, handle propagation, splits, and version events.
     *
     * @param SegmentTranslationStruct $newTranslation The new translation struct
     * @param SegmentTranslationStruct $oldTranslation The old translation struct
     * @param string $translation The cleaned translation string
     * @param string $errJson Serialized QA warnings (or empty string)
     * @param QA $check The QA checker instance
     *
     * @return PropagationResult
     * @throws Exception
     * @throws TypeError
     * @throws DivisionByZeroError
     */
    private function persistTranslation(
        SegmentTranslationStruct $newTranslation,
        SegmentTranslationStruct $oldTranslation,
        string $translation,
        string $errJson,
        QA $check
    ): PropagationResult {
        /**
         * Update Time to Edit and
         *
         * Evaluate new Avg post-editing effort for the job:
         * - get old translation
         * - get suggestion
         * - evaluate $_seg_oldPEE and normalize it on the number of words for this segment
         *
         * - Get a new translation
         * - Evaluate $_seg_newPEE and normalize it on the number of words for this segment
         *
         * - Get $_jobTotalPEE
         * - Evaluate $_jobTotalPEE - $_seg_oldPEE + $_seg_newPEE and save it into the job's row
         */
        $this->updateJobPEE($oldTranslation->toArray(), $newTranslation->toArray());

        // if saveVersionAndIncrement() return true it means that it was persisted a new version of the parent segment
        /** @var VersionHandlerInterface $versionsHandler */
        $versionsHandler = $this->VersionsHandler;
        $versionsHandler->saveVersionAndIncrement($newTranslation, $oldTranslation);

        /**
         * when the status of the translation changes, the auto propagation flag
         * must be removed
         */
        if ($newTranslation->translation != $oldTranslation->translation or
            $this->data['status'] == TranslationStatus::STATUS_TRANSLATED or
            $this->data['status'] == TranslationStatus::STATUS_APPROVED or
            $this->data['status'] == TranslationStatus::STATUS_APPROVED2
        ) {
            $newTranslation->autopropagated_from = null;
        }

        /**
         * Translation is inserted here.
         */
        (new CatUtils($this->getDatabase()))->addSegmentTranslation($newTranslation, (bool)$this->isRevision());

        /**
         * @see ProjectCompletion
         */
        $this->getFeatureSet()->dispatch(new PostAddSegmentTranslationEvent([
            'chunk' => $this->data['chunk'],
            'is_review' => (bool)$this->isRevision(),
            'logged_user' => $this->user
        ]));

        $propagationTotal = PropagationResult::empty();

        if ($this->data['propagate'] && in_array($this->data['status'], [
                TranslationStatus::STATUS_TRANSLATED,
                TranslationStatus::STATUS_APPROVED,
                TranslationStatus::STATUS_APPROVED2,
                TranslationStatus::STATUS_REJECTED
            ])
        ) {
            //propagate translations
            $TPropagation = new SegmentTranslationStruct();
            $TPropagation['status'] = $this->data['status'];
            $TPropagation['id_job'] = $this->data['id_job'];
            $TPropagation['translation'] = $translation;
            $TPropagation['autopropagated_from'] = (int)$this->data['id_segment'];
            $TPropagation['serialized_errors_list'] = $errJson;
            $TPropagation['warning'] = $check->thereAreWarnings();
            $TPropagation['segment_hash'] = $oldTranslation['segment_hash'];
            $TPropagation['translation_date'] = Utils::mysqlTimestamp(time());
            $TPropagation['match_type'] = $oldTranslation['match_type'];
            $TPropagation['locked'] = $oldTranslation['locked'];

            $propagationTotal = $versionsHandler->propagateTranslation(
                $TPropagation,
                $this->requestNotificationContext()
            );
        }

        if ($this->isSplittedSegment()) {
            /* put the split inside the transaction if they are present */
            $translationStruct = SegmentSplitStruct::getStruct();
            $translationStruct->id_segment = (int)$this->data['id_segment'];
            $translationStruct->id_job = (int)$this->data['id_job'];

            $translationStruct->target_chunk_lengths = [
                'len' => $this->data['split_chunk_lengths'],
                'statuses' => $this->data['split_statuses']
            ];

            $translationDao = new SplitDAO($this->getDatabase());
            $translationDao->atomicUpdate($translationStruct);
        }

        //COMMIT THE TRANSACTION
        /*
         * Hooked by TranslationVersions, which manage translation versions
         *
         * This is also the init handler of all R1/R2 handling and Qr score calculation by
         * by TranslationEventsHandler and BatchReviewProcessor
         */
        $versionsHandler->storeTranslationEvent(new StoreTranslationEventParams(
            $newTranslation,
            $oldTranslation,
            $propagationTotal,
            $this->chunk,
            $this->user,
            $this->data['sourcePage'],
            $this->featureSet,
            $this->data['project'],
            isAReplaceAllEvent: false
        ));

        // The last write of the save, still inside its transaction and under the segment's row lock.
        $this->savedAsOf = $this->readSavedAsOf();

        return $propagationTotal;
    }

    /**
     * Phase 16-18: Build the result array with job stats, translation data, warnings,
     * and run the setTranslationCommitted / filterSetTranslationResult hooks.
     *
     * IMPORTANT: setTranslationCommitted MUST be called BEFORE filterSetTranslationResult.
     *
     * @param SegmentTranslationStruct $newTranslation
     * @param SegmentTranslationStruct $oldTranslation
     * @param PropagationResult $propagationTotal
     * @param QA $check
     *
     * @return array<string, mixed>
     * @throws AuthenticationError
     * @throws EndQueueException
     * @throws NotFoundException
     * @throws ReQueueException
     * @throws ValidationError
     * @throws Exception
     * @throws DivisionByZeroError
     * @throws TypeError
     */
    private function buildResult(
        SegmentTranslationStruct $newTranslation,
        SegmentTranslationStruct $oldTranslation,
        PropagationResult $propagationTotal,
        QA $check
    ): array {
        $newTotals = WordCountStruct::loadFromJob($this->data['chunk']);

        $job_stats = (new CatUtils($this->getDatabase()))->getFastStatsForJob($newTotals);
        $job_stats['analysis_complete'] = (
            $this->data['project']['status_analysis'] == ProjectStatus::STATUS_DONE or
            $this->data['project']['status_analysis'] == ProjectStatus::STATUS_NOT_TO_ANALYZE
        );

        $file_stats = [];
        $result = [];

        $result['stats'] = $job_stats;
        $result['file_stats'] = $file_stats;
        $result['code'] = 1;
        $result['data'] = "OK";
        $translationDate = date_create($newTranslation['translation_date']);
        $result['version'] = $translationDate !== false ? $translationDate->getTimestamp() : time();
        $result['translation'] = $this->getTranslationObject($newTranslation);
        $result['as_of'] = $this->savedAsOf;

        /* FIXME: added for code compatibility with front-end. Remove. */
        $_warn = $check->getWarnings();
        $warning = $_warn[0];
        /* */

        $result['warning']['cod'] = $warning->outcome;
        if ($warning->outcome > 0) {
            $result['warning']['id'] = $this->data['id_segment'];
        } else {
            $result['warning']['id'] = 0;
        }

        $this->getFeatureSet()->dispatch(new SetTranslationCommittedEvent([
            'translation' => $newTranslation,
            'old_translation' => $oldTranslation,
            'propagated_ids' => $propagationTotal->propagatedIds,
            'chunk' => $this->data['chunk'],
            'segment' => $this->data['segment'],
            'user' => $this->user,
            'source_page_code' => $this->data['sourcePage']
        ], $this->user));

        return $result;
    }

    /**
     * Phase 19-20: Check Redis job completeness, add propagation totals to result,
     * and evaluate the TM contribution for this translation.
     *
     * @param SegmentTranslationStruct $newTranslation
     * @param SegmentTranslationStruct $oldTranslation
     * @param PropagationResult $propagationTotal
     * @param array<string, mixed> $result Passed by reference — adds 'propagation' key
     *
     * @return void
     * @throws AuthenticationError
     * @throws EndQueueException
     * @throws NotFoundException
     * @throws ReQueueException
     * @throws ReflectionException
     * @throws ValidationError
     * @throws Exception
     * @throws TypeError
     */
    private function finalizeTranslation(
        SegmentTranslationStruct $newTranslation,
        SegmentTranslationStruct $oldTranslation,
        PropagationResult $propagationTotal,
        array &$result
    ): void {
        //EVERY time a user changes a row in his job when the job is completed,
        // a query to do the update is executed...
        // Avoid this by setting a key on redis with a reasonable TTL
        $redisHandler = new RedisHandler();
        $job_status = $redisHandler->getConnection()->get('job_completeness:' . $this->data['id_job']);
        if (
            (
                (
                    $result['stats'][ProjectsMetadataMarshaller::WORD_COUNT_RAW->value]['draft'] +
                    $result['stats'][ProjectsMetadataMarshaller::WORD_COUNT_RAW->value]['new'] == 0
                )
                and empty($job_status)
            )
        ) {
            $redisHandler->getConnection()->setex('job_completeness:' . $this->data['id_job'], 60 * 60 * 24 * 15, true); //15 days

            try {
                (new JobDao($this->getDatabase()))->setJobComplete($this->data['chunk']);
            } catch (Exception) {
                $msg = "\n\n Error setJobCompleteness \n\n " . var_export($this->request->paramsPost()->all(), true);
                $redisHandler->getConnection()->del('job_completeness:' . $this->data['id_job']);
                $this->logger->debug($msg);
            }
        }

        $result['propagation'] = $propagationTotal;
        $this->evalSetContribution($newTranslation, $oldTranslation);
    }

    /**
     * @return array{
     *   id_job: string,
     *   password: string,
     *   id_segment: string,
     *   time_to_edit: int|string,
     *   id_translator: string,
     *   translation: string,
     *   segment: ?SegmentStruct,
     *   segmentString: string,
     *   version: string|null,
     *   chosen_suggestion_index: int|string|null,
     *   suggestion_array: string|null,
     *   splitStatuses: string|null,
     *   context_before: string,
     *   context_after: string,
     *   id_before: string|null,
     *   id_after: string|null,
     *   sourcePage: int,
     *   guess_tag_used: bool|null,
     *   characters_counter: string|null,
     *   propagate: bool|null,
     *   client_target_version: int|string,
     *   status: string,
     *   split_statuses: array<int, string>,
     *   chunk: JobStruct,
     *   project: ProjectStruct,
     *   id_project: int,
     *   segment_contains_icu: bool,
     *   split_num: string|null,
     *   split_chunk_lengths: array<mixed>|null
     * }
     * @throws Exception
     */
    private function validateTheRequest(): array
    {
        $id_job = filter_var($this->request->param('id_job'), FILTER_SANITIZE_NUMBER_INT);
        $propagate = filter_var($this->request->param('propagate'), FILTER_VALIDATE_BOOLEAN, ['flags' => FILTER_NULL_ON_FAILURE]);
        $id_segment = filter_var($this->request->param('id_segment'), FILTER_SANITIZE_NUMBER_INT); // FILTER_SANITIZE_NUMBER_INT leaves untouched segments id with the split flag. Ex: 123-1
        $time_to_edit = filter_var($this->request->param('time_to_edit'), FILTER_SANITIZE_NUMBER_INT, ['filter' => FILTER_VALIDATE_INT, 'flags' => FILTER_REQUIRE_SCALAR | FILTER_NULL_ON_FAILURE]
        ) ?? 0;
        $id_translator = (string)filter_var($this->request->param('id_translator'), FILTER_SANITIZE_SPECIAL_CHARS, ['flags' => FILTER_FLAG_STRIP_LOW | FILTER_FLAG_STRIP_HIGH]);
        $translation = (string)filter_var($this->request->param('translation'), FILTER_UNSAFE_RAW);
        $segmentString = (string)filter_var($this->request->param('segment'), FILTER_UNSAFE_RAW);
        $version = filter_var($this->request->param('version'), FILTER_SANITIZE_NUMBER_INT);
        $chosen_suggestion_index = filter_var(
            $this->request->param('chosen_suggestion_index'),
            FILTER_SANITIZE_NUMBER_INT,
            ['filter' => FILTER_VALIDATE_INT, 'flags' => FILTER_REQUIRE_SCALAR | FILTER_NULL_ON_FAILURE]
        );
        $suggestion_array = filter_var(
            $this->request->param('suggestion_array'),
            FILTER_UNSAFE_RAW,
            ['flags' => FILTER_NULL_ON_FAILURE]
        );
        if (is_string($suggestion_array) && $suggestion_array !== '') {
            $decoded = json_decode($suggestion_array);
            // Re-encode without JSON_UNESCAPED_UNICODE: 4-byte UTF-8 chars (emojis) become
            // \uXXXX sequences, making the string safe for MySQL utf8 connections.
            $suggestion_array = ($decoded !== null) ? json_encode($decoded, JSON_UNESCAPED_SLASHES) : null;
        } else {
            $suggestion_array = null;
        }
        $status = filter_var($this->request->param('status'), FILTER_SANITIZE_SPECIAL_CHARS, ['flags' => FILTER_FLAG_STRIP_LOW | FILTER_FLAG_STRIP_HIGH]);
        $splitStatuses = filter_var($this->request->param('splitStatuses'), FILTER_SANITIZE_SPECIAL_CHARS, ['flags' => FILTER_FLAG_STRIP_LOW | FILTER_FLAG_STRIP_HIGH]);
        $context_before = (string)filter_var($this->request->param('context_before'), FILTER_UNSAFE_RAW);
        $context_after = (string)filter_var($this->request->param('context_after'), FILTER_UNSAFE_RAW);
        $id_before = filter_var($this->request->param('id_before'), FILTER_SANITIZE_NUMBER_INT);
        $id_after = filter_var($this->request->param('id_after'), FILTER_SANITIZE_NUMBER_INT);
        $guess_tag_used = filter_var($this->request->param('guess_tag_used'), FILTER_VALIDATE_BOOLEAN);
        $characters_counter = filter_var($this->request->param('characters_counter'), FILTER_SANITIZE_NUMBER_INT);

        /*
         * set by the client, mandatorily
         * check the propagation flag if it is null the client not sent it, leave default true, otherwise set the value
         */
        $propagate = $propagate ?? null; /* do nothing */
        $client_target_version = $version ?: 0;
        $status = strtoupper((string)$status);
        $split_statuses = explode(",", strtoupper((string)$splitStatuses)); //strtoupper transforms null to ""

        if (empty($id_job)) {
            throw new InvalidArgumentException("Missing id job", -2);
        }

        if (empty($id_segment)) {
            throw new InvalidArgumentException("Missing id segment", -4);
        }

        // The job (a single split row) and its revision phase were resolved by ChunkPasswordValidator
        // from the presented credential; reuse that chunk and its own job password.
        $chunk = $this->chunk;
        $password = (string)$chunk->password;

        //add check for job status archived.
        if (strtolower($chunk['status']) == JobStatus::STATUS_ARCHIVED) {
            throw new NotFoundException("Job archived", -3);
        }

        //check tag mismatch
        //get the original source segment, first
        $dao = new SegmentDao($this->getDatabase());
        $this->segment = $dao->fetchById((int)$id_segment, SegmentStruct::class); // Cast to int to remove eventually split positions. Ex: id_segment = 123-1

        $this->id_job = (int)$id_job;
        $this->password = $password;

        /*
         * The revision phase is the source_page ChunkPasswordValidator stamped on the chunk from
         * whichever password (translate or review) authenticated this request. The client no longer
         * declares a revision_number at all: the credential alone determines the phase.
         */
        $sourcePage = $chunk->getSourcePage() ?: SourcePages::SOURCE_PAGE_TRANSLATE;

        $this->icuSourceValidator = new MessagePatternValidator($chunk->source, $segmentString);
        $this->segmentContainsIcu = ICUSourceSegmentDetector::sourceContainsIcu(
            $this->icuSourceValidator,
            (new ProjectMetadataDao($this->getDatabase()))->isIcuEnabled(
                (int)$chunk->getProject(new ProjectDao($this->getDatabase()))->id
            )
        );

        $data = [
            'id_job' => $id_job,
            'password' => $password,
            'id_segment' => $id_segment,
            'time_to_edit' => $time_to_edit,
            'id_translator' => $id_translator,
            'translation' => $translation,
            'segment' => $this->segment,
            'segmentString' => $segmentString,
            'version' => $version ?: null,
            'chosen_suggestion_index' => $chosen_suggestion_index,
            'suggestion_array' => $suggestion_array ?: null,
            'splitStatuses' => $splitStatuses ?: null,
            'context_before' => $context_before,
            'context_after' => $context_after,
            'id_before' => $id_before ?: null,
            'id_after' => $id_after ?: null,
            'sourcePage' => $sourcePage,
            'guess_tag_used' => $guess_tag_used,
            'characters_counter' => $characters_counter ?: null,
            'propagate' => $propagate,
            'client_target_version' => $client_target_version,
            'status' => $status,
            'split_statuses' => $split_statuses,
            'chunk' => $chunk,
            'project' => $chunk->getProject(new ProjectDao($this->getDatabase())),
            'id_project' => $chunk->id_project,
            'segment_contains_icu' => $this->segmentContainsIcu,
            'split_num' => null,
            'split_chunk_lengths' => null,
        ];

        $this->logger->debug($data);

        return $data;
    }

    /**
     * Throws if the segment is disabled for translation.
     *
     * @return void
     * @throws RuntimeException If the segment is disabled.
     * @throws ReflectionException
     * @throws Exception
     */
    private function checkIfSegmentIsNotDisabled(): void
    {
        $id_segment = (int)$this->data['id_segment'];

        if ((new SegmentDisabledService(new SegmentMetadataDao($this->getDatabase())))->isDisabled($id_segment)) {
            throw new RuntimeException("Segment #" . $id_segment . " is disabled", -5);
        }
    }

    /**
     * @return bool
     */
    private function isSplittedSegment(): bool
    {
        return !empty($this->data['split_statuses'][0]) && !empty($this->data['split_num']);
    }

    /**
     * setStatusForSplittedSegment
     *
     * If split segments have different statuses, we reset the status
     * to draft.
     */
    private function setStatusForSplittedSegment(): void
    {
        if (count(array_unique($this->data['split_statuses'])) == 1) {
            // IF ALL translation chunks are in the same status,
            // we take the status for the entire segment
            $this->data['status'] = $this->data['split_statuses'][0];
        } else {
            $this->data['status'] = TranslationStatus::STATUS_DRAFT;
        }
    }

    /**
     * @throws Exception
     */
    protected function checkSegmentSplitData(): void
    {
        [$__translation, $this->data['split_chunk_lengths']] = (new CatUtils($this->getDatabase()))->parseSegmentSplit($this->data['translation'], '', $this->filter);

        if ($__translation === '') {
            $this->logger->debug("Empty translation \n\n" . var_export($this->request->paramsPost()->all(), true));
            throw new RuntimeException("Empty translation \n\n" . var_export($this->request->paramsPost()->all(), true), 0);
        }

        $explodeIdSegment = explode("-", $this->data['id_segment']);
        $this->data['id_segment'] = $explodeIdSegment[0];
        $this->data['split_num'] = $explodeIdSegment[1] ?? null;

        if (empty($this->data['id_segment'])) {
            throw new Exception("Missing id_segment", -1);
        }

        if ($this->isSplittedSegment()) {
            $this->setStatusForSplittedSegment();
        }

        $this->checkStatus($this->data['status']);
    }

    /**
     * @throws ReflectionException
     * @throws Exception
     * @throws \TypeError
     */
    protected function setSubFilteringBehavior(): void
    {
        /** @var ProjectStruct $projectStruct */
        $projectStruct = $this->data['project'];
        $featureSet = $this->getFeatureSet();
        $featureSet->loadForProject($projectStruct);

        $metadata = new JobsMetadataDao($this->getDatabase());
        $filter = MateCatFilter::getInstance(
            $featureSet,
            $this->data['chunk']->source,
            $this->data['chunk']->target,
            (new SegmentOriginalDataDao($this->getDatabase()))->getSegmentDataRefMap((int)$this->data['id_segment']),
            $metadata->getSubfilteringCustomHandlers($this->id_job, $this->password ?? ''),
            $this->segmentContainsIcu
        );

        if (!$filter instanceof MateCatFilter) {
            throw new RuntimeException('Expected MateCatFilter instance from getInstance()');
        }
        $this->filter = $filter;
    }

    /**
     * @param string $segment
     * @param string $translation
     * @return QA
     * @throws Exception
     */
    protected function setQaChecks(string $segment, string $translation): QA
    {
        $check = new QA(
            $segment,
            $translation,
            ($this->icuSourceValidator !== null) ? MessagePatternComparator::fromValidators(
                $this->icuSourceValidator,
                new MessagePatternValidator(
                    $this->data['chunk']->target,
                    // Transform target content: convert control character placeholders back to ASCII control characters
                    (new CtrlCharsPlaceHoldToAscii())->transform($translation)

                )
            ) : null,
            // ICU syntax is enabled for this project, and the translation content must contain valid ICU syntax
            $this->segmentContainsIcu
        ); // Layer 1 here

        $check->setChunk($this->data['chunk']);
        $check->setFeatureSet($this->getFeatureSet());
        $check->setSourceSegLang($this->data['chunk']->source);
        $check->setTargetSegLang($this->data['chunk']->target);

        if (isset($this->data['characters_counter']) and is_numeric($this->data['characters_counter'])) {
            $check->setCharactersCount(
                (int)$this->data['characters_counter'],
                (new SegmentMetadataDao($this->getDatabase()))->get((int)$this->data['id_segment'], SegmentMetadataMarshaller::SIZE_RESTRICTION->value)
            );
        }

        return $check;
    }

    /**
     * Throws exception if status is not valid.
     *
     * @param string $status
     *
     * @throws Exception
     */
    private function checkStatus(string $status): void
    {
        switch ($status) {
            case TranslationStatus::STATUS_TRANSLATED:
            case TranslationStatus::STATUS_APPROVED:
            case TranslationStatus::STATUS_APPROVED2:
            case TranslationStatus::STATUS_REJECTED:
            case TranslationStatus::STATUS_DRAFT:
            case TranslationStatus::STATUS_NEW:
            case TranslationStatus::STATUS_FIXED:
                break;

            default:
                $msg = "Error hack status \n\n " . var_export($this->request->paramsPost()->all(), true);
                throw new Exception($msg, -1);
        }
    }

    /**
     * @throws Exception
     */
    private function getContexts(): void
    {
        //Get contexts
        $segmentsList = (new SegmentDao($this->getDatabase()))->setCacheTTL(60 * 60 * 24)->getContextAndSegmentByIDs(
            [
                'id_before' => (int)$this->data['id_before'],
                'id_segment' => (int)$this->data['id_segment'],
                'id_after' => (int)$this->data['id_after']
            ]
        );

        $event = new RewriteContributionContextsEvent($segmentsList, $this->data);
        $this->getFeatureSet()->dispatch($event);
        $segmentsList = $event->getSegmentsList();

        if (isset($segmentsList->id_before->segment)) {
            $this->data['context_before'] = $this->filter->fromLayer0ToLayer1($segmentsList->id_before->segment);
        }

        if (isset($segmentsList->id_after->segment)) {
            $this->data['context_after'] = $this->filter->fromLayer0ToLayer1($segmentsList->id_after->segment);
        }
    }

    /**
     * init VersionHandler
     * @throws RuntimeException
     * @throws Exception
     */
    private function initVersionHandler(): void
    {
        $this->VersionsHandler = TranslationVersions::getVersionHandlerNewInstance($this->data['chunk'], $this->user, $this->data['project'], (int)$this->data['id_segment'], $this->getDatabase());
    }

    /**
     * @return SegmentTranslationStruct
     * @throws ReflectionException
     * @throws Exception
     */
    protected function getOldTranslation(): SegmentTranslationStruct
    {
        $old_translation = (new SegmentTranslationDao($this->getDatabase()))->findBySegmentAndJob((int)$this->data['id_segment'], (int)$this->data['id_job']);

        if (empty($old_translation)) {
            $old_translation = new SegmentTranslationStruct();
        } // $old_translation if `false` sometimes


        // If volume analysis is not enabled and no translation rows exist, create the row
        if (!AppConfig::$VOLUME_ANALYSIS_ENABLED && empty($old_translation['status'])) {

            if ($this->segment === null) {
                throw new Exception('Segment not found');
            }

            $translation = new SegmentTranslationStruct();
            $translation->id_segment = (int)$this->data['id_segment'];
            $translation->id_job = (int)$this->data['id_job'];
            $translation->status = TranslationStatus::STATUS_NEW;

            $translation->segment_hash = $this->segment->segment_hash;
            $translation->translation = $this->segment->segment;
            $translation->standard_word_count = $this->segment->raw_word_count;

            $translation->serialized_errors_list = '';
            $translation->suggestion_position = 0;
            $translation->warning = false;
            $translation->translation_date = date("Y-m-d H:i:s");

            try {
                (new CatUtils($this->getDatabase()))->addSegmentTranslation($translation, (bool)$this->isRevision());
            } catch (Exception $e) {
                // Re-thrown, not rolled back: this runs inside the caller's transaction scope, which
                // owns the undo. Rolling back here would end a transaction this method did not open.
                throw new RuntimeException($e->getMessage());
            }

            $old_translation = $translation;
        }

        return $old_translation;
    }

    /**
     * Update suggestion only if the new state is one of these:
     *      - NEW
     *      - DRAFT
     *      - TRANSLATED
     *
     * @param SegmentTranslationStruct $new_translation
     * @param ShapelessConcreteStruct $old_suggestion
     *
     * @return bool
     */
    private function canUpdateSuggestion(SegmentTranslationStruct $new_translation, ShapelessConcreteStruct $old_suggestion): bool
    {
        if (!in_array($new_translation->status, [
            TranslationStatus::STATUS_NEW,
            TranslationStatus::STATUS_DRAFT,
            TranslationStatus::STATUS_TRANSLATED,
        ])) {
            return false;
        }

        if (
            isset($old_suggestion->raw_translation) and
            isset($old_suggestion->match) and
            isset($old_suggestion->created_by)
        ) {
            return true;
        }

        return false;
    }

    /**
     * @param array<string, mixed> $old_translation
     * @param array<string, mixed> $new_translation
     *
     * @throws PDOException
     * @throws DomainException
     * @throws Exception
     * @throws RuntimeException
     * @throws TypeError
     * @throws LogicException
     * @throws DivisionByZeroError
     */
    private function updateJobPEE(array $old_translation, array $new_translation): void
    {
        //update total time to edit
        $jobTotalTTEForTranslation = $this->chunk['total_time_to_edit'];
        if (!$this->isRevision()) {
            $jobTotalTTEForTranslation += $new_translation['time_to_edit'];
        }

        if ($this->segment === null) {
            throw new RuntimeException('Segment must not be null in updateJobPEE');
        }
        $segmentRawWordCount = $this->segment->raw_word_count;
        $editLogSegmentStruct = new EditLogSegmentStruct(
            [
                'suggestion' => $old_translation['suggestion'],
                'translation' => $old_translation['translation'],
                'raw_word_count' => $segmentRawWordCount,
                'time_to_edit' => $old_translation['time_to_edit'] + $new_translation['time_to_edit'],
                'target_language' => $this->chunk->target
            ]
        );

        $oldSegmentStatus = clone $editLogSegmentStruct;
        $oldSegmentStatus->time_to_edit = $old_translation['time_to_edit'];

        $oldPEE = $editLogSegmentStruct->getPEE();
        $oldPee_weighted = $oldPEE * $segmentRawWordCount;

        $editLogSegmentStruct->translation = $new_translation['translation'];

        $newPEE = $editLogSegmentStruct->getPEE();
        $newPee_weighted = $newPEE * $segmentRawWordCount;

        if ($editLogSegmentStruct->isValidForEditLog()) {
            //if the segment was not valid for editlog, and now it is, then just add the weighted pee
            if (!$oldSegmentStatus->isValidForEditLog()) {
                $newTotalJobPee = ($this->chunk['avg_post_editing_effort'] + $newPee_weighted);
            } //otherwise, evaluate it normally
            else {
                $newTotalJobPee = ($this->chunk['avg_post_editing_effort'] - $oldPee_weighted + $newPee_weighted);
            }

            (new JobDao($this->getDatabase()))->updateFields(

                ['avg_post_editing_effort' => $newTotalJobPee, 'total_time_to_edit' => $jobTotalTTEForTranslation],
                [
                    'id' => $this->id_job,
                    'password' => $this->password
                ]
            );
        } //the segment was valid, but now it is no more valid
        elseif ($oldSegmentStatus->isValidForEditLog()) {
            $newTotalJobPee = ($this->chunk['avg_post_editing_effort'] - $oldPee_weighted);

            (new JobDao($this->getDatabase()))->updateFields(
                ['avg_post_editing_effort' => $newTotalJobPee, 'total_time_to_edit' => $jobTotalTTEForTranslation],
                [
                    'id' => $this->id_job,
                    'password' => $this->password
                ]
            );
        } elseif ($jobTotalTTEForTranslation != 0) {
            (new JobDao($this->getDatabase()))->updateFields(
                ['total_time_to_edit' => $jobTotalTTEForTranslation],
                [
                    'id' => $this->id_job,
                    'password' => $this->password
                ]
            );
        }
    }

    /**
     * This method returns a representation of the saved translation which
     * should be as much as possible compliant with the future API v2.
     *
     * @param SegmentTranslationStruct $saved_translation
     *
     * @return array<string, mixed>
     * @throws Exception
     */
    private function getTranslationObject(SegmentTranslationStruct $saved_translation): array
    {
        return [
            'version_number' => $saved_translation['version_number'] ?? null,
            'sid' => $saved_translation['id_segment'],
            'translation' => $this->filter->fromLayer0ToLayer2($saved_translation['translation']),
            'status' => $saved_translation['status']

        ];
    }

    /**
     * @param SegmentTranslationStruct $_Translation
     * @param SegmentTranslationStruct $old_translation
     *
     * @throws AuthenticationError
     * @throws EndQueueException
     * @throws NotFoundException
     * @throws ReQueueException
     * @throws ReflectionException
     * @throws ValidationError
     * @throws Exception
     * @throws TypeError
     */
    private function evalSetContribution(SegmentTranslationStruct $_Translation, SegmentTranslationStruct $old_translation): void
    {
        if (in_array($this->data['status'], [
            TranslationStatus::STATUS_DRAFT,
            TranslationStatus::STATUS_NEW
        ])) {
            return;
        }

        $ownerUid = (new JobDao($this->getDatabase()))->getOwnerUid((int)$this->data['id_job'], $this->data['password']);
        $filesParts = (new FilesPartsDao($this->getDatabase()))->getBySegmentId((int)$this->data['id_segment']); // Cast to int to remove eventually split positions. Ex: id_segment = 123-1

        if ($this->data['segment'] === null) {
            throw new RuntimeException('Segment must not be null in evalSetContribution');
        }

        /**
         * Set the new contribution in the queue
         */
        $contributionStruct = new SetContributionRequest();
        $contributionStruct->jobStruct = $this->chunk;
        $contributionStruct->fromRevision = (bool)$this->isRevision();
        $contributionStruct->id_file = $filesParts->id_file ?? 0;
        $contributionStruct->id_job = (int)$this->data['id_job'];
        $contributionStruct->job_password = $this->data['password'];
        $contributionStruct->id_segment = (int)$this->data['id_segment'];
        $contributionStruct->segment = $this->filter->fromLayer0ToLayer1($this->data['segment']['segment']);
        $contributionStruct->translation = ($_Translation['translation'] !== null) ? $this->filter->fromLayer0ToLayer1($_Translation['translation']) : "";
        $contributionStruct->api_key = AppConfig::$MYMEMORY_API_KEY;
        $contributionStruct->uid = ($ownerUid !== null) ? $ownerUid : 0;
        $contributionStruct->oldTranslationStatus = $old_translation['status'];
        $contributionStruct->oldSegment = $this->filter->fromLayer0ToLayer1($this->data['segment']['segment']); //
        $contributionStruct->oldTranslation = ($old_translation['translation'] !== null) ? $this->filter->fromLayer0ToLayer1($old_translation['translation']) : "";
        $contributionStruct->translation_origin = $this->getOriginalSuggestionProvider($_Translation, $old_translation);
        $contributionStruct->draftTranslation = $this->getDraftTranslation($old_translation);

        /*
         * This parameter is not used by the application, but we use it to for information integrity
         *
         * User choice for propagation.
         *
         * Propagate is false IF:
         * - the segment has no repetitions
         * - the segment has one or more repetitions and the user choose to not propagate it
         * - the segment is already autopropagated ( marked as autopropagated_from ) and it hasn't been changed
         *
         * Propagate is true ( vice versa ) IF:
         * - the segment has one or more repetitions, and its status is NEW/DRAFT
         * - the segment has one or more repetitions and the user chooses to propagate it
         * - the segment has one or more repetitions, it is not modified, it doesn't have translation conflicts and a change status is requested
         */
        $contributionStruct->propagationRequest = (bool)$this->data['propagate'];
        $contributionStruct->id_mt = $this->data['chunk']->id_mt_engine;

        $contributionStruct->context_after = $this->data['context_after'];
        $contributionStruct->context_before = $this->data['context_before'];

        $setTranslationEvent = new FilterContributionStructOnSetTranslationEvent(
            $contributionStruct,
            $this->data['project'],
            $this->data['segment']
        );
        $this->getFeatureSet()->dispatch($setTranslationEvent);
        $contributionStruct = $setTranslationEvent->getContributionStruct();

        //assert there is not an exception by following the flow
        Set::contribution($contributionStruct);

        if ($contributionStruct->id_mt > 1) {
            /**
             * @see Airbnb::filterContributionStructOnMTSet
             */
            $newContributionStructEvent = new FilterContributionStructOnMTSetEvent(
                $contributionStruct,
                $_Translation,
                $this->data['segment'],
                $this->filter
            );
            $this->getFeatureSet()->dispatch($newContributionStructEvent);
            $newContributionStruct = $newContributionStructEvent->getContributionStruct();
            Set::contributionMT($newContributionStruct);
        }

    }

    /**
     * Determines the original suggestion provider for a given segment translation.
     *
     * This method evaluates the suggestion array and position based on the status
     * of the old translation. If the old translation's status is `STATUS_NEW` or
     * `STATUS_DRAFT`, it retrieves the `created_by` field from the suggestion array
     * of the new translation. The provider information is extracted from the
     * `created_by` field.
     *
     * - If the `suggestion_position` is set, the `created_by` field is retrieved
     *   from the corresponding suggestion.
     * - If the `suggestion_position` is not set, the first suggestion in the array
     *   is used as a fallback.
     * - If no valid `created_by` field is found, the default value is `EngineConstants::MT`.
     *
     * @param SegmentTranslationStruct $new_translation The new translation structure containing the suggestion array.
     * @param SegmentTranslationStruct $old_translation The old translation structure used to determine the status.
     *
     * @return string The original translation provider extracted from the `created_by` field, or a default value if unavailable.
     */
    protected function getOriginalSuggestionProvider(SegmentTranslationStruct $new_translation, SegmentTranslationStruct $old_translation): string
    {
        // Default to Translation Memory (TM) as the provider.
        $created_by = EngineConstants::TM;

        // Check if the old translation's status is `STATUS_NEW` or `STATUS_DRAFT`.
        if (in_array($old_translation->status, [TranslationStatus::STATUS_NEW, TranslationStatus::STATUS_DRAFT])) {
            // Decode the suggestion array from the new translation.
            $suggestion_array = json_decode($new_translation->suggestions_array ?? '[]');

            // Retrieve the `created_by` field based on the suggestion position, or use the first suggestion as a fallback.
            if ($new_translation->suggestion_position) {
                $created_by = $suggestion_array[$new_translation->suggestion_position - 1]->created_by ?? EngineConstants::MT;
            } else {
                $created_by = $suggestion_array[0]->created_by ?? EngineConstants::MT;
            }
        }

        // Extract and return the provider information from the `created_by` field.
        return $created_by == EngineConstants::TM ? $created_by : explode('-', $created_by)[1] ?? EngineConstants::MT;
    }

    /**
     * Returns the original suggestion (draft translation) that was presented to the user.
     *
     * The suggestion is stored in Layer 0 in the database. This method converts it
     * to Layer 1 for use as the draft translation header sent to Lara.
     *
     * @param SegmentTranslationStruct $old_translation The old translation containing the suggestion.
     *
     * @return string The draft translation in Layer 1, or an empty string if unavailable.
     * @throws Exception
     */
    protected function getDraftTranslation(SegmentTranslationStruct $old_translation): string
    {
        if (empty($old_translation->suggestion)) {
            return '';
        }

        return $this->filter->fromLayer0ToLayer1($old_translation->suggestion);
    }

}
