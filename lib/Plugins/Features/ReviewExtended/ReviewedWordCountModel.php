<?php
/**
 * Created by PhpStorm.
 * User: fregini
 * Date: 1/24/16
 * Time: 10:21 AM
 */

namespace Plugins\Features\ReviewExtended;

use Exception;
use Model\DataAccess\IDatabase;
use Model\FeaturesBase\FeatureSet;
use Model\FeaturesBase\Hook\Event\Filter\FilterRevisionChangeNotificationListEvent;
use Model\Jobs\JobStruct;
use Model\LQA\ChunkReviewStruct;
use Model\LQA\EntryCommentDao;
use Model\LQA\EntryCommentStruct;
use Model\LQA\EntryDao;
use Model\LQA\EntryStruct;
use Model\Projects\ProjectDao;
use Model\Projects\ProjectStruct;
use Model\Segments\SegmentStruct;
use Model\Users\UserDao;
use Model\WordCount\CounterModel;
use PDOException;
use Plugins\Features\ReviewExtended\Email\RevisionChangedNotificationEmail;
use Plugins\Features\TranslationEvents\Model\TranslationEvent;
use Plugins\Features\TranslationEvents\Model\TranslationEventDao;
use Plugins\Features\TranslationEvents\Model\TranslationEventStruct;
use ReflectionException;
use RuntimeException;
use Stomp\Exception\ConnectionException;
use TypeError;
use Utils\ActiveMQ\AMQHandler;
use Utils\ActiveMQ\SegmentIssuesUpdatedMessage;
use Utils\ActiveMQ\NotificationContext;
use Utils\ActiveMQ\SegmentIssuesUpdatedPublisher;
use Utils\ActiveMQ\SocketActor;
use Utils\ActiveMQ\SocketQueue;
use Utils\Logger\LoggerFactory;
use Utils\Tools\Utils;
use Utils\Url\CanonicalRoutes;

class ReviewedWordCountModel implements IReviewedWordCountModel
{

    /**
     * @var TranslationEvent
     */
    protected TranslationEvent $_event;

    protected JobStruct $_chunk;

    protected ProjectStruct $_project;

    protected SegmentStruct $_segment;

    /**
     * @var ChunkReviewStruct[]
     */
    protected array $_chunkReviews;

    /**
     * @var int[]
     */
    protected array $_sourcePagesWithFinalRevisions;

    /**
     * @var TranslationEventStruct[]
     */
    private array $_finalRevisions;
    /**
     * @var CounterModel
     */
    private CounterModel $_jobWordCounter;

    private IDatabase $_database;

    /**
     * @param ChunkReviewStruct[] $chunkReviews
     *
     * @throws ReflectionException
     * @throws RuntimeException
     * @throws Exception
     */
    public function __construct(TranslationEvent $event, CounterModel $jobWordCounter, array $chunkReviews, IDatabase $database)
    {
        $this->_database = $database;
        $this->_event = $event;
        $this->_chunkReviews = $chunkReviews;

        $chunk = $event->getChunk();
        if ($chunk === null) {
            throw new RuntimeException('Chunk is required for ReviewedWordCountModel');
        }
        $this->_chunk = $chunk;
        $this->_project = $this->_chunk->getProject(new ProjectDao($this->_database));

        $segment = $event->getSegmentStruct();
        if ($segment === null) {
            throw new RuntimeException('Segment is required for ReviewedWordCountModel');
        }
        $this->_segment = $segment;

        $this->_jobWordCounter = $jobWordCounter;

        $this->_finalRevisions = (new TranslationEventDao($this->_database))->getAllFinalRevisionsForSegment(
            $this->_chunk->id ?? throw new RuntimeException('Chunk id is required'),
            $this->_segment->id
        );

        $this->_sourcePagesWithFinalRevisions = array_map(function (TranslationEventStruct $event) {
            return $event->source_page;
        }, $this->_finalRevisions);
    }

    /**
     * @return TranslationEvent
     */
    public function getEvent(): TranslationEvent
    {
        return $this->_event;
    }

