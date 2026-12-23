<?php

namespace Controller\API\App;

use Controller\Abstracts\AbstractStatefulKleinController;
use Controller\API\Commons\Validators\ChunkPasswordValidator;
use Controller\API\Commons\Validators\LoginValidator;
use Controller\Traits\PublishesSocketNotificationsTrait;
use DomainException;
use Exception;
use InvalidArgumentException;
use Matecat\Finder\WholeTextFinder;
use Matecat\SubFiltering\MateCatFilter;
use Model\Exceptions\NotFoundException;
use Model\FeaturesBase\Hook\Event\Run\PostAddSegmentTranslationEvent;
use Model\FeaturesBase\Hook\Event\Run\SetTranslationCommittedEvent;
use Model\Jobs\JobStruct;
use Model\Jobs\MetadataDao;
use Model\Projects\ProjectDao;
use Model\Propagation\PropagationResult;
use Model\Search\ReplaceEventStruct;
use Model\Search\SearchModel;
use Model\Search\SearchQueryParamsStruct;
use Model\Segments\SegmentDao;
use Model\Segments\SegmentStruct;
use Model\Translations\SegmentTranslationDao;
use Model\Translations\SegmentTranslationStruct;
use Plugins\Features\ReviewExtended\ReviewUtils;
use Plugins\Features\TranslationVersions;
use Plugins\Features\TranslationVersions\StoreTranslationEventParams;
use ReflectionException;
use RuntimeException;
use Throwable;
use TypeError;
use Utils\ActiveMQ\BulkActionCompletedMessage;
use Utils\Constants\TranslationStatus;
use Utils\Registry\AppConfig;
use Utils\Search\ReplaceHistory;
use Utils\Search\ReplaceHistoryFactory;
use Utils\Tools\Utils;

class GetSearchController extends AbstractStatefulKleinController
{
    use PublishesSocketNotificationsTrait;

    private JobStruct $chunk;

    protected function registerValidators(): void
    {
        $this->appendValidator(new LoginValidator($this));
        $Validator = new ChunkPasswordValidator($this);
        $Validator->onSuccess(function () use ($Validator) {
            $this->chunk = $Validator->getChunk();
        });
        $this->appendValidator($Validator);
    }

    /**
     * @throws InvalidArgumentException
     * @throws DomainException
     * @throws RuntimeException
     * @throws TypeError
     */
    public function search(): void
    {
        $request = $this->validateTheRequest();
        $res = $this->doSearch($request);

        $this->response->json([
            'data' => [],
            'errors' => [],
            'token' => $request['token'],
            'total' => $res['count'],
            'segments' => $res['sid_list'],
        ]);
    }

    /**
     * @throws ReflectionException
     * @throws TypeError
     * @throws Exception
     */
    public function replaceAll(): void
    {
        $request = $this->validateTheRequest();
        $res = $this->doSearch($request);
        $search_results = [];

        // and then hydrate the $search_results array
        // One read per 20 hits instead of one per hit — the DAO chunks the id list internally.
        // It also prepends each chunk to the accumulated set, so above 20 hits the rows come back
        // with the chunks in reverse order. Index by segment id and pick below in sid_list order:
        // that order decides which segments are committed first and the order their replace-history
        // events are written under one shared version, so it has to survive the batching.
        $translationsBySegmentId = [];
        foreach ($this->batchLoadTranslations($res['sid_list'], (int)$this->chunk->id) as $segmentTranslation) {
            $translationsBySegmentId[(int)$segmentTranslation->id_segment] = $segmentTranslation;
        }

        foreach ($res['sid_list'] as $segmentId) {
            $segmentTranslation = $translationsBySegmentId[(int)$segmentId] ?? null;
            if ($segmentTranslation === null) {
                continue;
            }
            $search_results[] = $segmentTranslation;
        }

        // set the replacement in queryParams
        $request['queryParams']['replacement'] = $request['replace'];

        // update segment translations
        $committed = $this->updateSegments($search_results, (int)$this->chunk->id, $request['queryParams']);

        // Persist the replace history for the committed segments only. The whole batch shares one
        // version so a single undo reverts it atomically; the cursor advances once, after the batch.
        if (!empty($committed)) {
            $srh = $this->getReplaceHistory((int)$this->chunk->id);
            $replace_version = (string)($srh->getCursor() + 1);
            foreach ($committed as $segmentTranslation) {
                $this->saveReplacementEvent($replace_version, $segmentTranslation, $srh, $request['queryParams']);
            }
            $srh->updateIndex((int)$replace_version);
        }

        // The locked segments this replace-all actually rewrote. The UI keeps the unlock client-side
        // and cannot tell them apart in `segments`, which lists every search hit, skipped ones included.
        // Read from the pre-update rows: the write leaves locked as it was.
        $replacedLockedSegments = array_values(array_map(
            static fn(SegmentTranslationStruct $translation): int => (int)$translation->id_segment,
            array_filter($committed, static fn(SegmentTranslationStruct $translation): bool => $translation->isLocked())
        ));

        $this->response->json([
            "errors" => [],
            "data" => [],
            "token" => $request['token'] ?? null,
            "total" => $res['count'] ?? 0,
            "segments" => $res['sid_list'],
            "replaced_locked_segments" => $replacedLockedSegments,
        ]);
    }

