<?php

namespace Model\Segments;

use Exception;
use Matecat\ICU\MessagePatternValidator;
use Matecat\SubFiltering\MateCatFilter;
use Model\FeaturesBase\FeatureSet;
use Model\Jobs\JobStruct;
use RuntimeException;
use Utils\LQA\ICUSourceSegmentDetector;
use Utils\Tools\CatUtils;

/**
 * Turns a segment row read from the database into the form the editor renders: chunk lengths
 * decoded, split marks re-applied, source and target converted from layer 0 to layer 2, and the
 * target's tag ids realigned on the source.
 *
 * get-segments and the live socket notifications both go through here, so a tab that receives a
 * segment over the socket gets exactly what it would have got by reloading the page.
 */
class SegmentRenderer
{
    private const string EMPTY_TARGET_CHUNK_LENGTHS = '{"len":[0],"statuses":["DRAFT"]}';

    /**
     * @param array<int|string, mixed>|null $subfilteringCustomHandlers the job's handlers, from
     *                                                                  JobMetadataDao::getSubfilteringCustomHandlers()
     */
    public function __construct(
        private readonly FeatureSet $featureSet,
        private readonly JobStruct $job,
        private readonly bool $icuEnabled,
        private readonly ?array $subfilteringCustomHandlers,
    ) {
    }

    /**
     * Renders the row in place.
     *
     * The query that reads it returns NULL instead of the translation when the status is NEW, and
     * the editor gets an empty string for it.
     *
     * @throws RuntimeException
     * @throws Exception
     */
    public function render(SegmentUIStruct $seg): SegmentUIStruct
    {
        if ($seg['source_chunk_lengths'] === null) {
            $seg['source_chunk_lengths'] = '[]';
        }
        if ($seg['target_chunk_lengths'] === null) {
            $seg['target_chunk_lengths'] = self::EMPTY_TARGET_CHUNK_LENGTHS;
        }
        if (is_string($seg['source_chunk_lengths'])) {
            $seg['source_chunk_lengths'] = json_decode($seg['source_chunk_lengths'], true);
        }
        if (is_string($seg['target_chunk_lengths'])) {
            $seg['target_chunk_lengths'] = json_decode($seg['target_chunk_lengths'], true);
        }

        // inject original data ref map (FOR XLIFF 2.0)
        $data_ref_map = is_string($seg['data_ref_map']) ? json_decode($seg['data_ref_map'], true) : $seg['data_ref_map'];
        $seg['data_ref_map'] = $data_ref_map;

        $string_contains_icu = false;
        if ($this->icuEnabled) {
            $analyzer = new MessagePatternValidator(
                language: $this->job->source,
                patternString: $seg['segment']
            );
            $string_contains_icu = ICUSourceSegmentDetector::sourceContainsIcu($analyzer, $this->icuEnabled);
        }

        $Filter = MateCatFilter::getInstance(
            $this->featureSet,
            $this->job->source,
            $this->job->target,
            $data_ref_map ?? [],
            $this->subfilteringCustomHandlers,
            $string_contains_icu
        );

        if (!$Filter instanceof MateCatFilter) {
            throw new RuntimeException('Expected MateCatFilter instance');
        }

        $seg['icu'] = $string_contains_icu;

        $seg['segment'] = $Filter->fromLayer0ToLayer1(
            CatUtils::reApplySegmentSplit($seg['segment'], $seg['source_chunk_lengths']) ?? ''
        );

        $seg['translation'] = $Filter->fromLayer0ToLayer1(
            CatUtils::reApplySegmentSplit($seg['translation'], $seg['target_chunk_lengths']['len']) ?? ''
        );

        $seg['translation'] = $Filter->fromLayer1ToLayer2($Filter->realignIDInLayer1($seg['segment'], $seg['translation']));
        $seg['segment'] = $Filter->fromLayer1ToLayer2($seg['segment']);

        return $seg;
    }
}
