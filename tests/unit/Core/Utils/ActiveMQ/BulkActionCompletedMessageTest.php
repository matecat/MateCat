<?php

namespace Matecat\Core\Utils\ActiveMQ;

use Matecat\TestHelpers\AbstractTest;
use Model\Jobs\JobStruct;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Utils\ActiveMQ\BulkActionCompletedMessage;

class BulkActionCompletedMessageTest extends AbstractTest
{
    private function chunk(): JobStruct
    {
        return new JobStruct(['id' => 42, 'password' => 'chunkpw', 'id_project' => 7, 'job_first_segment' => 1000, 'job_last_segment' => 1999]);
    }

    /**
     * The node server routes on `data.id_job` and forwards only `data.payload`, so the payload has
     * to carry everything the browser needs: the segment range to tell the chunks of a split job
     * apart, and the origin to recognise its own action. Never the chunk password.
     */
    #[Test]
    public function buildsTheEnvelopeTheNodeServerRoutesToTheJobRoom(): void
    {
        $message = BulkActionCompletedMessage::build(
            $this->chunk(),
            BulkActionCompletedMessage::ACTION_BULK_STATUS_CHANGE,
            [3, 1, 2],
            'APPROVED',
            'tab-1',
            'req-1',
        );

        $this->assertSame([
            '_type' => 'bulk_action_completed',
            'data' => [
                'id_job' => 42,
                'payload' => [
                    'action' => 'bulk_status_change',
                    'id_job' => 42,
                    'job_first_segment' => 1000,
                    'job_last_segment' => 1999,
                    'origin' => hash('sha256', 'tab-1'),
                    // Echoed as sent: the tab matches it to the request it made.
                    'request_id' => 'req-1',
                    'segment_ids' => [3, 1, 2],
                    'status' => 'APPROVED',
                ],
            ],
        ], $message);
    }

    #[Test]
    public function defaultsStatusAndClientToNull(): void
    {
        $payload = BulkActionCompletedMessage::build(
            $this->chunk(),
            BulkActionCompletedMessage::ACTION_COPY_SOURCE_TO_TARGET,
            [],
        )['data']['payload'];

        $this->assertNull($payload['status']);
        $this->assertNull($payload['origin']);
        $this->assertNull($payload['request_id']);
        $this->assertSame([], $payload['segment_ids']);
    }

    /**
     * A request without the parameter reads it as an empty string; the browser should see that as
     * "no tab", not as a tab whose id is empty.
     */
    #[Test]
    public function treatsAnEmptyClientIdAsUnknown(): void
    {
        $payload = BulkActionCompletedMessage::build(
            $this->chunk(),
            BulkActionCompletedMessage::ACTION_REPLACE_ALL,
            [1],
            null,
            '',
        )['data']['payload'];

        $this->assertNull($payload['origin']);
    }

    /**
     * The tab id is the name of that tab's private socket room. The job room reaches every tab on
     * the job, so the id must not appear in the message at all, only its hash.
     */
    #[Test]
    public function neverCarriesTheRawClientId(): void
    {
        $message = BulkActionCompletedMessage::build(
            $this->chunk(),
            BulkActionCompletedMessage::ACTION_REPLACE_ALL,
            [1],
            null,
            'tab-1',
        );

        $this->assertArrayNotHasKey('id_client', $message['data']);
        $this->assertArrayNotHasKey('id_client', $message['data']['payload']);
        $this->assertStringNotContainsString('tab-1', (string)json_encode($message));
        // The value a browser gets from SubtleCrypto.digest('SHA-256', 'tab-1'), hex-encoded.
        $this->assertSame('2cc6c3ae66b2bf5c9bd0dd2b453b7628cbf527d174c84033e2963c584cfd605d', $message['data']['payload']['origin']);
    }

    /**
     * Ids read back from a queue message or a DB row arrive as strings, and a filtered array keeps
     * its holes; the browser gets a plain list of integers either way.
     */
    #[Test]
    public function normalisesSegmentIdsToAListOfIntegers(): void
    {
        $payload = BulkActionCompletedMessage::build(
            $this->chunk(),
            BulkActionCompletedMessage::ACTION_PROPAGATION,
            [5 => '10', 9 => 20],
            'TRANSLATED',
        )['data']['payload'];

        $this->assertSame([10, 20], $payload['segment_ids']);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function actions(): array
    {
        return [
            'bulk status change' => [BulkActionCompletedMessage::ACTION_BULK_STATUS_CHANGE, 'bulk_status_change'],
            'copy source to target' => [BulkActionCompletedMessage::ACTION_COPY_SOURCE_TO_TARGET, 'copy_source_to_target'],
            'replace all' => [BulkActionCompletedMessage::ACTION_REPLACE_ALL, 'replace_all'],
            'undo replace all' => [BulkActionCompletedMessage::ACTION_UNDO_REPLACE_ALL, 'undo_replace_all'],
            'propagation' => [BulkActionCompletedMessage::ACTION_PROPAGATION, 'propagation'],
        ];
    }

    /**
     * The action names are a contract with the browser, so a rename must break a test.
     */
    #[Test]
    #[DataProvider('actions')]
    public function keepsTheActionNamesTheBrowserMatchesOn(string $action, string $wireName): void
    {
        $this->assertSame($wireName, $action);
        $this->assertSame(
            $wireName,
            BulkActionCompletedMessage::build($this->chunk(), $action, [])['data']['payload']['action']
        );
    }
}
