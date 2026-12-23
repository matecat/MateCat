<?php

namespace Matecat\Core\Model\Segments;

use Matecat\TestHelpers\AbstractTest;
use Model\DataAccess\IDatabase;
use Model\FeaturesBase\FeatureSet;
use Model\Jobs\JobStruct;
use Model\Segments\SegmentRenderer;
use Model\Segments\SegmentUIStruct;
use PHPUnit\Framework\Attributes\Test;
use Utils\Tools\CatUtils;

/**
 * get-segments and the socket notifications both render through SegmentRenderer; these tests pin
 * the row-level rules both rely on.
 */
class SegmentRendererTest extends AbstractTest
{
    private function renderer(): SegmentRenderer
    {
        return new SegmentRenderer(
            new FeatureSet($this->createStub(IDatabase::class)),
            new JobStruct(['id' => 1, 'password' => 'pw', 'source' => 'en-US', 'target' => 'it-IT']),
            false,
            null,
        );
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function row(array $fields): SegmentUIStruct
    {
        return new SegmentUIStruct($fields + [
            'sid' => '7',
            'segment' => 'Hello world',
            'translation' => 'Ciao mondo',
            'status' => 'TRANSLATED',
            'source_chunk_lengths' => null,
            'target_chunk_lengths' => null,
            'data_ref_map' => null,
        ]);
    }

    #[Test]
    public function rendersPlainTextUnchangedAndFillsTheMissingChunkLengths(): void
    {
        $seg = $this->renderer()->render($this->row([]));

        $this->assertSame('Hello world', $seg['segment']);
        $this->assertSame('Ciao mondo', $seg['translation']);
        $this->assertSame([], $seg['source_chunk_lengths']);
        $this->assertSame(['len' => [0], 'statuses' => ['DRAFT']], $seg['target_chunk_lengths']);
        $this->assertFalse($seg['icu']);
    }

    /**
     * The query returns NULL instead of the translation of a NEW segment; the editor gets an
     * empty target.
     */
    #[Test]
    public function rendersTheNullTranslationOfANewSegmentAsEmpty(): void
    {
        $seg = $this->renderer()->render($this->row(['translation' => null, 'status' => 'NEW']));

        $this->assertSame('', $seg['translation']);
    }

    #[Test]
    public function decodesTheStoredJsonColumns(): void
    {
        $seg = $this->renderer()->render($this->row([
            'target_chunk_lengths' => '{"len":[0],"statuses":["TRANSLATED"]}',
            'data_ref_map' => '{"d1":"_"}',
        ]));

        $this->assertSame(['len' => [0], 'statuses' => ['TRANSLATED']], $seg['target_chunk_lengths']);
        $this->assertSame(['d1' => '_'], $seg['data_ref_map']);
    }

    /**
     * An XLIFF 2.0 placeholder shows the original data its dataRef points at.
     */
    #[Test]
    public function rendersAPlaceholderWithTheOriginalDataItPointsAt(): void
    {
        $segment = 'Pay <ph id="source1" dataRef="source1"/> now';
        $seg = $this->renderer()->render($this->row([
            'segment' => $segment,
            'translation' => $segment,
            'data_ref_map' => '{"source1":"${AMOUNT}"}',
        ]));

        $this->assertStringContainsString(base64_encode('${AMOUNT}'), $seg['segment']);
        $this->assertStringContainsString(base64_encode('${AMOUNT}'), $seg['translation']);
    }

    /**
     * A segment split in the editor is stored whole; its chunk lengths put the split marks back.
     */
    #[Test]
    public function reAppliesTheSplitOfASplitSegment(): void
    {
        $seg = $this->renderer()->render($this->row([
            'segment' => 'helloworld',
            'translation' => 'ciaomondo',
            'source_chunk_lengths' => '[0,5,5]',
            'target_chunk_lengths' => '{"len":[0,4,5],"statuses":["TRANSLATED","TRANSLATED"]}',
        ]));

        $this->assertSame('hello' . CatUtils::splitPlaceHolder . 'world', $seg['segment']);
        $this->assertSame('ciao' . CatUtils::splitPlaceHolder . 'mondo', $seg['translation']);
    }
}