    /**
     * @param ChunkReviewStruct $chunkReview
     *
     * @return bool
     */
    private function aFinalRevisionExistsForThisChunk(ChunkReviewStruct $chunkReview): bool
    {
        return in_array($chunkReview->source_page, $this->_sourcePagesWithFinalRevisions);
    }

    /**
     * @param ChunkReviewStruct $chunkReview
     *
     * @return void
     * @throws Exception
     */
    private function decreaseCounters(ChunkReviewStruct $chunkReview): void
    {
        // A replace-all leaves this phase's review accounting alone entirely. The issues and the
        // penalty_points cached from them have to move as one unit: dropping the points while the
        // qa_entries rows survive — or the reverse — is exactly the drift #4690 was merged to stop.
        // So the guard wraps the whole block rather than individual lines.
        if (!$this->_event->isAReplaceAllEvent()) {
            // when downgrading a revision to translation, the issues must be removed (from R1, R2 or both)
            $this->flagIssuesToBeDeleted($chunkReview->source_page);
            $chunkReview->penalty_points -= $this->getPenaltyPointsForSourcePage($chunkReview->source_page);
            $chunkReview->reviewed_words_count -= $this->_segment->raw_word_count;
            $this->_event->setFinalRevisionToRemove($chunkReview->source_page);
        }

        $this->_event->setChunkReviewForPassFailUpdate($chunkReview);
    }

    /**
     * @throws Exception
     */
    private function increaseCountersButCheckForFinalRevision(ChunkReviewStruct $chunkReview): void
    {
        // A replace-all is not review work — nobody read the segment — so neither branch below may run
        // for it. Both are harmful here. The first credits the words while the final revision they are
        // meant to represent is not reliably written, which is how the counter drifts above the flagged
        // truth. The second moves an existing final-revision flag onto the demoting event, so the later
        // genuine review of that segment finds a flag already present and counts zero. Denying the flag
        // explicitly keeps that decision here instead of leaving it to whichever path writes it.
        if ($this->_event->isAReplaceAllEvent()) {
            $this->_event->setRevisionFlagAllowed(false);
            $this->_event->setChunkReviewForPassFailUpdate($chunkReview);

            return;
        }

        // There is a change status to this review, we must check if is the first time it happens;
        // in that case, we must add the reviewed word count
        if (!$this->aFinalRevisionExistsForThisChunk($chunkReview)) {
            $chunkReview->reviewed_words_count += $this->_segment->raw_word_count;
        } else {
            $this->_event->setFinalRevisionToRemove($chunkReview->source_page); // remove the previous final flag to allow the new one
        }

        // in this case, the tte is added by definition
        $chunkReview->total_tte += $this->_event->getTranslationEventStruct()->time_to_edit;

        $this->_event->setChunkReviewForPassFailUpdate($chunkReview);
    }