    /**
     * @throws TypeError
     * @throws Exception
     */
    public function undoReplaceAll(): void
    {
        $request = $this->validateTheRequest();
        $shr = $this->getReplaceHistory((int)$this->chunk->id);
        $search_results = $this->getSegmentForUndoReplaceAll($shr);
        // The validated chunk always has its id; the cast only narrows ?int.
        // @infection-ignore CastInt
        $this->undoSegments($search_results, (int)$this->chunk->id, $request['queryParams'], true);
        $shr->undo();

        $this->response->json([
            'success' => true
        ]);
    }

    /**
     * @return array{
     *     job: int,
     *     token: string|false,
     *     source: string|false,
     *     target: string|false,
     *     status: string|false,
     *     replace: string|false,
     *     password: string|false,
     *     isMatchCaseRequested: bool,
     *     isExactMatchRequested: bool,
     *     inCurrentChunkOnly: bool,
     *     queryParams: SearchQueryParamsStruct
     * }
     *
     * @throws InvalidArgumentException
     */
    private function validateTheRequest(): array
    {
        $job = filter_var($this->request->param('id_job'), FILTER_SANITIZE_NUMBER_INT);
        $token = filter_var($this->request->param('token'), FILTER_SANITIZE_SPECIAL_CHARS, ['flags' => FILTER_FLAG_STRIP_LOW]);
        $source = filter_var($this->request->param('source'), FILTER_UNSAFE_RAW);
        $target = filter_var($this->request->param('target'), FILTER_UNSAFE_RAW);
        $status = filter_var($this->request->param('status'), FILTER_SANITIZE_SPECIAL_CHARS, ['flags' => FILTER_FLAG_STRIP_HIGH | FILTER_FLAG_STRIP_LOW]);
        $replace = filter_var($this->request->param('replace'), FILTER_UNSAFE_RAW);
        $password = filter_var($this->request->param('password'), FILTER_UNSAFE_RAW);
        $isMatchCaseRequested = filter_var($this->request->param('matchcase'), FILTER_VALIDATE_BOOLEAN);
        $isExactMatchRequested = filter_var($this->request->param('exactmatch'), FILTER_VALIDATE_BOOLEAN);
        $inCurrentChunkOnly = filter_var($this->request->param('inCurrentChunkOnly'), FILTER_VALIDATE_BOOLEAN);
        // Locked segments are included unless the client asks otherwise. Mind that FILTER_VALIDATE_BOOLEAN
        // maps a missing value and an empty one to false, not to null, so the coalesce alone would never
        // fire and the default would silently become "exclude": the absence has to be checked first.
        $includeLockedParam = $this->request->param('includeLocked');
        $includeLocked = ($includeLockedParam === null || $includeLockedParam === '')
            ? true
            : filter_var($includeLockedParam, FILTER_VALIDATE_BOOLEAN, ['flags' => FILTER_NULL_ON_FAILURE]) ?? true;

        if (empty($job)) {
            throw new InvalidArgumentException("Missing id job", -2);
        }

        if (empty($password)) {
            throw new InvalidArgumentException("Missing job password", -3);
        }

        $job = (int)$job;

        switch ($status) {
            case 'translated':
            case 'approved':
            case 'approved2':
            case 'rejected':
            case 'draft':
            case 'new':
                break;
            default:
                $status = "all";
                break;
        }

        $queryParams = new SearchQueryParamsStruct([
            'job' => $this->chunk->id,
            'password' => $this->chunk->password,
            'key' => null,
            'src' => null,
            'trg' => null,
            'status' => $status,
            'replacement' => $replace,
            'isMatchCaseRequested' => $isMatchCaseRequested,
            'isExactMatchRequested' => $isExactMatchRequested,
            'inCurrentChunkOnly' => $inCurrentChunkOnly,
            'includeLocked' => $includeLocked
        ]);

        return [
            'job' => $job,
            'token' => $token,
            'source' => $source,
            'target' => $target,
            'status' => $status,
            'replace' => $replace,
            'password' => $password,
            'isMatchCaseRequested' => $isMatchCaseRequested,
            'isExactMatchRequested' => $isExactMatchRequested,
            'inCurrentChunkOnly' => $inCurrentChunkOnly,
            'queryParams' => $queryParams,
        ];
    }

