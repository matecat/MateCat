<?php

namespace Matecat\Core\Features\ReviewExtended;

use Matecat\TestHelpers\AbstractTest;
use Matecat\TestHelpers\RecordingSegmentIssuesUpdatedPublisher;
use Matecat\TestHelpers\RecordingStatefulStomp;
use Model\DataAccess\IDatabase;
use Model\Jobs\JobStruct;
use Model\LQA\ChunkReviewStruct;
use Model\LQA\EntryStruct;
use Model\LQA\EntryWithCategoryStruct;
use Model\Projects\ProjectStruct;
use Model\Segments\SegmentStruct;
use Model\Translations\SegmentTranslationStruct;
use Model\WordCount\CounterModel;
use PDOStatement;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\Stub;
use Plugins\Features\ReviewExtended\ReviewedWordCountModel;
use Plugins\Features\TranslationEvents\Model\TranslationEvent;
use Plugins\Features\TranslationEvents\Model\TranslationEventStruct;
use ReflectionProperty;
use RuntimeException;
use Utils\ActiveMQ\AMQHandler;
use Utils\ActiveMQ\SegmentIssuesUpdatedMessage;
use Utils\ActiveMQ\SegmentIssuesUpdatedPublisher;
use Utils\ActiveMQ\SocketRooms;
use Utils\Logger\MatecatLogger;

/**
 * Records the issue notifications instead of sending them.
 */
class RecordingReviewedWordCountModel extends ReviewedWordCountModel
{
    public ?RecordingSegmentIssuesUpdatedPublisher $publisher = null;

    protected function createIssuesPublisher(): SegmentIssuesUpdatedPublisher
    {
        return $this->publisher ?? throw new RuntimeException('no publisher');
    }
}

/**
 * Keeps the real publisher and records what reaches the socket queue.
 */
class SocketRecordingReviewedWordCountModel extends ReviewedWordCountModel
{
    public ?AMQHandler $socketQueueHandler = null;
    public int $socketQueueHandlerCalls = 0;

    protected function createSocketQueueHandler(): AMQHandler
    {
        $this->socketQueueHandlerCalls++;

        return $this->socketQueueHandler ?? throw new RuntimeException('no handler');
    }
}