    /**
     * Rules
     *
     * All progress counts of reviewed words in R1 and R2 no longer take into account the concept of pre-translation and are updated as follows:
     *
     * 1. Based on the change of status
     * 2. Upon pressing the "APPROVE" button, when modifying a segment in the same status or accepting the segment without changes
     *    - After the first modification or acceptance, the count does not increase further unless there is a change of status
     * 3. For unmodified locked segments, the progress is not counted unless there is a change of status (no acceptance counts)
     *
     * @throws Exception
     */
    public function evaluateChunkReviewEventTransitions(): void
    {
        if ($this->_event->isChangingStatus()) {
            $this->_jobWordCounter->setOldStatus($this->_event->getOldTranslation()->status);
            $this->_jobWordCounter->setNewStatus($this->_event->getWantedTranslation()->status);
            $this->_jobWordCounter->setUpdatedValues($this->_event->getOldTranslation()->eq_word_count ?? 0.0, $this->_segment->raw_word_count);
        }

        // populate structs for current segment and propagations
        // we are iterating on ALL the revision levels (chunks)
        for ($i = 0; $i < count($this->_chunkReviews); $i++) {
            // build a new ChunkReviewStruct for partials
            $chunkReview = new ChunkReviewStruct();
            $chunkReview->id = $this->_chunkReviews[$i]->id;
            $chunkReview->id_project = $this->_chunkReviews[$i]->id_project;
            $chunkReview->id_job = $this->_chunkReviews[$i]->id_job;
            $chunkReview->password = $this->_chunkReviews[$i]->password;
            $chunkReview->review_password = $this->_chunkReviews[$i]->review_password;
            $chunkReview->source_page = $this->_chunkReviews[$i]->source_page;

            if ($this->_event->isADraftChange()) {
                continue;
            } elseif ($this->_event->isChangingStatus()) {
                if ($this->_event->currentEventIsOnThisChunk($chunkReview)) {
                    // There is a change status to this review, we must check if is the first time it happens;
                    // in that case, we must add the reviewed word count
                    // otherwise remove the previous final flag to allow the new one
                    $this->increaseCountersButCheckForFinalRevision($chunkReview);
                } elseif (
                    $this->aFinalRevisionExistsForThisChunk($chunkReview)
                    && $this->_event->isLowerTransition()
                ) {  // check for lower transition, we want to not decrement when upgrading statuses

                    // This case fits any chunkReview record when an event exists on it.
                    // Whenever a revision is lower reviewed, we expect the upper revisions to be invalidated.
                    // The value of the revised words is subtracted from the higher revision and added to the lower one (in the previous conditional branch).
                    //
                    // Moreover,
                    // When a segment goes from R2 to T with an event existing in R1,
                    // R2 and R1 will pass inside this branch, and they will be decreased.
                    //
                    // This segment already has been in R1 revision state
                    // reviewed words are discounted from R1
                    $this->decreaseCounters($chunkReview);
                }
            } elseif ($this->_event->isLocked()) {
                if (
                    // This case happens because a locked segment can already carry the status its acceptance sets.
                    // All can pass except unmodified locked segments
                    // Rule 3:
                    //   3. For unmodified locked segments, the progress is not counted unless there is a change of status (acceptance doesn't count)
                    !$this->_event->isUnModifiedLocked() &&
                    $this->_event->currentEventIsOnThisChunk($chunkReview)
                ) {
                    // There is a locked segment acceptance with or without modifications in the same revision phase.
                    // - If it is the first time it's happened, we must add the reviewed word count.
                    // - If it is not the first modification, we will find a revision flag, will not increase the reviewed word count but will unset the previous final flag
                    $this->increaseCountersButCheckForFinalRevision($chunkReview);
                } elseif ($this->_event->currentEventIsOnThisChunk($chunkReview)) {
                    /*
                     * R1/R2 Accept (without modifications) a locked segment on the same level; we want not to flag them as final revision (only track the acceptance)
                     */
                    $this->_event->setRevisionFlagAllowed(false);
                }
                /*
                 * No change status
                 * Here:
                 * - 1) R1/R2 Modify a revision made by him on the same level
                 * - 2) Translation events
                */
            } elseif ($this->_event->currentEventIsOnThisChunk($chunkReview)) {
                /*
                 * - 1) R1/R2 Modify an existent revision made by him on the same level
                 */
                $this->increaseCountersButCheckForFinalRevision($chunkReview);
            } elseif ($this->_event->getWantedTranslation()->isTranslationStatus()) {
                /*
                 * - 2) Handle translation events since they are not revisions
                 */
                $this->_event->setRevisionFlagAllowed(false);
            }
        }
    }

