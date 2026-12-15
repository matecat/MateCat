<?php

namespace Utils\ActiveMQ;

use Closure;
use Exception;
use Model\DataAccess\IDatabase;
use Model\FeaturesBase\FeatureSet;
use Model\Jobs\JobDao;
use Model\Jobs\JobStruct;
use Model\Jobs\MetadataDao as JobMetadataDao;
use Model\Projects\MetadataDao as ProjectMetadataDao;
use Model\Projects\ProjectDao;
use Model\Segments\SegmentDao;
use Model\Segments\SegmentRenderer;
use Model\Segments\SegmentUIStruct;
use PDOException;
use Plugins\Features\TranslationEvents\Model\TranslationEventDao;
use Throwable;
use Utils\Logger\MatecatLogger;
use Utils\Tools\Utils;

/**
 * Tells every tab open on a chunk the committed state of segments whose status or content just
 * changed. Every writer of what the editor shows goes through here, so a save, a bulk approve and a
 * replace all look the same to the browser: a `segments_updated` message carrying the segments as
 * get-segments renders them.
 *
 * The writer passes only the segment ids. The notifier reads the rows back, so the message always
 * shows what is in the database, whoever wrote it and however.
 *
 * A notification is a best-effort live update: a failure is logged, never thrown, because the
 * write is already saved and a tab that misses the message reads the right state on its next load.
 */
class SegmentsUpdatedNotifier
{
    public const int BATCH_SIZE = 100;

    /**
     * @param Closure(array<string, mixed>): void $publish sends one message to the socket queue
     */
    public function __construct(
        protected readonly IDatabase $database,
        private readonly Closure $publish,
        private readonly MatecatLogger $logger,
    ) {
    }

    /**
     * How many projects' settings the notifier keeps. A worker keeps its notifier for its whole life,
     * so a cache of every project it ever saw would only grow; TM analysis interleaves the segments of
     * the projects it analyses at once, so a single entry would be rebuilt at every turn.
     */
    protected const int PROJECT_SETTINGS_CACHE_SIZE = 8;

    /**
     * How long, in seconds, a project's settings are reused. The worker outlives any change to a
     * project's features or ICU flag, so an entry must expire rather than wait to be pushed out.
     */
    protected const int PROJECT_SETTINGS_TTL = 60;

    /** @var array<int, array{0: FeatureSet, 1: bool, 2: int}> the project-level renderer settings and their expiry, per project, oldest first */
    private array $projectSettings = [];

    /**
     * Inside a transaction the rows are not committed yet, so the notification waits for the commit
     * and is dropped on rollback: a tab must never show a state that never existed.
     *
     * @param int $idJob the job the segments belong to; they may span several of its chunks
     * @param string $action one of the SegmentsUpdatedMessage::ACTION_* constants
     * @param array<int|string> $segmentIds the segments the action wrote
     * @param NotificationContext $context the tab and the user that made the change; empty for the system
     */
    public function notify(int $idJob, string $action, array $segmentIds, NotificationContext $context = new NotificationContext()): void
    {
        // array_flip drops the duplicates; array_keys turns what is left back into a list.
        $segmentIds = array_keys(array_flip(array_map('intval', $segmentIds)));
        if ($segmentIds === []) {
            return;
        }

        try {
            $this->database->onCommit(fn() => $this->send($idJob, $action, $segmentIds, $context));
        } catch (PDOException $e) {
            $this->logger->error('Failed to schedule the segments update: ' . $e->getMessage(), ['action' => $action, 'id_job' => $idJob]);
        }
    }

    /**
     * @param list<int> $segmentIds
     */
    private function send(int $idJob, string $action, array $segmentIds, NotificationContext $context): void
    {
        try {
            $actionId = Utils::uuid4();
            $origin = ClientOrigin::fromClientId($context->clientId);

            foreach ($this->groupByChunk($this->loadChunks($idJob), $segmentIds) as [$chunk, $ids]) {
                $this->notifyChunk($chunk, $action, $actionId, $ids, $origin, $context->actor);
            }
        } catch (Throwable $e) {
            $this->logger->error('Failed to notify the segments update: ' . $e->getMessage(), ['action' => $action, 'id_job' => $idJob]);
        }
    }

    /**
     * @param list<int> $ids
     *
     * @throws Exception
     */
    private function notifyChunk(JobStruct $chunk, string $action, string $actionId, array $ids, ?string $origin, ?SocketActor $actor): void
    {
        [$asOf, $rows] = $this->readCommitted($chunk, $ids);
        if ($rows === []) {
            return;
        }

        $renderer = $this->createRenderer($chunk);
        $segments = array_map(fn(SegmentUIStruct $row): array => self::toPayload($renderer->render($row)), $rows);

        $batches = array_chunk($segments, self::BATCH_SIZE);
        $total = count($batches);

        foreach ($batches as $i => $batch) {
            try {
                ($this->publish)(SegmentsUpdatedMessage::build(
                    $chunk,
                    $action,
                    $actionId,
                    $i + 1,
                    $total,
                    $origin,
                    $actor,
                    $asOf,
                    $batch,
                ));
            } catch (Throwable $e) {
                $this->logger->error('Failed to publish a segments update batch: ' . $e->getMessage(), ['action' => $action, 'id_job' => $chunk->id, 'batch' => $i + 1]);
            }
        }
    }

