<?php

namespace Controller\API\App;

use Controller\Abstracts\JaguaController;
use DomainException;
use Controller\API\Commons\Exceptions\AuthenticationError;
use Controller\API\Commons\Validators\ChunkPasswordValidator;
use Controller\API\Commons\Validators\LoginValidator;
use Exception;
use InvalidArgumentException;
use Matecat\ICU\MessagePatternValidator;
use Matecat\SubFiltering\MateCatFilter;
use Model\Exceptions\NotFoundException;
use Model\Exceptions\ValidationError;
use Model\FeaturesBase\Hook\Event\Filter\RewriteContributionContextsEvent;
use Model\Files\FilesPartsDao;
use Model\Jobs\JobSettingsResolver;
use Model\Jobs\JobStruct;
use Model\Jobs\JobsMetadataMarshaller;
use Model\Jobs\MetadataDao;
use Model\Projects\MetadataDao as ProjectMetadataDao;
use Model\MTQE\Templates\DTO\MTQEWorkflowParams;
use Model\Projects\ProjectsMetadataMarshaller;
use Model\Segments\SegmentDao;
use Model\Segments\SegmentStruct;
use Model\Segments\SegmentOriginalDataDao;
use Model\Users\UserDao;
use ReflectionException;
use TypeError;
use Utils\Contribution\Get;
use Utils\Contribution\GetContributionRequest;
use Utils\Constants\SourcePages;
use Utils\Engines\Lara;
use Utils\LQA\ICUSourceSegmentDetector;
use Utils\Registry\AppConfig;
use Model\Projects\ProjectDao;
use Utils\TaskRunner\Exceptions\EndQueueException;
use Utils\TaskRunner\Exceptions\ReQueueException;
use Utils\Subfiltering\IcuCompliantHandlers;
use Utils\TmKeyManagement\Filter;

class GetContributionController extends JaguaController
{
    protected JobStruct $chunk;

    protected function registerValidators(): void
    {
        $this->appendValidator(new LoginValidator($this));

        // Resolve the job and its revision phase from the presented credential (password), not from a
        // spoofable Referer. ChunkPasswordValidator stamps source_page onto the chunk from whichever
        // password (translate or review) matched.
        $chunkValidator = new ChunkPasswordValidator($this);
        $chunkValidator->onSuccess(function () use ($chunkValidator) {
            $this->chunk = $chunkValidator->getChunk();
        });
        $this->appendValidator($chunkValidator);
    }

    /**
     * The revision phase is derived from the credential-resolved source_page stamped on the chunk
     * (see registerValidators), never from the request Referer.
     */
    private function isRevision(): bool
    {
        return ($this->chunk->getSourcePage() ?: SourcePages::SOURCE_PAGE_TRANSLATE) !== SourcePages::SOURCE_PAGE_TRANSLATE;
    }

