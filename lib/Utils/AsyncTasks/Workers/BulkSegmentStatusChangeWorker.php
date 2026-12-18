<?php

namespace Utils\AsyncTasks\Workers;

use Exception;
use Model\DataAccess\IDatabase;
use Model\FeaturesBase\FeatureCodes;
use Model\FeaturesBase\FeatureSet;
use Model\Jobs\JobStruct;
use Model\LQA\ChunkReviewDao;
use Model\Projects\ProjectDao;
use Model\Segments\SegmentDao;
use Model\Translations\SegmentTranslationDao;
use Model\Translations\SegmentTranslationStruct;
use Model\Users\UserDao;
use Model\Users\UserStruct;
use Plugins\Features\ReviewExtended\BatchReviewProcessor;
use Plugins\Features\TranslationEvents\Model\TranslationEvent;
use Plugins\Features\TranslationEvents\Model\TranslationEventDao;
use Plugins\Features\TranslationEvents\TranslationEventsHandler;
use ReflectionException;
use Throwable;
use TypeError;
use Utils\ActiveMQ\AMQHandler;
use Utils\ActiveMQ\BulkActionCompletedMessage;
use Utils\ActiveMQ\NotificationContext;
use Utils\ActiveMQ\SegmentsUpdatedMessage;
use Utils\ActiveMQ\SocketActor;
use Utils\Logger\MatecatLogger;
use Utils\TaskRunner\Commons\AbstractElement;
use Utils\TaskRunner\Commons\AbstractWorker;
use Utils\TaskRunner\Commons\QueueElement;
use Utils\TaskRunner\Exceptions\EndQueueException;

class BulkSegmentStatusChangeWorker extends AbstractWorker
{
    protected int $maxRequeueNum = 3;

    private UserDao $userDao;

    /**
     * @throws ReflectionException
     */
    public function __construct(AMQHandler $queueHandler, IDatabase $database, ?UserDao $userDao = null, ?MatecatLogger $logger = null)
    {
        parent::__construct($queueHandler, $database, $logger);
        $this->userDao = $userDao ?? new UserDao($this->database);
    }

