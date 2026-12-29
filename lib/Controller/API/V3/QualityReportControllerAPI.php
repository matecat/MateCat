<?php
/**
 * Created by PhpStorm.
 * User: fregini
 * Date: 1/26/16
 * Time: 2:32 PM
 */

namespace Controller\API\V3;

use Controller\Abstracts\JaguaController;
use Controller\API\Commons\Validators\ChunkPasswordValidator;
use Controller\API\Commons\Validators\LoginValidator;
use Controller\Traits\ChunkNotFoundHandlerTrait;
use DivisionByZeroError;
use Exception;
use InvalidArgumentException;
use Matecat\Jagua\Exceptions\LockedResponseException;
use Matecat\Jagua\Exceptions\ResponseAlreadySentException;
use Model\Analysis\Constants\MatchConstantsFactory;
use Model\Files\FilesInfoUtility;
use Model\Projects\MetadataDao as ProjectMetadataDao;
use Model\Projects\ProjectDao;
use Model\Segments\SegmentDao;
use Model\Projects\ProjectsMetadataMarshaller;
use Model\Projects\ProjectStruct;
use Model\QualityReport\QualityReportModel;
use Model\QualityReport\QualityReportSegmentModel;
use Model\QualityReport\QualityReportSegmentStruct;
use PDOException;
use Plugins\Features\ReviewExtended\ReviewUtils;
use Plugins\Features\TranslationEvents\Model\TranslationEventDao;
use ReflectionException;
use TypeError;
use Utils\Registry\AppConfig;

class QualityReportControllerAPI extends JaguaController
{
    use ChunkNotFoundHandlerTrait;

    const int DEFAULT_PER_PAGE = 20;
    const int MAX_PER_PAGE = 200;

    /**
     * @var ProjectStruct
     */
    protected ProjectStruct $project;

    protected function createQualityReportModel(): QualityReportModel
    {
        return new QualityReportModel($this->chunk, $this->getDatabase());
    }

    /**
     * @throws Exception
     */
    public function show(): void
    {
        $this->return404IfTheJobWasDeleted();
        $model = $this->createQualityReportModel();
        $model->setDateFormat('c');

        $this->response->json([
            'quality-report' => $model->getStructure()
        ]);
    }

    /**
     * @throws Exception
     * @throws DivisionByZeroError
     * @throws TypeError
     */
    public function segments(bool $isForUI = false): void
    {
        $this->return404IfTheJobWasDeleted();
        $this->renderSegments($isForUI);
    }

    /**
     * @param bool $isForUI
     *
     * @throws Exception
     * @throws DivisionByZeroError
     * @throws TypeError
     */
    protected function renderSegments(bool $isForUI = false): void
    {
        $this->project = $this->chunk->getProject(new ProjectDao($this->getDatabase()));

        $projectMetadataDao = new ProjectMetadataDao($this->getDatabase());
        $mt_qe_workflow_enabled = (bool)($projectMetadataDao->setCacheTTL(3600)->getValue((int)$this->project->id, ProjectsMetadataMarshaller::MT_QE_WORKFLOW_ENABLED->value) ?? false);
        $matchConstantsClass = MatchConstantsFactory::getInstance($mt_qe_workflow_enabled);

        $ref_segment = (int)$this->request->param('ref_segment');
        $where = $this->request->param('where');
        $step = (int)$this->request->param('step');

        /** @var array<string, mixed> $filter */
        $filter = $this->request->param('filter', []);

        if (empty($ref_segment)) {
            $ref_segment = 0;
        }

        if (empty($where)) {
            $where = "after";
        }

        if (empty($step)) {
            $step = self::DEFAULT_PER_PAGE;
        }

        if ($step > self::MAX_PER_PAGE) {
            $step = self::MAX_PER_PAGE;
        }

        $qrSegmentModel = new QualityReportSegmentModel($this->chunk, $this->getDatabase());
        $options = ['filter' => $filter];
        $segments_ids = $qrSegmentModel->getSegmentsIdForQR($step, $ref_segment, $where, $options);

        if (count($segments_ids) > 0) {
            if ($this->chunk->id === null) {
                throw new Exception('Job id is null');
            }

            $segmentTranslationEventDao = new TranslationEventDao($this->getDatabase());
            $ttlArray = $segmentTranslationEventDao->setCacheTTL(60 * 5)->getTteForSegments($segments_ids, $this->chunk->id);
            $segments = $qrSegmentModel->getSegmentsForQR(array_values($segments_ids), $isForUI);

            $filesInfoUtility = new FilesInfoUtility($this->chunk, $this->getDatabase());
            $filesInfo = $filesInfoUtility->getInfo(false);

            $mt_qe_workflow_enabled = (bool)($projectMetadataDao->setCacheTTL(3600)->getValue((int)$this->project->id, ProjectsMetadataMarshaller::MT_QE_WORKFLOW_ENABLED->value) ?? false);
            $segments = $this->_formatSegments($segments, $ttlArray ?? [], $filesInfo, $mt_qe_workflow_enabled);

            $this->response->json([
                'workflow_type' => $matchConstantsClass::getWorkflowType(),
                'segments' => $segments,
                'first_segment' => (int)$filesInfo['first_segment'],
                'last_segment' => (int)$filesInfo['last_segment'],
                '_params' => [
                    'ref_segment' => !empty($ref_segment) ? $ref_segment : null,
                    'where' => $this->request->param('where'),
                    'step' => !empty($this->request->param('step')) ? $step : null,
                    'filter' => $this->request->param('filter'),
                ],
                '_links' => $this->_getPaginationLinks(array_values($segments_ids), $step, $filter)
            ]);
        } else {
            $this->response->json(['segments' => []]);
        }
    }