    /**
     * Delete all issues
     *
     * @throws PDOException
     * @throws RuntimeException
     * @throws Exception
     */
    public function deleteIssues(): void
    {
        $deleted = [];
        foreach ($this->_event->getIssuesToDelete() as $issue) {
            $issue->addComments((new EntryCommentStruct())->getEntriesById(
                new EntryCommentDao($this->_database),
                $issue->id ?? throw new RuntimeException('Issue id is required for comment retrieval')
            ));
            (new EntryDao($this->_database))->deleteEntry($issue);
            // The id was checked just above; the cast only narrows ?int.
            // @infection-ignore CastInt
            $deleted[] = (int)$issue->id;
        }

        if ($deleted === []) {
            return;
        }

        // The deletion belongs to whichever write changed the status: a save, a bulk change, a copy
        // or a replace all, each in its own transaction. The publisher waits for that commit, so the
        // tabs never drop issues a rollback restores.
        $this->createIssuesPublisher()->publish(
            $this->_chunk,
            SegmentIssuesUpdatedMessage::ACTION_DELETED_BY_STATUS,
            $this->_segment->id,
            $deleted,
            new NotificationContext(null, SocketActor::fromUser($this->_event->getUser())),
        );
    }

    /**
     * Override in tests to record the notifications. The tests that override it never run this
     * body, so they cannot see it turn private.
     *
     * @infection-ignore ProtectedVisibility
     */
    protected function createIssuesPublisher(): SegmentIssuesUpdatedPublisher
    {
        $handler = null;

        return new SegmentIssuesUpdatedPublisher(
            $this->_database,
            function (array $message) use (&$handler): void {
                SocketQueue::publish($handler ??= $this->createSocketQueueHandler(), $message);
            },
            LoggerFactory::getLogger('feature_set')
        );
    }

    /**
     * Opened only when there is something to send. Override in tests to record the messages.
     *
     * @throws ConnectionException
     */
    protected function createSocketQueueHandler(): AMQHandler
    {
        return new AMQHandler();
    }

    /**
     * @throws Exception
     * @throws TypeError
     */
    public function sendNotificationEmail(): void
    {
        if (!$this->_event->isAReplaceAllEvent() && !$this->_event->isAPropagatedEvent() && $this->_event->isLowerTransition()) {
            $chunkReviewsWithFinalRevisions = [];
            foreach ($this->_chunkReviews as $chunkReview) {
                if (in_array($chunkReview->source_page, $this->_sourcePagesWithFinalRevisions)) {
                    $chunkReviewsWithFinalRevisions[$chunkReview->source_page] = $chunkReview;
                }
            }

            $this->_sendNotificationEmail($this->_finalRevisions, $chunkReviewsWithFinalRevisions);
        }
    }

    /**
     * @param int $source_page
     *
     * @throws PDOException
     * @throws RuntimeException
     */
    private function flagIssuesToBeDeleted(int $source_page): void
    {
        $issue = (new EntryDao($this->_database))->findByIdSegmentAndSourcePage(
            $this->_segment->id,
            $this->_chunk->id ?? throw new RuntimeException('Chunk id is required'),
            $source_page
        );
        foreach ($issue as $issueToDelete) {
            $this->_event->addIssueToDelete($issueToDelete);
        }
    }