    /**
     * @param AbstractElement $queueElement
     *
     * @return void
     * @throws ReflectionException
     * @throws EndQueueException
     * @throws Exception
     * @throws TypeError
     * @throws Throwable the write runs inside a transaction scope, which aborts the transaction on
     *                   any throw and re-throws the original, whatever its type
     */
    public function process(AbstractElement $queueElement): void
    {
        if (!$queueElement instanceof QueueElement) {
            return;
        }

        $this->_checkForReQueueEnd($queueElement);
        $this->_checkDatabaseConnection();
        $this->logger->debug('data: ' . var_export($queueElement->params->toArray(), true));

        $params = $queueElement->params->toArray();

        $chunk = $this->createJobStruct($params['chunk']);
        $status = $params['destination_status'];
        $client_id = $params['client_id'];
        // Absent from a message enqueued before the editor sent one.
        $requestId = is_string($params['request_id'] ?? null) ? $params['request_id'] : null;
        // The enqueuing controller is authenticated, so the row exists at publish time; it can only
        // be gone if the account was deleted while the message sat in the queue. Fail the message
        // instead of carrying on unattributed — every chunk-review update below is booked to this
        // user, and a null actor used to surface downstream as user 0.
        $user = $this->userDao->getByUid($params['id_user']);
        if ($user === null) {
            throw new EndQueueException('Cannot resolve the user ' . $params['id_user'] . ' that enqueued this bulk status change', -1);
        }

        // The phase is decided by the credential the enqueuing request authenticated with and travels
        // in the message. A message published before this key existed must not fall back to the
        // translate page: it would book its revision events to the wrong phase, so it fails instead.
        if (!isset($params['source_page'])) {
            throw new EndQueueException('Missing the source_page of this bulk status change', -1);
        }
        $source_page = (int)$params['source_page'];

        // The ids actually written: a requested id with no row in this chunk is not one of them.
        $writtenIds = $this->database->transaction(function () use ($chunk, $params, $status, $user, $source_page): array {
            $segmentTranslationDao = new SegmentTranslationDao($this->database);

            $project = $chunk->getProject(new ProjectDao($this->database));
            $featureSet = FeatureSet::forProject($project, $this->database);

            $batchEventCreator = $this->createTranslationEventsHandler($chunk);
            $batchEventCreator->setFeatureSet($featureSet);
            $batchEventCreator->setProject($project);

            $old_translations = $segmentTranslationDao->getAllSegmentsByIdListAndJobId($params['segment_ids'], (int)$chunk->id);

            $new_translations = [];

            if (empty($old_translations)) {
                // Nothing to change. Returning leaves an empty transaction for the scope to close;
                // the bare return that used to sit here walked out with it still open, and a worker
                // keeps its connection for the next message on the queue.
                return [];
            }

            foreach ($old_translations as $old_translation) {
                $new_translation = clone $old_translation;
                $new_translation->status = $status;
                $new_translation->translation_date = date("Y-m-d H:i:s");

                $new_translations[] = $new_translation;

                if ($featureSet->hasFeature(FeatureCodes::TRANSLATION_VERSIONS)) {
                    try {
                        $segmentTranslationEvent = $this->createTranslationEvent($old_translation, $new_translation, $user, $source_page);
                    } catch (Exception $e) {
                        throw new EndQueueException($e->getMessage(), $e->getCode(), $e);
                    }

                    $batchEventCreator->addEvent($segmentTranslationEvent);
                }
            }

            $segmentTranslationDao->updateTranslationAndStatusAndDateByList($new_translations);

            $batchEventCreator->save(new BatchReviewProcessor(new ChunkReviewDao($this->database), $user));

            $this->logger->debug('completed');

            return array_column($new_translations, 'id_segment');
        });

        // NotificationContext takes ?string, and these files coerce scalars: the cast only documents it.
        // @infection-ignore CastString
        $clientId = $client_id ? (string)$client_id : null;

        if ($writtenIds !== []) {
            // A chunk read back from the database always has its id; the cast only narrows ?int.
            // @infection-ignore CastInt
            $this->segmentsUpdatedNotifier()->notify(
                (int)$chunk->id,
                SegmentsUpdatedMessage::ACTION_BULK_STATUS_CHANGE,
                $writtenIds,
                new NotificationContext($clientId, SocketActor::fromUser($user)),
            );
        }

        // Sent on every completion, a no-op included, so a tab waiting for the write to land is
        // always released. The per-client message below predates it: it keeps its shape and carries
        // the written ids too.
        $this->publishCompletion(BulkActionCompletedMessage::build(
            $chunk,
            BulkActionCompletedMessage::ACTION_BULK_STATUS_CHANGE,
            $writtenIds,
            $status,
            $clientId,
            $requestId,
        ));

        if ($writtenIds === [] || !$client_id) {
            return;
        }

        $this->publishToNodeJsClients([
            '_type' => 'bulk_segment_status_change',
            'data' => [
                'id_job' => $chunk->id,
                'id_client' => $client_id,
                'payload' => [
                    'segment_ids' => $writtenIds,
                    'status' => $status,
                ],
            ],
        ]);
    }

    /**
     * @param array<string, mixed> $params
     */
    protected function createJobStruct(array $params): JobStruct
    {
        return new JobStruct($params);
    }

    protected function createTranslationEventsHandler(JobStruct $chunk): TranslationEventsHandler
    {
        return new TranslationEventsHandler($chunk, new TranslationEventDao($this->database));
    }

    /**
     * @throws Exception
     */
    protected function createTranslationEvent(
        SegmentTranslationStruct $oldTranslation,
        SegmentTranslationStruct $newTranslation,
        ?UserStruct $user,
        int $sourcePage
    ): TranslationEvent {
        return new TranslationEvent(
            $oldTranslation,
            $newTranslation,
            $user,
            $sourcePage,
            null,
            new TranslationEventDao($this->database),
            new SegmentDao($this->database)
        );
    }

}