    /**
     * The chunks of the job, first segment first. A test seam, overridden by
     * InMemorySegmentsUpdatedNotifier.
     *
     * @return array<JobStruct>
     * @throws Exception
     * @infection-ignore ProtectedVisibility
     */
    protected function loadChunks(int $idJob): array
    {
        return (new JobDao($this->database))->getNotDeletedById($idJob);
    }

    /**
     * Reads the committed rows and the database clock in one transaction: the transaction sends the
     * read to the primary, which has seen the commit, and the clock is read in the same snapshot as
     * the rows, so `as_of` is when this state was true.
     *
     * @param list<int> $ids
     *
     * @return array{0: string, 1: list<SegmentUIStruct>}
     * @throws Exception
     * A test seam, overridden by InMemorySegmentsUpdatedNotifier.
     * @infection-ignore ProtectedVisibility
     */
    protected function readCommitted(JobStruct $chunk, array $ids): array
    {
        /** @var array{0: string, 1: list<SegmentUIStruct>} */
        return $this->database->transaction(function () use ($chunk, $ids): array {
            $asOf = DatabaseClock::now($this->database);

            $rows = [];
            $dao = new SegmentDao($this->database);
            $events = new TranslationEventDao($this->database);
            foreach (array_chunk($ids, self::BATCH_SIZE) as $idsBatch) {
                // The revision phase decides the R1/R2 colour, as in get-segments.
                // A loaded chunk always has its id; the cast only narrows ?int.
                // @infection-ignore CastInt
                $revisionNumbers = $events->getLatestRevisionNumbers((int)$chunk->id, $idsBatch);
                foreach ($dao->getForNotification($chunk, $idsBatch) as $row) {
                    $row->revision_number = $revisionNumbers[$row->sid] ?? null;
                    $rows[] = $row;
                }
            }

            return [$asOf, $rows];
        });
    }

    /**
     * Every chunk of a job shares the project's features and ICU flag; only the custom handlers are
     * keyed by the chunk's password.
     *
     * @throws Exception
     * A test seam, overridden by InMemorySegmentsUpdatedNotifier.
     * @infection-ignore ProtectedVisibility
     */
    protected function createRenderer(JobStruct $chunk): SegmentRenderer
    {
        $project = $chunk->getProject(new ProjectDao($this->database));
        // A loaded project always has its id; the cast only narrows ?int.
        // @infection-ignore CastInt
        $idProject = (int)$project->id;

        $cached = $this->projectSettings[$idProject] ?? null;
        if ($cached === null || $cached[2] <= time()) {
            // Re-added at the end, so a refreshed project is the newest.
            unset($this->projectSettings[$idProject]);
            if (count($this->projectSettings) >= static::PROJECT_SETTINGS_CACHE_SIZE) {
                unset($this->projectSettings[array_key_first($this->projectSettings)]);
            }
            $this->projectSettings[$idProject] = [
                FeatureSet::forProject($project, $this->database),
                (new ProjectMetadataDao($this->database))->isIcuEnabled($idProject),
                time() + static::PROJECT_SETTINGS_TTL,
            ];
        }
        [$featureSet, $icuEnabled] = $this->projectSettings[$idProject];

        // A loaded chunk always has its id and password; the casts only narrow.
        // @infection-ignore CastInt,CastString
        return new SegmentRenderer(
            $featureSet,
            $chunk,
            $icuEnabled,
            (new JobMetadataDao($this->database))->getSubfilteringCustomHandlers((int)$chunk->id, (string)$chunk->password),
        );
    }

    /**
     * Assigns every id to the chunk whose segment range holds it. A replace all on the whole job
     * and its undo write across chunks, and each message names the chunk its segments belong to.
     *
     * @param array<JobStruct> $chunks
     * @param list<int> $segmentIds
     *
     * @return list<array{0: JobStruct, 1: list<int>}>
     */
    private function groupByChunk(array $chunks, array $segmentIds): array
    {
        $groups = [];
        foreach ($chunks as $chunk) {
            $ids = array_values(array_filter(
                $segmentIds,
                static fn(int $id): bool => $id >= $chunk->job_first_segment && $id <= $chunk->job_last_segment
            ));
            if ($ids !== []) {
                $groups[] = [$chunk, $ids];
            }
        }

        return $groups;
    }

    /**
     * The fields of a segment's status and content, as get-segments returns them.
     *
     * @return array<string, mixed>
     */
    private static function toPayload(SegmentUIStruct $seg): array
    {
        return [
            // A string, as SegmentUIStruct holds it: the editor keys the parts of a split segment as
            // "<sid>-<n>", so it compares strings.
            'sid' => $seg->sid,
            'status' => $seg->status,
            'translation' => $seg->translation,
            'version_number' => $seg->version_number,
            'revision_number' => $seg->revision_number,
            'locked' => $seg->locked,
            'warning' => $seg->warning,
            'autopropagated_from' => $seg->autopropagated_from,
            'target_chunk_lengths' => $seg->target_chunk_lengths,
        ];
    }
}