    /**
     * Reads the translation rows for a list of segments in batches, replacing a per-segment
     * findBySegmentAndJob(). Same key (id_segment, id_job), same live read — both default to
     * ttl 0 — and the same struct. The DAO splits the list 20 ids at a time, so this is one query
     * per 20 segments rather than one for the lot. The caller indexes the result itself: the rows
     * come back in the DAO's order, which is neither this list's order nor sorted.
     *
     * @param array<int, int|string> $segmentIds
     *
     * @return array<int, SegmentTranslationStruct>
     * @throws ReflectionException
     * @throws Exception
     */
    private function batchLoadTranslations(array $segmentIds, int $jobId): array
    {
        $ids = array_values(array_unique(array_map('intval', $segmentIds)));

        if (empty($ids)) {
            // The DAO already returns [] for an empty list without preparing anything. This is
            // here to skip the call and the DAO construction, not to avoid a malformed query.
            return [];
        }

        return (new SegmentTranslationDao($this->getDatabase()))->getAllSegmentsByIdListAndJobId($ids, $jobId);
    }

    /**
     * @throws Exception
     */
    private function getReplaceHistory(int $job_id): ReplaceHistory
    {
        // ReplaceHistory init
        $srh_driver = ('' !== AppConfig::$REPLACE_HISTORY_DRIVER) ? AppConfig::$REPLACE_HISTORY_DRIVER : 'redis';
        $srh_ttl = (0 !== AppConfig::$REPLACE_HISTORY_TTL) ? AppConfig::$REPLACE_HISTORY_TTL : 300;

        return ReplaceHistoryFactory::create($job_id, $srh_driver, $srh_ttl, $this->getDatabase());
    }

    /**
     * @param SearchQueryParamsStruct $queryParams
     * @param JobStruct $jobStruct
     * @return SearchModel
     * @throws RuntimeException
     * @throws TypeError
     */
    private function getSearchModel(SearchQueryParamsStruct $queryParams, JobStruct $jobStruct): SearchModel
    {
        $metadata = new MetadataDao($this->getDatabase());

        if ($jobStruct->id === null || $jobStruct->password === null) {
            throw new RuntimeException("Job struct has null id or password");
        }

        $filter = MateCatFilter::getInstance($this->getFeatureSet(), $jobStruct->source, $jobStruct->target, [], $metadata->getSubfilteringCustomHandlers($jobStruct->id, $jobStruct->password));

        if (!$filter instanceof MateCatFilter) {
            throw new RuntimeException("Expected MateCatFilter instance");
        }

        return new SearchModel($queryParams, $filter, $this->getDatabase());
    }

    /**
     * @return array<int, array{id_segment: int, id_job: int, translation: string|null, status: string}>
     */
    private function getSegmentForUndoReplaceAll(ReplaceHistory $srh): array
    {
        $results = [];
        $cursor = $srh->getCursor();

        if ($cursor === 0) {
            return $results; // nothing applied yet, nothing to undo
        }

        // Undo reverts the CURRENT version: restore each segment's pre-replacement text and the status
        // it had before that replace (both captured in the replace event when it was applied).
        $events = $srh->get($cursor);

        foreach ($events as $event) {
            $results[] = [
                'id_segment' => $event->id_segment,
                'id_job' => $event->id_job,
                'translation' => $event->translation_before_replacement,
                'status' => $event->status,
            ];
        }

        return $results;
    }