    /**
     * @throws ReflectionException
     * @throws NotFoundException
     * @throws Exception
     * @throws TypeError
     */
    public function get(): void
    {
        $request = $this->validateTheRequest();

        $id_job = $request['id_job'];
        $id_segment = $request['id_segment'];

        $jobStruct = $this->chunk;
        $dataRefMap = (new SegmentOriginalDataDao($this->getDatabase()))->getSegmentDataRefMap($id_segment);

        $projectStruct = $jobStruct->getProject(new ProjectDao($this->getDatabase()));
        $this->featureSet->loadForProject($projectStruct);

        $id_client = $request['id_client'];
        $num_results = $request['num_results'];
        // Credential-resolved job password (was the client-declared current_password param).
        // Only feeds the async session/dedup key and a back-compat metadata lookup, never TM authz.
        $received_password = (string)$jobStruct->password;
        $concordance_search = $request['concordance_search'];
        $switch_languages = $request['switch_languages'];
        $cross_language = $request['cross_language'];
        $reasoning = $request['reasoning'];
        $lara_style = $request['lara_style'];

        if (empty($num_results)) {
            $num_results = AppConfig::$DEFAULT_NUM_RESULTS_FROM_TM;
        }

        $contributionRequest = new GetContributionRequest();
        $jobId = $jobStruct->id ?? throw new TypeError('Job ID must not be null');
        $jobPassword = $jobStruct->password ?? throw new TypeError('Job password must not be null');
        $subfiltering_handlers = (new MetadataDao($this->getDatabase()))->getSubfilteringCustomHandlers($jobId, $jobPassword);

        /**
         * MT settings are overridable per job so the project owner can change them after the
         * project has been created. A job row exists only where one was overridden; every other job
         * answers from the project's creation-time value — @see JobSettingsResolver. All keys are
         * fetched in one pass, with the dialect variants, which exist only on the job.
         */
        $jobSettings = (new JobSettingsResolver($this->getDatabase()))->resolveMany(
            $jobId,
            $jobPassword,
            (int)$projectStruct->id,
            [
                JobsMetadataMarshaller::LARA_STYLE->value,
                JobsMetadataMarshaller::MT_QUALITY_VALUE_IN_EDITOR->value,
                JobsMetadataMarshaller::DIALECT_VARIANTS->value,
            ],
            3600
        );

        // A style explicitly asked for in the request wins over the stored one: it is what the
        // editor is requesting for this single contribution.
        if (empty($lara_style)) {
            $lara_style = $jobSettings[JobsMetadataMarshaller::LARA_STYLE->value] ?? Lara::DEFAULT_STYLE;
        }

        $context_list_before = [];
        $context_list_after = [];

        // A concordance search has no stored segment behind it, so no source can be inspected and
        // the project handlers travel untouched. Everything else takes the decision below.
        $wire_handlers = $this->contributionHandlers($subfiltering_handlers, false);

        if (!$concordance_search) {
            // The stored contexts are read before the filter exists, because the stored source is
            // what decides the handler set: a segment carrying valid complex ICU is converted with
            // the ICU-compliant handlers only, and the same reduced list is what the TM is told,
            // so the matches come back encoded the way they were sent.
            $segmentsList = $this->fetchContributionContexts($request);
            $icuEnabled = (new ProjectMetadataDao($this->getDatabase()))->isIcuEnabled((int)$projectStruct->id);
            $sourceContainsIcu = $this->segmentSourceContainsIcu($icuEnabled, $jobStruct, $segmentsList);

            /** @var MateCatFilter $Filter */
            $Filter = MateCatFilter::getInstance($this->featureSet, $jobStruct->source, $jobStruct->target, $dataRefMap, $subfiltering_handlers, $sourceContainsIcu);

            $context_list_before = array_values(array_map(function (string $context) use ($Filter) {
                return $Filter->fromLayer2ToLayer1($context);
            }, $request['context_list_before'] ?? []));

            $context_list_after = array_values(array_map(function (string $context) use ($Filter) {
                return $Filter->fromLayer2ToLayer1($context);
            }, $request['context_list_after'] ?? []));

            $this->subfilterContributionContexts($request, $Filter, $segmentsList);
            $wire_handlers = $this->contributionHandlers($subfiltering_handlers, $sourceContainsIcu);

            $mtEvaluation = (new ProjectMetadataDao($this->getDatabase()))->setCacheTTL(3600)->getValue((int)$projectStruct->id, ProjectsMetadataMarshaller::MT_EVALUATION->value);
            if ($mtEvaluation === null) {
                //TODO REMOVE after a reasonable amount of time, this is for back compatibility, previously the mt_evaluation flag was on jobs metadata
                $mtEvaluation = (new MetadataDao($this->getDatabase()))->get(
                    $jobId,
                    $received_password,
                    ProjectsMetadataMarshaller::MT_EVALUATION->value,
                    60 * 60
                )?->value;
            }
            $contributionRequest->mt_evaluation = (bool)$mtEvaluation;
        }

        $file = (new FilesPartsDao($this->getDatabase()))->getBySegmentId($id_segment);
        $owner = (new UserDao($this->getDatabase()))->getProjectOwner($id_job) ?? throw new TypeError('Project owner not found');

        $contributionRequest->id_file = $file?->id;
        $contributionRequest->id_job = $id_job;
        $contributionRequest->password = $received_password;
        $contributionRequest->dataRefMap = $dataRefMap;
        $contributionRequest->contexts = [
            'context_before' => $request['context_before'] ?? null,
            'segment' => $request['text'],
            'context_after' => $request['context_after'] ?? null
        ];

        $contributionRequest->context_list_before = $context_list_before;
        $contributionRequest->context_list_after = $context_list_after;

        $contributionRequest->translation = $request['translation'] ?? null; // in the case of Lara Think

        $contributionRequest->setUser($owner);
        $contributionRequest->setJobStruct($jobStruct);
        $contributionRequest->setProjectStruct($projectStruct);
        $contributionRequest->lara_style = $lara_style;
        $contributionRequest->segmentId = $id_segment;
        $contributionRequest->id_client = $id_client;
        $contributionRequest->concordanceSearch = $concordance_search;
        $contributionRequest->fromTarget = $switch_languages;
        $contributionRequest->resultNum = $num_results;
        $contributionRequest->crossLangTargets = array_values($this->getCrossLanguages($cross_language));
        $projectMetadataDao = new ProjectMetadataDao($this->getDatabase());
        $contributionRequest->mt_quality_value_in_editor = (int)($jobSettings[JobsMetadataMarshaller::MT_QUALITY_VALUE_IN_EDITOR->value]
            ?? JobsMetadataMarshaller::DEFAULT_MT_QUALITY_VALUE);
        $contributionRequest->mt_qe_workflow_enabled = (bool)$projectMetadataDao->setCacheTTL(3600)->getValue((int)$projectStruct->id, ProjectsMetadataMarshaller::MT_QE_WORKFLOW_ENABLED->value);

        $mtQeParams = $projectMetadataDao->setCacheTTL(3600)->getValue((int)$projectStruct->id, ProjectsMetadataMarshaller::MT_QE_WORKFLOW_PARAMETERS->value);
        $contributionRequest->mt_qe_workflow_parameters = $mtQeParams instanceof MTQEWorkflowParams ? $mtQeParams->toArray() : null;
        $contributionRequest->subfiltering_handlers = $wire_handlers;

        if ($this->isRevision()) {
            $contributionRequest->userRole = Filter::ROLE_REVISOR;
        } else {
            $contributionRequest->userRole = Filter::ROLE_TRANSLATOR;
        }

        $jobsMetadataDao = new MetadataDao($this->getDatabase());
        $dialect_strict = $jobsMetadataDao->get($jobId, $jobPassword, JobsMetadataMarshaller::DIALECT_STRICT->value, 10 * 60);
        $mt_evaluation = $jobsMetadataDao->get($jobId, $jobPassword, 'mt_evaluation', 10 * 60);
        $public_tm_penalty = $jobsMetadataDao->get($jobId, $jobPassword, JobsMetadataMarshaller::PUBLIC_TM_PENALTY->value, 10 * 60);

        if ($public_tm_penalty !== null) {
            $contributionRequest->public_tm_penalty = (int)$public_tm_penalty->value;
        }

        if ($dialect_strict !== null) {
            $contributionRequest->dialect_strict = $dialect_strict->value == 1;
        }

        $contributionRequest->dialect_variants = $jobSettings[JobsMetadataMarshaller::DIALECT_VARIANTS->value] ?? [];

        if ($reasoning !== null) {
            $contributionRequest->reasoning = $reasoning;
        }

        if ($mt_evaluation !== null) {
            $contributionRequest->mt_evaluation = $mt_evaluation->value == 1;
        }

        $tm_prioritization = $jobsMetadataDao->get($jobId, $jobPassword, JobsMetadataMarshaller::TM_PRIORITIZATION->value, 10 * 60);

        if ($tm_prioritization !== null) {
            $contributionRequest->tm_prioritization = $tm_prioritization->value == 1;
        }

        if ($contributionRequest->concordanceSearch) {
            $contributionRequest->resultNum = 10;
        }

        if (!empty($request['lara_style_guideline_id'])) {
            $contributionRequest->lara_style_guideline_id = $request['lara_style_guideline_id'];
        }

        if (!empty($request['lara_model'])) {
            $contributionRequest->lara_model = $request['lara_model'];
        }

        $this->dispatchContribution($contributionRequest);

        $this->response->json([
            'errors' => [],
            'data' => [
                "message" => "OK",
                "id_client" => $id_client,
                "request" => [
                    'session_id' => $contributionRequest->getSessionId(),
                    'id_file' => (int)$contributionRequest->id_file,
                    'id_job' => (int)$contributionRequest->id_job,
                    'password' => $contributionRequest->password,
                    'contexts' => $contributionRequest->contexts,
                    'id_client' => $contributionRequest->id_client,
                    'userRole' => $contributionRequest->userRole,
                    'tm_prioritization' => $contributionRequest->tm_prioritization,
                    'mt_evaluation' => $contributionRequest->mt_evaluation,
                    'crossLangTargets' => $contributionRequest->crossLangTargets,
                    'fromTarget' => $contributionRequest->fromTarget,
                    'dialect_strict' => $contributionRequest->dialect_strict,
                    'dialect_variants' => (object)$contributionRequest->dialect_variants,
                    'segmentId' => $contributionRequest->segmentId ? (string)$contributionRequest->segmentId : null,
                    'resultNum' => (int)$contributionRequest->resultNum,
                    'lara_style' => $contributionRequest->lara_style,
                    'lara_style_guideline_id' => $contributionRequest->lara_style_guideline_id,
                    'lara_model' => $contributionRequest->lara_model,
                    'reasoning' => $contributionRequest->reasoning,
                    'concordanceSearch' => $contributionRequest->concordanceSearch,
                ]
            ]
        ]);
    }