    /**
     * @param list<int> $segments_id
     * @param int $step
     * @param array<string, mixed>|null $filter
     *
     * @return array<string, float|int|string|null>
     * @throws Exception
     * @throws DivisionByZeroError
     * @throws PDOException
     */
    private function _getPaginationLinks(array $segments_id, int $step, ?array $filter = null): array
    {
        $url = parse_url($_SERVER['REQUEST_URI']);
        if ($url === false) {
            throw new Exception('Invalid request URI');
        }

        $path = $url['path'] ?? '';
        $total = count($this->chunk->getSegments(new SegmentDao($this->getDatabase())));
        $pages = ceil($total / $step);

        $links = [
            "base" => AppConfig::$HTTPHOST,
            'last_segment_id' => (int)end($segments_id),
            "pages" => $pages,
            "items_per_page" => $step,
            "total_items" => $total,
            "self" => $_SERVER['REQUEST_URI'],
            "next" => null,
            "prev" => null,
        ];

        $filter_query = http_build_query(['filter' => array_filter(empty($filter) ? [] : $filter)]);
        if ($this->chunk->job_last_segment > end($segments_id)) {
            $links['next'] = $path . "?ref_segment=" . end($segments_id) . ($step != self::DEFAULT_PER_PAGE ? "&step=" . $step : null) . (!empty($filter_query) ? "&" . $filter_query :
                    null);
        }

        if ($this->chunk->job_first_segment < reset($segments_id)) {
            $links['prev'] = $path . "?ref_segment=" . (reset($segments_id) - ($step + 1)) . ($step != self::DEFAULT_PER_PAGE ? "&step=" . $step : null) . (!empty(
                $filter_query
                ) ? "&" . $filter_query : null);
        }

        return $links;
    }