class ReviewedWordCountModelTest extends AbstractTest
{
    private IDatabase $dbStub;
    private PDOStatement $stmtStub;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->dbStub, , $this->stmtStub] = $this->createDatabaseMock();
        $this->stmtStub->method('fetchAll')->willReturn([]);
    }

    // ─────────────────────────────────────────────────────────────────
    // Constructor null guards
    // ─────────────────────────────────────────────────────────────────

    #[Test]
    public function constructor_throwsWhenChunkIsNull(): void
    {
        $event = $this->createStub(TranslationEvent::class);
        $event->method('getChunk')->willReturn(null);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Chunk is required');

        new ReviewedWordCountModel($event, $this->createStub(CounterModel::class), [], $this->createStub(IDatabase::class));
    }

    #[Test]
    public function constructor_throwsWhenSegmentStructIsNull(): void
    {
        $chunk = $this->createStub(JobStruct::class);
        $chunk->id = 1;
        $chunk->method('getProject')->willReturn($this->createStub(ProjectStruct::class));

        $event = $this->createStub(TranslationEvent::class);
        $event->method('getChunk')->willReturn($chunk);
        $event->method('getSegmentStruct')->willReturn(null);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Segment is required');

        new ReviewedWordCountModel($event, $this->createStub(CounterModel::class), [], $this->createStub(IDatabase::class));
    }

    // ─────────────────────────────────────────────────────────────────
    // evaluateChunkReviewEventTransitions — draft change (no-op branch)
    // ─────────────────────────────────────────────────────────────────

    #[Test]
    public function evaluateChunkReviewEventTransitions_draftChangeSkipsAllLogic(): void
    {
        $model = $this->buildModel(isDraft: true);

        $model->evaluateChunkReviewEventTransitions();

        $this->assertEmpty($model->getEvent()->getChunkReviewsPartials());
    }

    // ─────────────────────────────────────────────────────────────────
    // evaluateChunkReviewEventTransitions — changing status path
    // ─────────────────────────────────────────────────────────────────

    #[Test]
    public function evaluateChunkReviewEventTransitions_changingStatusSetsWordCounter(): void
    {
        $counterModel = $this->createMock(CounterModel::class);
        $counterModel->expects($this->once())->method('setOldStatus');
        $counterModel->expects($this->once())->method('setNewStatus');
        $counterModel->expects($this->once())->method('setUpdatedValues');

        $model = $this->buildModel(isChangingStatus: true, counterModel: $counterModel);

        $model->evaluateChunkReviewEventTransitions();
    }

    // ─────────────────────────────────────────────────────────────────
    // evaluateChunkReviewEventTransitions — locked unmodified (no flag)
    // ─────────────────────────────────────────────────────────────────

    #[Test]
    public function evaluateChunkReviewEventTransitions_unmodifiedLockedOnSameChunkDisallowsRevisionFlag(): void
    {
        $event = $this->createMock(TranslationEvent::class);
        $event->expects($this->once())->method('setRevisionFlagAllowed')->with(false);

        $model = $this->buildModel(
            isLocked: true,
            isUnModifiedLocked: true,
            currentEventOnChunk: true,
            event: $event
        );

        $model->evaluateChunkReviewEventTransitions();
    }

    // ─────────────────────────────────────────────────────────────────
    // evaluateChunkReviewEventTransitions — translation status (no-op)
    // ─────────────────────────────────────────────────────────────────

    #[Test]
    public function evaluateChunkReviewEventTransitions_translationStatusDisallowsRevisionFlag(): void
    {
        $wantedTranslation = $this->createStub(SegmentTranslationStruct::class);
        $wantedTranslation->status = 'TRANSLATED';
        $wantedTranslation->translation = 'Same translation';
        $wantedTranslation->method('isTranslationStatus')->willReturn(true);

        $event = $this->createMock(TranslationEvent::class);
        $event->expects($this->once())->method('setRevisionFlagAllowed')->with(false);

        $model = $this->buildModel(
            isChangingStatus: false,
            isLocked: false,
            currentEventOnChunk: false,
            event: $event,
            wantedTranslation: $wantedTranslation
        );

        $model->evaluateChunkReviewEventTransitions();
    }

    // ─────────────────────────────────────────────────────────────────
    // getEvent accessor
    // ─────────────────────────────────────────────────────────────────

    #[Test]
    public function getEvent_returnsInjectedEvent(): void
    {
        $model = $this->buildModel();

        $this->assertInstanceOf(TranslationEvent::class, $model->getEvent());
    }

    // ─────────────────────────────────────────────────────────────────
    // deleteIssues
    // ─────────────────────────────────────────────────────────────────

    #[Test]
    public function deleteIssues_withNoIssuesDoesNothing(): void
    {
        $model = $this->buildModel(modelClass: RecordingReviewedWordCountModel::class);
        $this->assertInstanceOf(RecordingReviewedWordCountModel::class, $model);
        $model->publisher = new RecordingSegmentIssuesUpdatedPublisher($this->dbStub, $this->createStub(MatecatLogger::class));

        $model->deleteIssues();

        $this->assertSame([], $model->publisher->calls);
    }

    /**
     * The tabs on the chunk drop the issues a status change removed. The publisher waits for the
     * commit itself (SegmentIssuesUpdatedPublisherTest), so the model only asks.
     */
    #[Test]
    public function deleteIssues_tellsTheChunkWhichIssuesItRemoved(): void
    {
        $first = new EntryStruct(['id' => 7, 'id_segment' => 42]);
        $second = new EntryStruct(['id' => 8, 'id_segment' => 42]);
        $event = $this->createStub(TranslationEvent::class);
        $event->method('getIssuesToDelete')->willReturn([$first, $second]);

        $model = $this->buildModel(event: $event, modelClass: RecordingReviewedWordCountModel::class);
        $this->assertInstanceOf(RecordingReviewedWordCountModel::class, $model);
        $model->publisher = new RecordingSegmentIssuesUpdatedPublisher($this->dbStub, $this->createStub(MatecatLogger::class));

        $model->deleteIssues();

        $this->assertCount(1, $model->publisher->calls);
        $call = $model->publisher->calls[0];
        $this->assertSame(SegmentIssuesUpdatedMessage::ACTION_DELETED_BY_STATUS, $call['action']);
        $this->assertSame(42, $call['id_segment']);
        $this->assertSame([7, 8], $call['id_issues']);
        $this->assertSame(99, $call['chunk']->id);
        $this->assertNull($call['client_id']);
    }

    /**
     * End to end through the real publisher: one socket message per removed issue, to the chunk room.
     */
    #[Test]
    public function deleteIssues_sendsTheRemovedIssuesToTheSocketQueue(): void
    {
        $clock = $this->createStub(PDOStatement::class);
        $clock->method('fetchColumn')->willReturn('2026-12-03 10:00:00.000001');
        $pdo = $this->dbStub->getConnection();
        $this->assertInstanceOf(Stub::class, $pdo);
        $pdo->method('query')->willReturn($clock);

        $event = $this->createStub(TranslationEvent::class);
        $event->method('getIssuesToDelete')->willReturn([
            new EntryStruct(['id' => 7, 'id_segment' => 42]),
            new EntryStruct(['id' => 8, 'id_segment' => 42]),
        ]);

        $model = $this->buildModel(event: $event, modelClass: SocketRecordingReviewedWordCountModel::class);
        $this->assertInstanceOf(SocketRecordingReviewedWordCountModel::class, $model);
        [$model->socketQueueHandler, $stomp] = RecordingStatefulStomp::handler();

        $model->deleteIssues();

        $messages = $stomp->bodiesOfType(SegmentIssuesUpdatedMessage::TYPE);
        $this->assertCount(2, $messages);
        $this->assertSame(SocketRooms::job(99), $messages[0]['data']['room']);
        $this->assertSame([7, 8], array_column(array_column(array_column($messages, 'data'), 'payload'), 'id_issue'));
        $this->assertSame(1, $model->socketQueueHandlerCalls, 'Both messages share one broker handler');
    }

    // ─────────────────────────────────────────────────────────────────
    // sendNotificationEmail
    // ─────────────────────────────────────────────────────────────────

    /**
     * A propagated event is one of the copies of a translation the user applied elsewhere: the segment
     * they actually edited already raised its own notification, so this one must not raise a second.
     * The assertion is on the short circuit itself — the gate must not even ask about the transition.
     */
    #[Test]
    public function sendNotificationEmail_skipsWhenTheEventIsAPropagatedOne(): void
    {
        $event = $this->createMock(TranslationEvent::class);
        $event->expects($this->never())->method('isLowerTransition');

        $model = $this->buildModel(isAPropagatedEvent: true, event: $event);

        $model->sendNotificationEmail();
    }

    #[Test]
    public function sendNotificationEmail_skipsWhenNotLowerTransition(): void
    {
        $event = $this->createMock(TranslationEvent::class);
        $event->expects($this->once())->method('isLowerTransition')->willReturn(false);
        // getUser() is the first thing the mail body does, so never-calling it proves it never ran.
        $event->expects($this->never())->method('getUser');

        $model = $this->buildModel(event: $event);

        $model->sendNotificationEmail();
    }

    /**
     * A replace-all is applied to every matching segment in the job at once, with nothing open in the
     * editor. Notifying reviewers/owners once per affected segment would flood them with emails for a
     * single bulk action, so the gate must short-circuit before even asking about the transition.
     */
    #[Test]
    public function sendNotificationEmail_skipsWhenTheEventIsAReplaceAllOne(): void
    {
        $event = $this->createMock(TranslationEvent::class);
        $event->method('isAReplaceAllEvent')->willReturn(true);
        $event->expects($this->never())->method('isLowerTransition');
        $event->expects($this->never())->method('getUser');

        $model = $this->buildModel(event: $event);

        $model->sendNotificationEmail();
    }

    /**
     * The ordinary counterpart of the replace-all and propagated-event skips: a genuine lower transition
     * performed directly by a reviewer (not a replace-all, not a propagation) must still trigger the
     * notification email.
     */
    #[Test]
    public function sendNotificationEmail_notifiesOnALowerTransition(): void
    {
        $event = $this->createMock(TranslationEvent::class);
        $event->expects($this->once())->method('isLowerTransition')->willReturn(true);
        $event->expects($this->once())->method('getUser')->willReturn(null);
        $event->method('isAReplaceAllEvent')->willReturn(false);
        $event->method('shouldIncreaseTte')->willReturn(false);

        $model = $this->buildModel(
            isAPropagatedEvent: false,
            event: $event,
            sourcePagesWithFinalRevisions: [2],
        );

        $model->sendNotificationEmail();
    }

    // ─────────────────────────────────────────────────────────────────
    // evaluateChunkReviewEventTransitions — increaseCounters paths
    // ─────────────────────────────────────────────────────────────────

    #[Test]
    public function evaluateChunkReviewEventTransitions_changingStatusOnThisChunkIncreasesWordCount(): void
    {
        $event = $this->createMock(TranslationEvent::class);
        $event->expects($this->once())->method('setChunkReviewForPassFailUpdate');

        $model = $this->buildModel(
            isChangingStatus: true,
            currentEventOnChunk: true,
            event: $event
        );

        $model->evaluateChunkReviewEventTransitions();
    }

    #[Test]
    public function evaluateChunkReviewEventTransitions_changingStatusWithExistingFinalRevisionRemovesFlag(): void
    {
        $event = $this->createMock(TranslationEvent::class);
        $event->expects($this->once())->method('setFinalRevisionToRemove')->with(2);
        $event->expects($this->once())->method('setChunkReviewForPassFailUpdate');

        $model = $this->buildModel(
            isChangingStatus: true,
            currentEventOnChunk: true,
            event: $event,
            sourcePagesWithFinalRevisions: [2],
        );

        $model->evaluateChunkReviewEventTransitions();
    }

    #[Test]
    public function evaluateChunkReviewEventTransitions_modifyRevisionOnSameLevel(): void
    {
        $event = $this->createMock(TranslationEvent::class);
        $event->expects($this->once())->method('setChunkReviewForPassFailUpdate');

        $model = $this->buildModel(
            isChangingStatus: false,
            isLocked: false,
            currentEventOnChunk: true,
            event: $event
        );

        $model->evaluateChunkReviewEventTransitions();
    }

    #[Test]
    public function evaluateChunkReviewEventTransitions_modifiedLockedOnSameChunkIncreasesWordCount(): void
    {
        $event = $this->createMock(TranslationEvent::class);
        $event->expects($this->once())->method('setChunkReviewForPassFailUpdate');

        $model = $this->buildModel(
            isLocked: true,
            isUnModifiedLocked: false,
            currentEventOnChunk: true,
            event: $event
        );

        $model->evaluateChunkReviewEventTransitions();
    }

    #[Test]
    public function evaluateChunkReviewEventTransitions_lowerTransitionWithFinalRevisionDecreases(): void
    {
        $event = $this->createMock(TranslationEvent::class);
        $event->expects($this->once())->method('setFinalRevisionToRemove');
        $event->expects($this->once())->method('setChunkReviewForPassFailUpdate');
        $event->method('getIssuesToDelete')->willReturn([]);

        $model = $this->buildModel(
            isChangingStatus: true,
            isLowerTransition: true,
            currentEventOnChunk: false,
            event: $event,
            sourcePagesWithFinalRevisions: [2],
        );

        $model->evaluateChunkReviewEventTransitions();
    }

    /**
     * A replace-all edit decrements the counters like any other lower transition, but must leave the
     * final revision in place: the replacement is applied across many segments at once, and removing
     * the final revision for each of them would strip revisions the reviewer never revisited.
     */
    /**
     * The counterpart of the replace-all case below: an ordinary lower transition still retires the
     * previous final revision, which is what makes room for the new one.
     */
    #[Test]
    public function evaluateChunkReviewEventTransitions_lowerTransitionRemovesTheFinalRevision(): void
    {
        $event = $this->createMock(TranslationEvent::class);
        $event->method('isAReplaceAllEvent')->willReturn(false);
        $event->expects($this->once())->method('setFinalRevisionToRemove')->with(2);
        $event->expects($this->once())->method('setChunkReviewForPassFailUpdate');
        $event->method('getIssuesToDelete')->willReturn([]);

        $model = $this->buildModel(
            isChangingStatus: true,
            isLowerTransition: true,
            currentEventOnChunk: false,
            event: $event,
            sourcePagesWithFinalRevisions: [2],
        );

        $model->evaluateChunkReviewEventTransitions();
    }

    #[Test]
    public function evaluateChunkReviewEventTransitions_lowerTransitionOnAReplaceAllKeepsTheFinalRevision(): void
    {
        $event = $this->createMock(TranslationEvent::class);
        $event->method('isAReplaceAllEvent')->willReturn(true);
        $event->expects($this->never())->method('setFinalRevisionToRemove');
        $event->expects($this->once())->method('setChunkReviewForPassFailUpdate');
        $event->method('getIssuesToDelete')->willReturn([]);

        $model = $this->buildModel(
            isChangingStatus: true,
            isLowerTransition: true,
            currentEventOnChunk: false,
            event: $event,
            sourcePagesWithFinalRevisions: [2],
        );

        $model->evaluateChunkReviewEventTransitions();
    }

    /**
     * A replace-all rewrites many segments at once without anyone opening them in the editor, so no reviewer
     * un-reviewed anything: the reviewed word count must survive the event untouched.
     *
     * The penalty points and the issues they are cached from move as one unit, so they have to survive
     * too. Deleting them here destroys review work silently: the qa_entries rows are only soft-deleted,
     * their comments are left orphaned, nothing in the codebase ever clears deleted_at, and the
     * notification that would have told the reviewer is skipped for replace-all events.
     *
     * An issue is stubbed in deliberately. The point is that a deduction is available and still is not
     * taken, which tests the guard rather than an absence of data.
     */
    #[Test]
    public function evaluateChunkReviewEventTransitions_aReplaceAllLeavesTheReviewedWordCountAndThePenaltyPointsUntouched(): void
    {
        $issue                 = $this->createStub(EntryWithCategoryStruct::class);
        $issue->source_page    = 2;
        $issue->penalty_points = 5;

        $partial = null;

        $event = $this->createMock(TranslationEvent::class);
        $event->method('isAReplaceAllEvent')->willReturn(true);
        $event->method('getIssuesToDelete')->willReturn([$issue]);
        $event->expects($this->once())
            ->method('setChunkReviewForPassFailUpdate')
            ->willReturnCallback(function (ChunkReviewStruct $chunkReview) use (&$partial) {
                // evaluateChunkReviewEventTransitions() builds a fresh delta struct per iteration instead of
                // mutating the one handed to buildModel(), so the value under test only exists here.
                $partial = clone $chunkReview;
            });

        $model = $this->buildModel(
            isChangingStatus: true,
            isLowerTransition: true,
            currentEventOnChunk: false,
            event: $event,
            sourcePagesWithFinalRevisions: [2],
        );

        $model->evaluateChunkReviewEventTransitions();

        $this->assertNotNull($partial);
        $this->assertSame(0, $partial->reviewed_words_count);
        $this->assertSame(0.0, (float)$partial->penalty_points);
    }

    /**
     * The acting phase's own row goes through increaseCountersButCheckForFinalRevision(), which the reviewed
     * word count guard never covered. Measured on a real job, that is where the counter drifts above the
     * flagged truth: the words are credited while the final revision they are meant to represent is not
     * reliably written. A replace-all must add nothing here and must deny the flag outright.
     */
    #[Test]
    public function evaluateChunkReviewEventTransitions_aReplaceAllOnTheActingPhaseAddsNothingAndDeniesTheFinalRevisionFlag(): void
    {
        $partial = null;

        $event = $this->createMock(TranslationEvent::class);
        $event->method('isAReplaceAllEvent')->willReturn(true);
        $event->expects($this->once())->method('setRevisionFlagAllowed')->with(false);
        $event->expects($this->never())->method('setFinalRevisionToRemove');
        $event->expects($this->once())
            ->method('setChunkReviewForPassFailUpdate')
            ->willReturnCallback(function (ChunkReviewStruct $chunkReview) use (&$partial) {
                $partial = clone $chunkReview;
            });

        $model = $this->buildModel(
            isChangingStatus: true,
            currentEventOnChunk: true,
            event: $event,
            sourcePagesWithFinalRevisions: [],
        );

        $model->evaluateChunkReviewEventTransitions();

        $this->assertNotNull($partial);
        $this->assertSame(0, $partial->reviewed_words_count);
        $this->assertSame(0, (int)$partial->total_tte);
    }

    /**
     * The other half of the same branch. With a final revision already recorded for the acting phase, the
     * unguarded code moved that flag onto the demoting event, so a later genuine review of the segment found
     * a flag already present and counted zero words for real work.
     */
    #[Test]
    public function evaluateChunkReviewEventTransitions_aReplaceAllDoesNotMoveAnExistingFinalRevisionFlag(): void
    {
        $event = $this->createMock(TranslationEvent::class);
        $event->method('isAReplaceAllEvent')->willReturn(true);
        $event->expects($this->once())->method('setRevisionFlagAllowed')->with(false);
        $event->expects($this->never())->method('setFinalRevisionToRemove');

        $model = $this->buildModel(
            isChangingStatus: true,
            currentEventOnChunk: true,
            event: $event,
            sourcePagesWithFinalRevisions: [2],
        );

        $model->evaluateChunkReviewEventTransitions();
    }

    /**
     * increaseCountersButCheckForFinalRevision() has three call sites — the changing-status branch covered
     * above, the locked branch, and the no-status-change fallthrough. The guard lives inside the method rather
     * than at one call site so that all three are covered; these two tests are what pin that placement.
     *
     * A replace-all rewrites the text, so a locked segment stops being unmodified and reaches the increase
     * branch whenever the substitution does not also change the status.
     */
    #[Test]
    public function evaluateChunkReviewEventTransitions_aReplaceAllOnAModifiedLockedAddsNothing(): void
    {
        $partial = null;

        $event = $this->createMock(TranslationEvent::class);
        $event->method('isAReplaceAllEvent')->willReturn(true);
        $event->expects($this->once())->method('setRevisionFlagAllowed')->with(false);
        $event->expects($this->never())->method('setFinalRevisionToRemove');
        $event->expects($this->once())
            ->method('setChunkReviewForPassFailUpdate')
            ->willReturnCallback(function (ChunkReviewStruct $chunkReview) use (&$partial) {
                $partial = clone $chunkReview;
            });

        $model = $this->buildModel(
            isLocked: true,
            isUnModifiedLocked: false,
            currentEventOnChunk: true,
            event: $event,
            sourcePagesWithFinalRevisions: [],
        );

        $model->evaluateChunkReviewEventTransitions();

        $this->assertNotNull($partial);
        $this->assertSame(0, $partial->reviewed_words_count);
    }

    /**
     * The third call site: a reviewer editing a segment already in their own phase's status, which is what a
     * replace-all produces once the segment has nothing left to demote to.
     */
    #[Test]
    public function evaluateChunkReviewEventTransitions_aReplaceAllWithNoStatusChangeAddsNothing(): void
    {
        $partial = null;

        $event = $this->createMock(TranslationEvent::class);
        $event->method('isAReplaceAllEvent')->willReturn(true);
        $event->expects($this->once())->method('setRevisionFlagAllowed')->with(false);
        $event->expects($this->never())->method('setFinalRevisionToRemove');
        $event->expects($this->once())
            ->method('setChunkReviewForPassFailUpdate')
            ->willReturnCallback(function (ChunkReviewStruct $chunkReview) use (&$partial) {
                $partial = clone $chunkReview;
            });

        $model = $this->buildModel(
            currentEventOnChunk: true,
            event: $event,
            sourcePagesWithFinalRevisions: [],
        );

        $model->evaluateChunkReviewEventTransitions();

        $this->assertNotNull($partial);
        $this->assertSame(0, $partial->reviewed_words_count);
    }

    /**
     * The positive control for the case above: an ordinary lower transition on a single segment still takes
     * the segment's words off the reviewed count and the source page's points off the penalty total, each
     * exactly once.
     */
    #[Test]
    public function evaluateChunkReviewEventTransitions_lowerTransitionDecreasesTheCountersExactlyOnce(): void
    {
        $issue                 = $this->createStub(EntryWithCategoryStruct::class);
        $issue->source_page    = 2;
        $issue->penalty_points = 5;

        $partial = null;

        $event = $this->createMock(TranslationEvent::class);
        $event->method('isAReplaceAllEvent')->willReturn(false);
        $event->method('getIssuesToDelete')->willReturn([$issue]);
        $event->expects($this->once())
            ->method('setChunkReviewForPassFailUpdate')
            ->willReturnCallback(function (ChunkReviewStruct $chunkReview) use (&$partial) {
                $partial = clone $chunkReview;
            });

        $model = $this->buildModel(
            isChangingStatus: true,
            isLowerTransition: true,
            currentEventOnChunk: false,
            event: $event,
            sourcePagesWithFinalRevisions: [2],
        );

        $model->evaluateChunkReviewEventTransitions();

        $this->assertNotNull($partial);
        $this->assertSame(-10, $partial->reviewed_words_count);
        $this->assertSame(-5.0, (float)$partial->penalty_points);
    }

    #[Test]
    public function evaluateChunkReviewEventTransitions_withEmptyChunkReviewsDoesNothing(): void
    {
        $model = $this->buildModel(chunkReviews: []);

        $model->evaluateChunkReviewEventTransitions();
        $this->assertTrue(true);
    }

    // ─────────────────────────────────────────────────────────────────
    // getPenaltyPointsForSourcePage (via decreaseCounters)
    // ─────────────────────────────────────────────────────────────────

    #[Test]
    public function evaluateChunkReviewEventTransitions_lowerTransitionSubtractsIsssuePenaltyPoints(): void
    {
        $issue = $this->createStub(EntryWithCategoryStruct::class);
        $issue->source_page = 2;
        $issue->penalty_points = 5;

        $event = $this->createMock(TranslationEvent::class);
        $event->expects($this->once())->method('setChunkReviewForPassFailUpdate');
        $event->method('getIssuesToDelete')->willReturn([$issue]);

        $model = $this->buildModel(
            isChangingStatus: true,
            isLowerTransition: true,
            currentEventOnChunk: false,
            event: $event,
            sourcePagesWithFinalRevisions: [2],
        );

        $model->evaluateChunkReviewEventTransitions();
    }

    // ─────────────────────────────────────────────────────────────────
    // Helper
    // ─────────────────────────────────────────────────────────────────

    private function buildModel(
        bool $isDraft = false,
        bool $isChangingStatus = false,
        bool $isLowerTransition = false,
        bool $isLocked = false,
        bool $isUnModifiedLocked = false,
        bool $currentEventOnChunk = false,
        bool $shouldIncreaseTte = false,
        bool $isAPropagatedEvent = false,
        ?TranslationEvent $event = null,
        ?CounterModel $counterModel = null,
        ?SegmentTranslationStruct $wantedTranslation = null,
        ?array $chunkReviews = null,
        ?array $sourcePagesWithFinalRevisions = null,
        string $modelClass = ReviewedWordCountModel::class,
    ): ReviewedWordCountModel {
        $project = $this->createStub(ProjectStruct::class);
        $project->name = 'Test Project';
        $project->id_customer = 'test@example.com';
        $project->id_assignee = null;

        $chunk = $this->createStub(JobStruct::class);
        $chunk->id = 99;
        $chunk->password = 'test_password';
        $chunk->job_first_segment = 1;
        $chunk->job_last_segment = 100;
        $chunk->source = 'en-US';
        $chunk->target = 'it-IT';
        $chunk->method('getProject')->willReturn($project);

        $segment = $this->createStub(SegmentStruct::class);
        $segment->id = 42;
        $segment->raw_word_count = 10;
        $segment->segment = 'Test segment';

        $oldTranslation = $this->createStub(SegmentTranslationStruct::class);
        $oldTranslation->status = 'TRANSLATED';
        $oldTranslation->translation = 'Old translation';
        $oldTranslation->eq_word_count = 5.0;

        if ($wantedTranslation === null) {
            $wantedTranslation = $this->createStub(SegmentTranslationStruct::class);
            $wantedTranslation->status = 'APPROVED';
            $wantedTranslation->translation = 'New translation';
            $wantedTranslation->method('isTranslationStatus')->willReturn(false);
        }

        $translationEventStruct = $this->createStub(TranslationEventStruct::class);
        $translationEventStruct->time_to_edit = 100;
        $translationEventStruct->source_page = 2;

        if ($event === null) {
            $event = $this->createStub(TranslationEvent::class);
        }

        $event->method('getChunk')->willReturn($chunk);
        $event->method('getSegmentStruct')->willReturn($segment);
        $event->method('getOldTranslation')->willReturn($oldTranslation);
        $event->method('getWantedTranslation')->willReturn($wantedTranslation);
        $event->method('getTranslationEventStruct')->willReturn($translationEventStruct);
        $event->method('isADraftChange')->willReturn($isDraft);
        $event->method('isChangingStatus')->willReturn($isChangingStatus);
        $event->method('isLowerTransition')->willReturn($isLowerTransition);
        $event->method('isLocked')->willReturn($isLocked);
        $event->method('isUnModifiedLocked')->willReturn($isUnModifiedLocked);
        $event->method('currentEventIsOnThisChunk')->willReturn($currentEventOnChunk);
        $event->method('shouldIncreaseTte')->willReturn($shouldIncreaseTte);
        $event->method('isAPropagatedEvent')->willReturn($isAPropagatedEvent);
        $event->method('getPreviousEventSourcePage')->willReturn(2);
        $event->method('getUser')->willReturn(null);

        if ($chunkReviews === null) {
            $chunkReview = new ChunkReviewStruct();
            $chunkReview->id = 1;
            $chunkReview->id_project = 100;
            $chunkReview->id_job = 99;
            $chunkReview->password = 'job_pass';
            $chunkReview->review_password = 'rev_pass';
            $chunkReview->source_page = 2;
            $chunkReviews = [$chunkReview];
        }

        $model = new $modelClass(
            $event,
            $counterModel ?? $this->createStub(CounterModel::class),
            $chunkReviews,
            $this->dbStub
        );

        if ($sourcePagesWithFinalRevisions !== null) {
            $ref = new ReflectionProperty($model, '_sourcePagesWithFinalRevisions');
            $ref->setValue($model, $sourcePagesWithFinalRevisions);
        }

        return $model;
    }
}
