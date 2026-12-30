<?php

namespace Matecat\Core\Model\ProjectCreation;

use Matecat\SubFiltering\MateCatFilter;
use Matecat\TestHelpers\AbstractTest;
use Model\FeaturesBase\FeatureSet;
use Model\Files\MetadataDao;
use Model\FilesStorage\AbstractFilesStorage;
use Model\Projects\ProjectStruct;
use PHPUnit\Framework\Attributes\Test;
use Utils\Logger\MatecatLogger;

/**
 * The fast analysis payload must hold only the segments the editor shows.
 *
 * The TM analysis queries each segment with its neighbours in the payload as context, and
 * MyMemory gives a 101% match only when that context is the one the editor sent when the
 * translation was saved. The editor never shows a segment with show_in_cattool 0, so such a
 * segment left in the payload becomes the wrong context of the segments around it.
 */
class FastAnalysisPayloadHiddenSegmentsTest extends AbstractTest
{
    /**
     * Write the payload of these segments, with no pre-translations, and return what was stored.
     *
     * @param list<array<string, mixed>> $segmentsMetadata
     *
     * @return array{0: string, 1: list<array<string, mixed>>, 2: TestableProjectManager}
     */
    private function writePayload(array $segmentsMetadata): array
    {
        $pm = new TestableProjectManager();
        $pm->initForTest(
            MateCatFilter::getInstance(null, 'en-US', (string)json_encode(['it-IT']), [], []),
            $this->createStub(FeatureSet::class),
            $this->createStub(MetadataDao::class),
            $this->createStub(MatecatLogger::class)
        );

        $pm->setProjectStructureValue('array_jobs', [
            'job_segments' => ['80415-7acfb82b8168' => []],
            'job_languages' => ['80415:it-IT'],
            'payable_rates' => ['80415' => '{"NEW":100}'],
        ]);

        $project = new ProjectStruct();
        $project->id = 4242;
        $pm->setProject($project);

        $stored = [];
        $storage = $this->createMock(AbstractFilesStorage::class);
        $storage->expects($this->once())
            ->method('storeFastAnalysisFile')
            ->willReturnCallback(function (string $idProject, array $payload) use (&$stored): void {
                $stored = [$idProject, $payload];
            });

        $pm->callWriteFastAnalysisData($segmentsMetadata, $storage);

        return [$stored[0], $stored[1], $pm];
    }

    /**
     * @return array<string, mixed>
     */
    private function segment(int $id, string $text, int $showInCattool): array
    {
        return [
            'id' => $id,
            'segment' => $text,
            'segment_hash' => md5($text),
            'raw_word_count' => str_word_count($text),
            'internal_id' => 'u' . $id,
            'xliff_mrk_id' => null,
            'show_in_cattool' => $showInCattool,
        ];
    }

    #[Test]
    public function aSegmentHiddenFromTheEditorIsLeftOutOfThePayloadWithoutPreTranslations(): void
    {
        [$idProject, $payload] = $this->writePayload([
            $this->segment(1, 'The violet kangaroo audits the quarterly ledger.', 1),
            $this->segment(2, '{{!', 0),
            $this->segment(3, 'The orange pelican archives the monthly invoices.', 1),
        ]);

        $this->assertSame('4242', $idProject);
        $this->assertSame([1, 3], array_column($payload, 'id'), 'the hidden segment must not reach the analysis');
        $this->assertSame([0, 1], array_keys($payload), 'the list stays positional, so the neighbours are the shown segments');
    }

    #[Test]
    public function everyShownSegmentIsWrittenInOrderAndTheMetadataIsFreed(): void
    {
        [, $payload, $pm] = $this->writePayload([
            $this->segment(1, 'One sentence here.', 1),
            $this->segment(2, 'Two sentences here.', 1),
        ]);

        $this->assertSame([1, 2], array_column($payload, 'id'));
        $this->assertSame('1-80415:7acfb82b8168', $payload[0]['jsid']);
        $this->assertSame([], $pm->getTestProjectStructure()->segments_metadata);
    }
}