    /**
     * @param TranslationEventStruct[] $finalRevisions
     * @param array<int, ChunkReviewStruct> $chunkReviewsWithFinalRevisions
     *
     * @throws Exception
     * @throws TypeError
     */
    private function _sendNotificationEmail(array $finalRevisions, array $chunkReviewsWithFinalRevisions): void
    {
        $emails = [];
        $userWhoChangedTheSegment = $this->_event->getUser();
        $revision = $chunkReviewsWithFinalRevisions[$this->_event->getPreviousEventSourcePage()] ?? null;

        $serialized_issues = [];

        foreach ($this->_event->getIssuesToDelete() as $issue) {
            $serialized = $issue->toArray();
            $serialized['comments'] = [];

            /** @var EntryCommentStruct $comment */
            foreach ($issue->getComments() as $comment) {
                $serialized['comments'][] = $comment->toArray();
            }

            $serialized_issues [] = $serialized;
        }

        $segmentInfo = [
            'segment_source' => Utils::htmlentitiesToUft8WithoutDoubleEncoding($this->_segment->segment),
            'old_translation' => Utils::htmlentitiesToUft8WithoutDoubleEncoding($this->_event->getOldTranslation()->translation ?? ''),
            'new_translation' => Utils::htmlentitiesToUft8WithoutDoubleEncoding($this->_event->getWantedTranslation()->translation ?? ''),
            'old_status' => $this->_event->getOldTranslation()->status,
            'new_status' => $this->_event->getWantedTranslation()->status,
            'issues' => $serialized_issues
        ];

        foreach ($finalRevisions as $finalRevision) {
            if ($finalRevision->source_page != $this->_event->getPreviousEventSourcePage()) {
                continue;
            }

            $uid = $finalRevision->uid ?? throw new RuntimeException('Final revision uid is required to send notifications');
            $user = (new UserDao($this->_database))->getByUid($uid);
            if ($user) {
                $emails[] = [
                    'isPreviousChangeAuthor' => true,
                    'recipient' => $user,
                ];
            }
        }

        $projectOwner = (new UserDao($this->_database))->getByEmail($this->_chunk->getProject(new ProjectDao($this->_database))->id_customer);
        if ($projectOwner) {
            $emails[] = [
                'isPreviousChangeAuthor' => false,
                'recipient' => $projectOwner,
            ];
        }

        $projectAssigneeId = $this->_chunk->getProject(new ProjectDao($this->_database))->id_assignee;
        $projectAssignee = $projectAssigneeId === null ? null : (new UserDao($this->_database))->getByUid($projectAssigneeId);
        if ($projectAssignee) {
            $emails[] = [
                'isPreviousChangeAuthor' => false,
                'recipient' => $projectAssignee,
            ];
        }

        $filterRevisionChangeNotificationListEvent = new FilterRevisionChangeNotificationListEvent($emails);
        FeatureSet::forProject($this->_chunk->getProject(new ProjectDao($this->_database)), $this->_database)->dispatch($filterRevisionChangeNotificationListEvent);
        $emails = $filterRevisionChangeNotificationListEvent->getEmails();

        if (!empty($revision)) {
            $url = CanonicalRoutes::revise(
                $this->_chunk->getProject(new ProjectDao($this->_database))->name,
                $revision->id_job,
                $revision->review_password ?? throw new RuntimeException('Review password is required'),
                $this->_chunk->source,
                $this->_chunk->target,
                [
                    'revision_number' => ReviewUtils::sourcePageToRevisionNumber($revision->source_page),
                    'id_segment' => $this->_segment->id
                ]
            );
        } else {
            // handle the case when a locked OR a pre-translated segment (no previous events) changes its status to a lower status
            // use the event chunk to generate the link.
            $url = CanonicalRoutes::translate(
                $this->_chunk->getProject(new ProjectDao($this->_database))->name,
                $this->_chunk->id ?? throw new RuntimeException('Chunk id is required'),
                $this->_chunk->password ?? throw new RuntimeException('Chunk password is required'),
                $this->_chunk->source,
                $this->_chunk->target
            );
        }


        $notifiedEmails = [];
        foreach ($emails as $email) {
            $recipientEmail = $email['recipient']->email;

            if (!in_array($recipientEmail, $notifiedEmails)) {
                $delivery = new RevisionChangedNotificationEmail($segmentInfo, $email, $url, $userWhoChangedTheSegment);
                $delivery->send();
                $notifiedEmails[] = $recipientEmail;
            }
        }
    }

    /**
     * Returns the sum of penalty points to subtract, reading from the previously populated _issuesDeletionList.
     *
     * @param int $source_page
     *
     * EntryStruct::$penalty_points is a float, so the sum must be too — an int return type here
     * truncates (two issues of 2.75 subtract 5 instead of 5.50) and the difference is left behind
     * on the chunk review row as drift.
     *
     * @return float
     */
    private function getPenaltyPointsForSourcePage(int $source_page): float
    {
        $toReduce = $this->_event->getIssuesToDelete();
        $issues = array_filter($toReduce, function (EntryStruct $issue) use ($source_page) {
            return $issue->source_page == $source_page;
        });

        return (float)array_reduce($issues, function ($carry, EntryStruct $issue) {
            return $carry + $issue->penalty_points;
        }, 0.0);
    }

}
