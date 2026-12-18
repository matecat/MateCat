<?php

namespace Matecat\Core\Utils\ActiveMQ;

use Matecat\TestHelpers\AbstractTest;
use Model\Jobs\JobStruct;
use PHPUnit\Framework\Attributes\Test;
use Utils\ActiveMQ\SegmentIssuesUpdatedMessage;
use Utils\ActiveMQ\SegmentsUpdatedMessage;
use Utils\ActiveMQ\SocketActor;
use Utils\ActiveMQ\SocketRooms;
use Utils\Registry\AppConfig;

class SegmentsUpdatedMessageTest extends AbstractTest
{
    private function chunk(): JobStruct
    {
        return new JobStruct(['id' => 42, 'password' => 'chunkpw', 'id_project' => 7, 'job_first_segment' => 1000, 'job_last_segment' => 1999]);
    }

    /**
     * The node server routes on `data.room` and forwards only `data.payload`, so the payload carries
     * everything the browser reads. Every chunk of the job shares the room, so the payload names the
     * chunk by its segment range and never carries its password.
     */
    #[Test]
    public function buildsTheEnvelopeTheNodeServerRoutesToTheJobRoom(): void
    {
        $message = SegmentsUpdatedMessage::build(
            $this->chunk(),
            SegmentsUpdatedMessage::ACTION_REPLACE_ALL,
            'action-1',
            2,
            3,
            'origin-hash',
            new SocketActor(5, 'Mario Rossi'),
            '2026-12-03 10:00:00.123456',
            [['sid' => 1001, 'status' => 'TRANSLATED']],
        );

        $this->assertSame([
            '_type' => 'segments_updated',
            'data' => [
                'id_job' => 42,
                'room' => SocketRooms::job(42),
                'payload' => [
                    'action' => 'replace_all',
                    'action_id' => 'action-1',
                    'batch' => ['index' => 2, 'total' => 3],
                    'id_job' => 42,
                    'job_first_segment' => 1000,
                    'job_last_segment' => 1999,
                    'origin' => 'origin-hash',
                    'actor' => ['uid' => 5, 'full_name' => 'Mario Rossi'],
                    'as_of' => '2026-12-03 10:00:00.123456',
                    'segments' => [['sid' => 1001, 'status' => 'TRANSLATED']],
                ],
            ],
        ], $message);
    }

    #[Test]
    public function aSystemChangeHasNoActorAndNoOrigin(): void
    {
        $payload = SegmentsUpdatedMessage::build(
            $this->chunk(),
            SegmentsUpdatedMessage::ACTION_TM_ANALYSIS,
            'action-1',
            1,
            1,
            null,
            null,
            '2026-12-03 10:00:00.000000',
            [],
        )['data']['payload'];

        $this->assertNull($payload['actor']);
        $this->assertNull($payload['origin']);
    }

    /**
     * The room is an HMAC of the job id keyed with the server secret, uppercase hex: the node server
     * accepts no other shape, and nobody can guess it from a job id.
     */
    #[Test]
    public function namesTheJobRoomWithAKeyedHashOfTheJobId(): void
    {
        $this->assertSame(
            strtoupper(hash_hmac('sha256', '42' . AppConfig::$AUTHSECRET, AppConfig::$AUTHSECRET)),
            SocketRooms::job(42)
        );
        $this->assertMatchesRegularExpression('/^[0-9A-F]{64}$/', SocketRooms::job(42));
        $this->assertNotSame(SocketRooms::job(42), SocketRooms::job(43));
    }


    /**
     * The action names are a contract with the browser, so a rename must break a test.
     */
    #[Test]
    public function keepsTheActionNamesTheBrowserMatchesOn(): void
    {
        $this->assertSame(
            ['set_translation', 'propagation', 'bulk_status_change', 'copy_source_to_target', 'replace_all', 'undo_replace_all', 'tm_analysis'],
            [
                SegmentsUpdatedMessage::ACTION_SET_TRANSLATION,
                SegmentsUpdatedMessage::ACTION_PROPAGATION,
                SegmentsUpdatedMessage::ACTION_BULK_STATUS_CHANGE,
                SegmentsUpdatedMessage::ACTION_COPY_SOURCE_TO_TARGET,
                SegmentsUpdatedMessage::ACTION_REPLACE_ALL,
                SegmentsUpdatedMessage::ACTION_UNDO_REPLACE_ALL,
                SegmentsUpdatedMessage::ACTION_TM_ANALYSIS,
            ]
        );
        $this->assertSame(
            ['add', 'update', 'delete', 'comment', 'deleted_by_status'],
            [
                SegmentIssuesUpdatedMessage::ACTION_ADD,
                SegmentIssuesUpdatedMessage::ACTION_UPDATE,
                SegmentIssuesUpdatedMessage::ACTION_DELETE,
                SegmentIssuesUpdatedMessage::ACTION_COMMENT,
                SegmentIssuesUpdatedMessage::ACTION_DELETED_BY_STATUS,
            ]
        );
    }

    #[Test]
    public function buildsTheIssueEnvelopeForTheJobRoom(): void
    {
        $message = SegmentIssuesUpdatedMessage::build(
            $this->chunk(),
            SegmentIssuesUpdatedMessage::ACTION_UPDATE,
            'action-1',
            'origin-hash',
            new SocketActor(5, 'Mario Rossi'),
            '2026-12-03 10:00:00.000000',
            1001,
            77,
            76,
            ['id' => 77],
        );

        $this->assertSame('segment_issues_updated', $message['_type']);
        $this->assertSame(SocketRooms::job(42), $message['data']['room']);
        $this->assertSame([
            'action' => 'update',
            'action_id' => 'action-1',
            'id_job' => 42,
            'job_first_segment' => 1000,
            'job_last_segment' => 1999,
            'origin' => 'origin-hash',
            'actor' => ['uid' => 5, 'full_name' => 'Mario Rossi'],
            'as_of' => '2026-12-03 10:00:00.000000',
            'id_segment' => '1001',
            'id_issue' => 77,
            'old_id_issue' => 76,
            'issue' => ['id' => 77],
        ], $message['data']['payload']);
    }
}