    /**
     * @param array{
     *     queryParams: SearchQueryParamsStruct,
     *     source?: string|false,
     *     target?: string|false,
     *     status?: string|false,
     *     status_only?: bool,
     *     inCurrentChunkOnly?: bool,
     *     job: int,
     *     password: string|false
     * } $request
     *
     * @return array<string, mixed>
     *
     * @throws DomainException
     * @throws RuntimeException
     * @throws TypeError
     */
    private function doSearch(array $request): array
    {
        $queryParams = $request['queryParams'] instanceof SearchQueryParamsStruct
            ? $request['queryParams']
            : new SearchQueryParamsStruct($request['queryParams']);

        if (!empty($request['source']) and !empty($request['target'])) {
            $queryParams['key'] = 'coupled';
            $queryParams['src'] = html_entity_decode((string)$request['source']); // source strings are not escaped as html entites in DB. Example: &lt; must be decoded to <
            $queryParams['trg'] = (string)$request['target'];
        } elseif (!empty($request['source'])) {
            $queryParams['key'] = 'source';
            $queryParams['src'] = html_entity_decode((string)$request['source']); // source strings are not escaped as html entites in DB. Example: &lt; must be decoded to <
        } elseif (!empty($request['target'])) {
            $queryParams['key'] = 'target';
            $queryParams['trg'] = (string)$request['target'];
        } else {
            $queryParams['key'] = 'status_only';
        }

        try {
            $inCurrentChunkOnly = $queryParams['inCurrentChunkOnly'];
            $searchModel = $this->getSearchModel($queryParams, $this->chunk);

            return $searchModel->search($inCurrentChunkOnly);
        } catch (Exception) {
            throw new RuntimeException("Internal error: see the log", -1000);
        }
    }

    /**
     * Applies the translation change to each segment and returns the rows that were committed
     * (segments whose translation/segment could not be loaded are skipped). Replace-history writing
     * is intentionally NOT done here — it belongs to the forward replaceAll() path only, so undo/redo
     * (which also call this method) do not advance the replace cursor or emit replace events.
     *
     * When $isHistoryReplay is true (undo/redo), each row already carries the FINAL text and status to
     * persist (the historical values from the replace event), so no find-and-replace or status ladder is
     * applied — the segment is restored exactly. Because the reviewed-word/advancement/pass-fail counters
     * are driven purely by the status transition, restoring the historical status also moves the counters
     * back correctly. When false (forward replace), the replacement text is computed from $queryParams and
     * the status from the review ladder.
     *
     * @param array<int, SegmentTranslationStruct> $search_results
     *
     * @return array<int, SegmentTranslationStruct> committed rows (subset of $search_results)
     * @throws NotFoundException
     * @throws ReflectionException
     * @throws TypeError
     * @throws Exception
     * @throws Throwable the write runs inside a transaction scope, which aborts the transaction
     *                   on any throw and re-throws the original, whatever its type
     */
    private function updateSegments(
        array $search_results,
        int $id_job,
        SearchQueryParamsStruct $queryParams,
        bool $isHistoryReplay = false
    ): array {
        $committed = [];

        try {
            $this->writeSegments($search_results, $id_job, $queryParams, $isHistoryReplay, $committed);
        } finally {
            // Each segment commits in its own scope, so when one fails the ones before it are saved
            // all the same: the other tabs hear about whatever committed, whether the write finished
            // or not. `$search_results` lists every hit, skipped ones included, so the messages name
            // only the committed ones. Neither publish throws.
            $this->publishBulkWrite(
                $this->chunk,
                $isHistoryReplay ? BulkActionCompletedMessage::ACTION_UNDO_REPLACE_ALL : BulkActionCompletedMessage::ACTION_REPLACE_ALL,
                array_map(static fn(SegmentTranslationStruct $translation): int => $translation->id_segment, $committed),
            );
        }

        return $committed;
    }