    /**
     * Change the response JSON to remove source_page property and change it to revision number.
     *
     * @param QualityReportSegmentStruct[] $segments
     * @param array<int, mixed> $ttlArray
     * @param array<string, mixed> $filesInfo
     * @param bool $mt_qe_workflow_enabled
     *
     * @return array<int, array<string, mixed>>
     * @throws DivisionByZeroError
     */
    private function _formatSegments(array $segments, array $ttlArray, array $filesInfo, bool $mt_qe_workflow_enabled = false): array
    {
        $outputArray = [];

        $matchConstants = MatchConstantsFactory::getInstance($mt_qe_workflow_enabled);

        foreach ($segments as $segment) {
            $seg = [];
            $seg['comments'] = $segment->comments;
            $seg['dataRefMap'] = $segment->dataRefMap;
            $seg['edit_distance'] = $segment->edit_distance;
            // Deprecated alias of 'locked', kept for existing API consumers
            $seg['ice_locked'] = $segment->locked;
            $seg['ice_modified'] = $segment->ice_modified;
            $seg['is_pre_translated'] = $segment->is_pre_translated;
            $seg['issues'] = $segment->issues;
            $seg['history'] = $segment->history;
            $seg['last_revisions'] = $segment->last_revisions;
            $seg['last_translation'] = $segment->last_translation;
            $seg['locked'] = $segment->locked;
            $seg['match_type'] = $matchConstants::toExternalMatchTypeName($segment->match_type);
            $seg['parsed_time_to_edit'] = $segment->parsed_time_to_edit;
            $seg['pee'] = $segment->pee;
            $seg['pee_translation_revise'] = $segment->pee_translation_revise;
            $seg['pee_translation_suggestion'] = $segment->pee_translation_suggestion;
            $seg['raw_word_count'] = $segment->raw_word_count;
            $seg['segment'] = $segment->segment;
            $seg['segment_hash'] = $segment->segment_hash;
            $seg['id'] = $segment->sid;
            $seg['source_page'] = $segment->source_page;
            $seg['status'] = $segment->status;
            $seg['suggestion'] = $segment->suggestion;
            $seg['suggestion_match'] = $segment->suggestion_match;
            $seg['suggestion_source'] = $segment->suggestion_source;
            $seg['suggestion_ice'] = $segment->isSuggestionICE();
            $seg['target'] = $segment->target;
            $seg['translation'] = $segment->translation;
            $seg['version'] = $segment->version;
            $seg['version_number'] = $segment->version_number;
            $seg['warnings'] = $segment->warnings;

            // add fileInfo
            foreach ($filesInfo['files'] as $file) {
                if ($file['id'] == $segment->id_file) {
                    $seg['file'] = $file;
                }
            }

            // add tte
            $tte = $this->getTteArrayForSegment($ttlArray, $segment->sid);
            $seg['time_to_edit'] = $tte['total'];
            $seg['time_to_edit_translation'] = $tte['translation'];
            $seg['time_to_edit_revise'] = $tte['revise'];
            $seg['time_to_edit_revise_2'] = $tte['revise_2'];
            $seg['secs_per_word'] = $this->getSecsPerWord($segment);
            $seg['revision_number'] = ReviewUtils::sourcePageToRevisionNumber($segment->source_page);

            ksort($seg);

            $outputArray[] = $seg;
        }

        return $outputArray;
    }

    /**
     * @param array<int, mixed> $tteArray
     * @param int $sid
     *
     * @return array<string, int>
     */
    private function getTteArrayForSegment(array $tteArray, int $sid): array
    {
        $return = [];

        foreach ($tteArray as $tte) {
            if ($sid === (int)$tte->id_segment) {
                switch ($tte->source_page) {
                    default:
                    case '1':
                        $key = 'translation';
                        break;

                    case '2':
                        $key = 'revise';
                        break;

                    case '3':
                        $key = 'revise_2';
                        break;
                }

                $return[$key] = (int)$tte->tte;
            }
        }

        if (false === isset($return['translation'])) {
            $return['translation'] = 0;
        }

        if (false === isset($return['revise'])) {
            $return['revise'] = 0;
        }

        if (false === isset($return['revise_2'])) {
            $return['revise_2'] = 0;
        }

        $return['total'] = $return['translation'] + $return['revise'] + $return['revise_2'];

        return $return;
    }

    /**
     * @param QualityReportSegmentStruct $segment
     *
     * @return float|int
     * @throws DivisionByZeroError
     */
    private function getSecsPerWord(QualityReportSegmentStruct $segment): float|int
    {
        $tte = ($segment->time_to_edit) / 1000;
        $raw_word_count = $segment->raw_word_count;

        return $tte / $raw_word_count;
    }


    /**
     * @throws ReflectionException
     * @throws LockedResponseException
     * @throws ResponseAlreadySentException
     * @throws InvalidArgumentException
     */
    public function general(): void
    {
        $project = $this->chunk->getProject(new ProjectDao($this->getDatabase()));
        $this->response->json([
            'project' => $project,
            'job' => $this->chunk,
        ]);
    }

    protected function registerValidators(): void
    {
        $this->appendValidator(new LoginValidator($this));
        $Validator = new ChunkPasswordValidator($this);
        $Validator->onSuccess(function () use ($Validator): void {
            $this->chunk = $Validator->getChunk();
        });
        $this->appendValidator($Validator);
    }

}