    /**
     * @throws Exception
     */
    protected function dispatchContribution(GetContributionRequest $contributionRequest): void
    {
        Get::contribution($contributionRequest);
    }

    /**
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException
     * @throws TypeError
     */
    private function validateTheRequest(): array
    {
        $id_client = filter_var($this->request->param('id_client'), FILTER_SANITIZE_SPECIAL_CHARS, ['flags' => FILTER_FLAG_STRIP_LOW]) ?: '';
        $id_job = filter_var($this->request->param('id_job'), FILTER_SANITIZE_NUMBER_INT, ['filter' => FILTER_VALIDATE_INT, 'flags' => FILTER_REQUIRE_SCALAR]);
        $id_segment = filter_var($this->request->param('id_segment'), FILTER_SANITIZE_NUMBER_INT);  // FILTER_SANITIZE_NUMBER_INT leaves untouched segments id with the split flag. Ex: 123-1
        $num_results = filter_var($this->request->param('num_results'), FILTER_SANITIZE_NUMBER_INT, [
                'filter' => FILTER_VALIDATE_INT,
                'options' => [
                    'min_range' => 0,

                    // we don't want mt again, we already have Lara Think
                    // decrease the number of requested matches
                    'max_range' => AppConfig::$DEFAULT_NUM_RESULTS_FROM_TM - ($this->request->param('translation') ? 1 : 0)
                ],
                'flags' => FILTER_REQUIRE_SCALAR
            ]
        );
        $text = (string)filter_var($this->request->param('text'), FILTER_UNSAFE_RAW);
        $translation = (string)filter_var($this->request->param('translation'), FILTER_UNSAFE_RAW); // in the case of Lara Think
        $concordance_search = filter_var($this->request->param('is_concordance'), FILTER_VALIDATE_BOOLEAN);
        $reasoning = filter_var($this->request->param('reasoning'), FILTER_VALIDATE_BOOLEAN);
        $switch_languages = filter_var($this->request->param('from_target'), FILTER_VALIDATE_BOOLEAN);
        $context_before = filter_var($this->request->param('context_before'), FILTER_UNSAFE_RAW) ?: '';
        $context_after = filter_var($this->request->param('context_after'), FILTER_UNSAFE_RAW) ?: '';
        $context_list_before = filter_var($this->request->param('context_list_before'), FILTER_UNSAFE_RAW) ?: '';
        $context_list_after = filter_var($this->request->param('context_list_after'), FILTER_UNSAFE_RAW) ?: '';
        $id_before = filter_var($this->request->param('id_before'), FILTER_SANITIZE_NUMBER_INT);
        $id_after = filter_var($this->request->param('id_after'), FILTER_SANITIZE_NUMBER_INT);
        $cross_language = filter_var($this->request->param('cross_language'), FILTER_SANITIZE_SPECIAL_CHARS, ['flags' => FILTER_FORCE_ARRAY]);
        $text = trim($text);
        $translation = trim($translation);
        $lara_style = filter_var($this->request->param('lara_style'), FILTER_SANITIZE_SPECIAL_CHARS, ['flags' => FILTER_FLAG_STRIP_LOW]);
        $lara_style_guideline_id = filter_var($this->request->param('lara_style_guideline_id'), FILTER_SANITIZE_SPECIAL_CHARS, ['flags' => FILTER_FLAG_STRIP_LOW]);
        $lara_model = filter_var($this->request->param('lara_model'), FILTER_SANITIZE_SPECIAL_CHARS, ['flags' => FILTER_FLAG_STRIP_LOW]);

        if (!$concordance_search) {
            //execute these lines only in segment contribution search,
            //in case of user concordance search skip these lines
            //because the segment can be optional
            if (empty($id_segment)) {
                throw new InvalidArgumentException("Missing id_segment", -1);
            }
        }

        // Allowing "0" as text
        if (empty($text) and $text != "0") {
            throw new InvalidArgumentException("Missing text", -2);
        }

        if (empty($id_job)) {
            throw new InvalidArgumentException("Missing id job", -3);
        }

        if (empty($id_client)) {
            throw new InvalidArgumentException("Missing id_client", -5);
        }

        // validate Lara model
        if (!empty($lara_model)) {
            $lara_model = Lara::validateLaraModel($lara_model);
        }

        // validate Lara style
        if (!empty($lara_style)) {
            $lara_style = Lara::validateLaraStyle($lara_style);
        }

        return [
            'id_client' => $id_client,
            'id_job' => (int)$id_job,
            'id_segment' => $id_segment,
            'num_results' => $num_results,
            'text' => $text,
            'translation' => $translation,
            'concordance_search' => $concordance_search,
            'switch_languages' => $switch_languages,
            'context_before' => $context_before,
            'context_after' => $context_after,
            'id_before' => $id_before,
            'id_after' => $id_after,
            'cross_language' => $cross_language,
            'lara_style' => $lara_style,
            'lara_style_guideline_id' => $lara_style_guideline_id,
            'lara_model' => $lara_model,
            'reasoning' => $reasoning,
            'context_list_after' => json_decode($context_list_after, true),
            'context_list_before' => json_decode($context_list_before, true),
        ];
    }