    /**
     * The write loop of updateSegments(). Each row joins $committed as soon as its scope commits, so
     * updateSegments() still holds the saved ones when a later segment fails.
     *
     * @param array<int, SegmentTranslationStruct> $search_results
     * @param array<int, SegmentTranslationStruct> $committed the committed rows (subset of $search_results)
     *
     * @throws NotFoundException
     * @throws ReflectionException
     * @throws TypeError
     * @throws Exception
     * @throws Throwable see updateSegments()
     */
    private function writeSegments(
        array $search_results,
        int $id_job,
        SearchQueryParamsStruct $queryParams,
        bool $isHistoryReplay,
        array &$committed,
    ): void {
        $db = $this->getDatabase();

        $revisionNumber = ReviewUtils::sourcePageToRevisionNumber($this->chunk->getSourcePage());
        $project = (new ProjectDao($this->getDatabase()))->findByJobId($id_job);

        if ($project === null) {
            throw new NotFoundException("Project not found for job $id_job");
        }

        // Built once and reused, so every scope below now shares these two instances and whatever
        // per-instance cache state they hold. Safe only because neither call site here passes a
        // TTL: fetchById() below is called without one, so setCacheTTL() is never reached and
        // cacheTTL stays 0. The reads and writes themselves stay inside their own scope, where the
        // original put them.
        $segmentTranslationDao = new SegmentTranslationDao($this->getDatabase());
        $segmentDao = new SegmentDao($this->getDatabase());

        // loop all segments to replace
        foreach ($search_results as $old_translation) {
            // One scope per segment: replace-all writes each match on its own, so a failure on
            // one leaves the ones already committed alone.
            $written = $db->transaction(function () use ($old_translation, $queryParams, $project, $id_job, $isHistoryReplay, $revisionNumber, $segmentTranslationDao, $segmentDao): ?array {
                $versionsHandler = TranslationVersions::getVersionHandlerNewInstance($this->chunk, $this->user, $project, (int)$old_translation->id_segment, $this->getDatabase());
                $segment = $segmentDao->fetchById((int)$old_translation->id_segment, SegmentStruct::class);

                if (
                    $old_translation === null ||
                    $segment === null ||
                    ($queryParams->includeLocked === false && $old_translation->isLocked())) {
                    // Nothing written yet, so there is nothing to undo: leaving the scope normally is
                    // the same empty transaction the rollback used to end.
                    return null;
                }

                // Replace-all never propagates: each matched segment is written on its own, so there is
                // no repetition set to fan out to. The empty result is what the two consumers below
                // require — `storeTranslationEvent()` types `propagation` as non-nullable, and
                // `SetTranslationCommittedEvent`'s `propagated_ids` is read unguarded by
                // `plugins/translated/lib/Features/Translated.php:479` on its way into a Kafka payload,
                // where an empty list is the truthful value and null would be a third state.
                $propagationTotal = PropagationResult::empty();

                if ($isHistoryReplay) {
                    // Undo/redo: the row already holds the exact historical text to restore.
                    $replacedTranslation = Utils::stripBOM((string)($old_translation->translation ?? ''));
                } else {
                    $filter = MateCatFilter::getInstance($this->getFeatureSet(), $this->chunk->source, $this->chunk->target);
                    $originalTranslation = (string)($old_translation->translation ?? '');
                    $replacement = $this->getReplacedSegmentTranslation($originalTranslation, $queryParams);

                    // A replacement that yields the same text is not an edit. Writing it anyway would demote the
                    // segment through getNewStatus() and, on a lower transition, soft-delete its LQA issues via
                    // ReviewedWordCountModel::decreaseCounters() -> flagIssuesToBeDeleted() — discarding review
                    // work on a segment nobody actually changed. Skip it, as the guards above do.
                    if ($replacement === $originalTranslation) {
                        return null;
                    }

                    $replacedTranslation = Utils::stripBOM($filter->fromLayer1ToLayer0($replacement));
                }

                // Setup $new_translation
                $new_translation = new SegmentTranslationStruct();
                $new_translation->id_segment = $old_translation->id_segment;
                $new_translation->id_job = $id_job;
                // Undo/redo restore the exact historical status; forward applies the review ladder. Because
                // all reviewed-word/advancement/pass-fail counters are driven purely by the status
                // transition, restoring the historical status moves the counters back correctly too.
                $new_translation->status = $isHistoryReplay ? (string)$old_translation->status : $this->getNewStatus($old_translation, $revisionNumber);
                $new_translation->time_to_edit = $old_translation->time_to_edit;
                $new_translation->segment_hash = $segment->segment_hash;
                $new_translation->translation = $replacedTranslation;
                $new_translation->serialized_errors_list = $old_translation->serialized_errors_list;
                $new_translation->suggestion_position = $old_translation->suggestion_position;
                $new_translation->warning = $old_translation->warning;
                $new_translation->translation_date = date("Y-m-d H:i:s");

                // commit the transaction
                try {
                    // Save version. saveVersionAndIncrement() sets $new_translation->version_number
                    // (old + 1 when the text changed, else old), so no manual pre-increment is needed here.
                    $versionsHandler->saveVersionAndIncrement($new_translation, $old_translation);

                    // Write the translation row first, then persist the version/review event, mirroring
                    // SetTranslationController. Keeping storeTranslationEvent inside this try means a
                    // handler failure rolls back the whole segment instead of abandoning the open
                    // transaction (which previously skipped both the event and the translation write).
                    $segmentTranslationDao->updateTranslationAndStatusAndDate($new_translation);

                    // preSetTranslationCommitted
                    $versionsHandler->storeTranslationEvent(
                        new StoreTranslationEventParams(
                            $new_translation,
                            $old_translation,
                            $propagationTotal,
                            $this->chunk,
                            $this->user,
                            $this->chunk->getSourcePage(),
                            $this->featureSet,
                            $project,
                            isAReplaceAllEvent: true
                        )
                    );
                } catch (Exception $e) {
                    $this->logger->debug("Lock: Transaction Aborted. " . $e->getMessage());

                    // Re-thrown rather than rolled back: the scope aborts on the way out and re-throws
                    // this, so the segment's writes disappear with it.
                    throw new RuntimeException("A fatal error occurred during saving of segments");
                }

                return [$new_translation, $propagationTotal, $segment];
            });

            if ($written === null) {
                continue;
            }

            [$new_translation, $propagationTotal, $segment] = $written;
            $committed[] = $old_translation;

            // setTranslationCommitted
            try {
                $this->featureSet->dispatch(new SetTranslationCommittedEvent([
                    'translation' => $new_translation,
                    'old_translation' => $old_translation,
                    'propagated_ids' => $propagationTotal->propagatedIds,
                    'chunk' => $this->chunk,
                    'segment' => $segment,
                    'user' => $this->user,
                    'source_page_code' => $this->chunk->getSourcePage()
                ], $this->user));
            } catch (Exception $e) {
                $this->logger->debug("Exception in setTranslationCommitted callback . " . $e->getMessage() . "\n" . $e->getTraceAsString());

                throw new RuntimeException("Exception in setTranslationCommitted callback");
            }
        }

        // Refresh chunk completion once for the whole batch (mirrors SetTranslationController): the
        // per-segment SetTranslationCommittedEvent above does not update ProjectCompletion's
        // chunk_completion tracking — PostAddSegmentTranslationEvent does. Only emit it when at least
        // one segment was committed. Applies to undo/redo replays too, which also change statuses.
        if (!empty($committed)) {
            $this->featureSet->dispatch(new PostAddSegmentTranslationEvent([
                'chunk' => $this->chunk,
                'is_review' => $this->chunk->isReview(),
                'logged_user' => $this->user,
            ]));
        }
    }

