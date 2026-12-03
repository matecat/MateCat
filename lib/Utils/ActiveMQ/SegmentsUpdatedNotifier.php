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

    /** @var array<int, array{0: FeatureSet, 1: bool}> the project-level renderer settings, per project */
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
        $segmentIds = array_values(array_unique(array_map('intval', $segmentIds)));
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
            $this->logger->error('Failed to notify the segments update: ' . $e->getMessage(), [
                'action' => $action,
                'id_job' => $idJob,
            ]);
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
                $this->logger->error('Failed to publish a segments update batch: ' . $e->getMessage(), [
                    'action' => $action,
                    'id_job' => $chunk->id,
                    'batch' => $i + 1,
                ]);
            }
        }
    }

    /**
     * The chunks of the job, first segment first.
     *
     * @return list<JobStruct>
     * @throws Exception
     */
    protected function loadChunks(int $idJob): array
    {
        return array_values((new JobDao($this->database))->getNotDeletedById($idJob));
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
     */
    protected function readCommitted(JobStruct $chunk, array $ids): array
    {
        /** @var array{0: string, 1: list<SegmentUIStruct>} */
        return $this->database->transaction(function () use ($chunk, $ids): array {
            $asOf = DatabaseClock::now($this->database);

            $rows = [];
            $dao = new SegmentDao($this->database);
            foreach (array_chunk($ids, self::BATCH_SIZE) as $idsBatch) {
                array_push($rows, ...$dao->getForNotification($chunk, $idsBatch));
            }

            return [$asOf, $rows];
        });
    }

    /**
     * Every chunk of a job shares the project's features and ICU flag; only the custom handlers are
     * keyed by the chunk's password.
     *
     * @throws Exception
     */
    protected function createRenderer(JobStruct $chunk): SegmentRenderer
    {
        $project = $chunk->getProject(new ProjectDao($this->database));
        $idProject = (int)$project->id;

        [$featureSet, $icuEnabled] = $this->projectSettings[$idProject] ??= [
            FeatureSet::forProject($project, $this->database),
            (new ProjectMetadataDao($this->database))->isIcuEnabled($idProject),
        ];

        return new SegmentRenderer(
            $featureSet,
            $chunk,
            $icuEnabled,
            (new JobMetadataDao($this->database))->getSubfilteringCustomHandlers((int)$chunk->id, (string)$chunk->password),
        );
    }

    /**
     * Assigns every id to the chunk whose segment range holds it. A replace all on the whole job
     * and its undo write across chunks, and each chunk has its own room.
     *
     * @param list<JobStruct> $chunks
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
            'sid' => (int)$seg->sid,
            'status' => $seg->status,
            'translation' => $seg->translation,
            'version_number' => (int)$seg->version_number,
            'locked' => (bool)$seg->locked,
            'warning' => (bool)$seg->warning,
            'autopropagated_from' => (int)$seg->autopropagated_from,
            'target_chunk_lengths' => $seg->target_chunk_lengths,
        ];
    }
}