    /**
     * Reads the stored contexts and lets the features rewrite them. Nothing is converted here:
     * the Layer 0 source this returns is what decides the handler set the conversion runs with.
     *
     * @param array<string, mixed> $request
     *
     * @return object{id_before: ?SegmentStruct, id_segment: ?SegmentStruct, id_after: ?SegmentStruct}
     *
     * @throws AuthenticationError
     * @throws EndQueueException
     * @throws NotFoundException
     * @throws ReQueueException
     * @throws ReflectionException
     * @throws ValidationError
     * @throws Exception
     */
    private function fetchContributionContexts(array &$request): object
    {
        //Get contexts
        $segmentsList = (new SegmentDao($this->getDatabase()))->setCacheTTL(60 * 60 * 24)->getContextAndSegmentByIDs(
            [
                'id_before' => $request['id_before'],
                'id_segment' => $request['id_segment'],
                'id_after' => $request['id_after']
            ]
        );

        $rewriteContributionContextsEvent = new RewriteContributionContextsEvent($segmentsList, $request);
        $this->featureSet->dispatch($rewriteContributionContextsEvent);
        $request = $rewriteContributionContextsEvent->getRequestData();

        return $rewriteContributionContextsEvent->getSegmentsList();
    }

    /**
     * @param array<string, mixed> $request
     * @param object{id_before: ?SegmentStruct, id_segment: ?SegmentStruct, id_after: ?SegmentStruct} $segmentsList
     *
     * @throws Exception
     */
    private function subfilterContributionContexts(array &$request, MateCatFilter $Filter, object $segmentsList): void
    {
        if ($segmentsList->id_before) {
            $request['context_before'] = $Filter->fromLayer0ToLayer1($segmentsList->id_before->segment);
        }

        if ($segmentsList->id_segment) {
            $request['text'] = $Filter->fromLayer0ToLayer1($segmentsList->id_segment->segment);
        }

        if ($segmentsList->id_after) {
            $request['context_after'] = $Filter->fromLayer0ToLayer1($segmentsList->id_after->segment);
        }
    }