    /**
     * @param array<int, array<string, mixed>> $search_results
     * @param int $id_job
     * @param SearchQueryParamsStruct $queryParams
     * @param bool $isHistoryReplay
     *
     * @return array<int, SegmentTranslationStruct> the rows the undo committed
     * @throws NotFoundException
     * @throws ReflectionException
     * @throws TypeError
     * @throws Exception
     * @throws Throwable see updateSegments()
     */
    private function undoSegments(
        array $search_results,
        int $id_job,
        SearchQueryParamsStruct $queryParams,
        bool $isHistoryReplay = false
    ): array {
        // One read per job instead of one per row. The rows carry their own id_job — a replace
        // event records the job it was applied to — so they are grouped by job and each group read
        // with its own id list. Indexing on the PAIR keeps a segment id that appears under a
        // foreign job from matching this job's row, which is what the per-row lookup guaranteed.
        $byJob = [];
        foreach ($search_results as $tRow) {
            $byJob[(int)$tRow['id_job']][] = (int)$tRow['id_segment'];
        }

        $currentByPair = [];
        foreach ($byJob as $jobId => $segmentIds) {
            foreach ($this->batchLoadTranslations($segmentIds, $jobId) as $translation) {
                $currentByPair[$jobId . ':' . (int)$translation->id_segment] = $translation;
            }
        }

        $result = [];
        foreach ($search_results as $tRow) {
            $currentTranslation = $currentByPair[(int)$tRow['id_job'] . ':' . (int)$tRow['id_segment']] ?? null;
            if (empty($currentTranslation)) {
                continue;
            }

            // A replace event only stores what an undo has to put back: the text and the status the
            // segment had before the replacement. Everything else the writer and the event consumers
            // read off this struct still has to be the live one - version_number and the locked flag
            // for TranslationEvent, time_to_edit and the QA fields for the update - so the historical
            // values are hydrated on top of the current row instead of replacing it.
            $result[] = new SegmentTranslationStruct(
                array_merge(
                    $currentTranslation->toArray(),
                    [
                        'translation' => $tRow['translation'],
                        'status' => $tRow['status'],
                    ]
                )
            );
        }
        return $this->updateSegments($result, $id_job, $queryParams, $isHistoryReplay);
    }

    /**
     * @param SegmentTranslationStruct $translationStruct
     * @param int|null $revisionNumber
     * @return string
     */
    private function getNewStatus(SegmentTranslationStruct $translationStruct, ?int $revisionNumber = null): string
    {
        // A replace-all is an automated, unseen change, so the segment must be re-reviewed: it is
        // demoted, never higher than the actor's ceiling and never higher than its own current tier (a
        // replace can only demote, never promote). The actor is identified by $revisionNumber:
        // null = translator, 1 = R1, 2 = R2.
        //
        //   ceiling:
        //     translator -> DRAFT, every reviewer (R1 and R2 alike) -> TRANSLATED, meaning the segment
        //     goes back to the revision queue whichever pass performed the replacement.
        //   result = min(currentTier, ceilingTier), mapped back to a status:
        //     translator:  APPROVED2/APPROVED/TRANSLATED -> DRAFT
        //     R1 and R2:   APPROVED2/APPROVED/TRANSLATED -> TRANSLATED
        $tierOfStatus = [
            TranslationStatus::STATUS_NEW => 0,
            TranslationStatus::STATUS_DRAFT => 0,
            TranslationStatus::STATUS_REJECTED => 0,
            TranslationStatus::STATUS_TRANSLATED => 1,
            TranslationStatus::STATUS_APPROVED => 2,
            TranslationStatus::STATUS_APPROVED2 => 3,
        ];
        $statusOfTier = [
            0 => TranslationStatus::STATUS_DRAFT,
            1 => TranslationStatus::STATUS_TRANSLATED,
        ];

        // Any reviewer level collapses to the same ceiling, so the tier is capped at 1.
        $ceilingTier = max(0, min(1, $revisionNumber ?? 0));
        $currentTier = $tierOfStatus[$translationStruct->status] ?? 0;

        return $statusOfTier[min($currentTier, $ceilingTier)];
    }

    /**
     * @param string $translation
     * @param SearchQueryParamsStruct $queryParams
     * @return string
     */
    private function getReplacedSegmentTranslation(string $translation, SearchQueryParamsStruct $queryParams): string
    {
        $replacedSegmentTranslation = WholeTextFinder::findAndReplace(
            $translation,
            $queryParams->target ?? '',
            $queryParams->replacement ?? '',
            true,
            $queryParams->isExactMatchRequested,
            $queryParams->isMatchCaseRequested,
            true
        );

        return (!empty($replacedSegmentTranslation)) ? $replacedSegmentTranslation['replacement'] : $translation;
    }

    /**
     * @param SegmentTranslationStruct $old_translation
     *
     * @throws DomainException
     * @throws TypeError
     * @throws Exception
     */
    private function saveReplacementEvent(string $replace_version, SegmentTranslationStruct $old_translation, ReplaceHistory $srh, SearchQueryParamsStruct $queryParams): void
    {
        $event = new ReplaceEventStruct();
        $event->replace_version = $replace_version;
        $event->id_segment = $old_translation->id_segment;
        $event->id_job = $queryParams['job'];
        $event->job_password = $queryParams['password'];
        $event->source = $queryParams['source'];
        // A search by source alone carries no target term, and the event types it as a plain string.
        $event->target = (string)($queryParams['target'] ?? '');
        $event->replacement = $queryParams['replacement'];
        $event->translation_before_replacement = $old_translation->translation;
        $event->translation_after_replacement = $this->getReplacedSegmentTranslation((string)($old_translation->translation ?? ''), $queryParams);
        $event->status = $old_translation->status;

        $srh->save($event);
        // NOTE: the undo-cursor advance moved to updateSegments(), once after the batch loop, so
        // the whole replace-all lands atomically in history. See updateSegments().

        $this->logger->debug('Replacement event for segment #' . $old_translation->id_segment . ' correctly saved.');
    }
}