    /**
     * ICU presence is a property of the single segment, not of the project, so the segment the
     * editor asked matches for is the one that answers. A concordance search has no stored
     * segment behind it and never gets here.
     *
     * @param object{id_before: ?SegmentStruct, id_segment: ?SegmentStruct, id_after: ?SegmentStruct} $segmentsList
     *
     * @throws DomainException
     */
    private function segmentSourceContainsIcu(bool $icuEnabled, JobStruct $chunk, object $segmentsList): bool
    {
        if (empty($segmentsList->id_segment)) {
            return false;
        }

        return ICUSourceSegmentDetector::sourceContainsIcu(
            new MessagePatternValidator((string)$chunk->source, (string)$segmentsList->id_segment->segment),
            $icuEnabled
        );
    }

    /**
     * The list travels with the request because MyMemory decodes what it receives back to Layer 0
     * with the very same handlers, and re-encodes its matches with them. Sending the project list
     * for a segment converted with the ICU-compliant one would have the matches come back with the
     * ICU arguments wrapped in PH tags, and the Layer 1 to Layer 2 transition has no PH restore to
     * undo it.
     *
     * @param array<int|string, mixed>|null $subfilteringHandlers
     *
     * @return list<mixed>|null
     */
    private function contributionHandlers(?array $subfilteringHandlers, bool $sourceContainsIcu): ?array
    {
        if ($sourceContainsIcu) {
            return IcuCompliantHandlers::reduceToIcuCompliant($subfilteringHandlers);
        }

        return $subfilteringHandlers !== null ? array_values($subfilteringHandlers) : null;
    }

    /**
     * Remove voids
     * ("en-GB," => [0 => 'en-GB'])
     *
     * @param string|array<int|string, mixed> $cross_language
     *
     * @return list<string>
     */
    private function getCrossLanguages(string|array $cross_language): array
    {
        if (is_array($cross_language) && !empty($cross_language)) {
            return explode(",", rtrim((string)$cross_language[0], ','));
        }

        return [];
    }
}
