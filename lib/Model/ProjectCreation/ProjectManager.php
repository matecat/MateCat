<?php

namespace Model\ProjectCreation;

use Controller\API\Commons\Exceptions\AuthenticationError;
use DomainException;
use Exception;
use Matecat\ICU\MessagePatternValidator;
use Matecat\SubFiltering\MateCatFilter;
use Model\ActivityLog\ActivityLogStruct;
use Model\Concerns\LogsMessages;
use Model\ConnectedServices\GDrive\Session;
use Model\DataAccess\IDatabase;
use Model\Exceptions\NotFoundException;
use Model\Exceptions\ValidationError;
use Model\FeaturesBase\BasicFeatureStruct;
use Model\FeaturesBase\FeatureSet;
use Model\FeaturesBase\Hook\Event\Filter\DecodeInstructionsEvent;
use Model\FeaturesBase\Hook\Event\Filter\HandleJsonNotesBeforeInsertEvent;
use Model\FeaturesBase\Hook\Event\Run\BeforeProjectCreationEvent;
use Model\FeaturesBase\Hook\Event\Run\PostProjectCreateEvent;
use Model\FeaturesBase\Hook\Event\Run\ValidateProjectCreationEvent;
use Model\Files\MetadataDao;
use Model\FilesStorage\AbstractFilesStorage;
use Model\FilesStorage\FilesStorageFactory;
use Model\FilesStorage\S3FilesStorage;
use Model\Jobs\JobStruct;
use Model\Projects\MetadataDao as ProjectsMetadataDao;
use Model\Projects\ProjectDao;
use Model\Projects\ProjectsMetadataMarshaller;
use Model\Projects\ProjectStruct;
use Model\Segments\SegmentMetadataMapper;
use Model\Teams\TeamDao;
use Model\Teams\TeamStruct;
use Model\Users\UserStruct;
use Model\Xliff\DTO\XliffRulesModel;
use PDOException;
use Plugins\Features\SecondPassReview;
use ReflectionException;
use RuntimeException;
use Throwable;
use TypeError;
use Utils\ActiveMQ\AMQHandler;
use Utils\ActiveMQ\WorkerClient;
use Utils\AsyncTasks\Workers\ActivityLogWorker;
use Utils\Constants\ProjectStatus;
use Utils\Constants\TranslationStatus;
use Utils\Logger\LoggerFactory;
use Utils\LQA\ICUSourceSegmentDetector;
use Utils\Registry\AppConfig;
use Utils\TaskRunner\Exceptions\EndQueueException;
use Utils\TaskRunner\Exceptions\ReQueueException;
use Utils\TMS\TMSService;
use Utils\Tools\Utils;
use Utils\Url\CanonicalRoutes;
use View\API\Commons\Error;

class ProjectManager
{
    use LogsMessages;

    /**
     * Counter from the total number of segments in the project with the flag (show_in_cattool == true)
     */
    protected int $show_in_cattool_segs_counter = 0;
    protected int $files_word_count = 0;
    protected int $total_segments = 0;
    /** @var array<string, int> */
    protected array $min_max_segments_id = [];

    protected ProjectStructure $projectStructure;

    protected TMSService $tmxServiceWrapper;

    protected string $uploadDir;

    /*
       flag used to indicate TMX check status:
       0-not to check, or check passed
       1-still checking, but no useful TM for this project have been found, so far (no one matches this project langpair)
     */

    protected ProjectStruct $project;

    protected ?Session $gdriveSession = null;

    protected FeatureSet $features;

    protected IDatabase $dbHandler;

    protected MateCatFilter $filter;

    /**
     * Sibling of $filter carrying only the ICU-compliant handlers. Built on first use,
     * because most projects never hit an ICU segment.
     */
    protected ?MateCatFilter $icuFilter = null;

    protected MetadataDao $filesMetadataDao;

    /**
     * Lazily created extractor for segment extraction.
     */
    protected ?SegmentExtractor $segmentExtractor = null;

    protected ?TmKeyService $tmKeyService = null;

    protected ?SegmentStorageService $segmentStorageService = null;

    protected ?ProjectManagerModel $projectManagerModel = null;

    protected ?JobCreationService $jobCreationService = null;

    protected ?FileInsertionService $fileInsertionService = null;

    protected ?QAProcessor $qaProcessor = null;

    /**
     * ProjectManager constructor.
     *
     * @param ProjectStructure $projectStructure
     * @param IDatabase $dbHandler
     * @throws ReflectionException
     * @throws Exception
     */
    public function __construct(ProjectStructure $projectStructure, IDatabase $dbHandler)
    {
        $this->logger = LoggerFactory::getLogger('project_manager');

        $this->projectStructure = $projectStructure;

        $this->dbHandler = $dbHandler;

        //get the TMX management component from the factory
        $this->tmxServiceWrapper = new TMSService($this->dbHandler);

        $this->features = new FeatureSet($this->dbHandler, $this->getRequestedFeatures());

        if (!empty($this->projectStructure->id_customer)) {
            $this->features->loadAutoActivableOwnerFeatures($this->projectStructure->id_customer);
        }

        /** @var MateCatFilter $filter */
        $filter = MateCatFilter::getInstance(
            $this->features,
            $this->projectStructure->source_language,
            (string)json_encode($this->projectStructure->target_language),
            [],
            json_decode($this->projectStructure->subfiltering_handlers ?? 'null')
        );
        $this->filter = $filter;

        // sync array_files_meta
        $array_files_meta = [];
        foreach ($this->projectStructure->array_files_meta as $fileMeta) {
            if (in_array($fileMeta['basename'], $this->projectStructure->array_files)) {
                $array_files_meta[] = $fileMeta;
            }
        }

        $this->projectStructure->array_files_meta = $array_files_meta;

        $this->filesMetadataDao = new MetadataDao($this->dbHandler);
    }

    /**
     * Get or lazily create the SegmentExtractor instance.
     * The same instance is reused across all files so counters accumulate.
     */
    protected function getSegmentExtractor(): SegmentExtractor
    {
        return $this->segmentExtractor ??= new SegmentExtractor(
            $this->projectStructure,
            $this->filter,
            $this->features,
            $this->filesMetadataDao,
            new SegmentMetadataMapper(),
            $this->dbHandler,
            $this->logger,
        );
    }

    /**
     * Get or lazily create the TmKeyService instance.
     */
    protected function getTmKeyService(): TmKeyService
    {
        return $this->tmKeyService ??= new TmKeyService(
            $this->tmxServiceWrapper,
            $this->dbHandler,
            $this->logger,
            fn(string $fileName) => $this->getSingleS3QueueFile($fileName),
        );
    }


    /**
     * Get or lazily create the SegmentStorageService instance.
     * The same instance is reused across all files so min/max IDs accumulate.
     */
    protected function getSegmentStorageService(): SegmentStorageService
    {
        return $this->segmentStorageService ??= new SegmentStorageService(
            $this->dbHandler,
            $this->features,
            $this->logger,
            $this->getProjectManagerModel(),
        );
    }

    /**
     * Get or lazily create the ProjectManagerModel instance.
     */
    protected function getProjectManagerModel(): ProjectManagerModel
    {
        return $this->projectManagerModel ??= new ProjectManagerModel(
            $this->dbHandler,
            $this->logger,
        );
    }

    /**
     * Get or lazily create the JobCreationService instance.
     */
    protected function getJobCreationService(): JobCreationService
    {
        return $this->jobCreationService ??= new JobCreationService(
            $this->features,
            $this->logger,
            $this->dbHandler,
        );
    }

    /**
     * Get or lazily create the QAProcessor instance.
     */
    protected function getQAProcessor(): QAProcessor
    {
        return $this->qaProcessor ??= new QAProcessor(
            $this->filter,
            $this->features,
            (bool) ($this->projectStructure->metadata[ProjectsMetadataMarshaller::ICU_ENABLED->value] ?? false),
        );
    }

    /**
     * Get or lazily create the FileInsertionService instance.
     */
    protected function getFileInsertionService(): FileInsertionService
    {
        return $this->fileInsertionService ??= new FileInsertionService(
            $this->getProjectManagerModel(),
            $this->filesMetadataDao,
            $this->gdriveSession,
            fn(string $fileName) => $this->getSingleS3QueueFile($fileName),
            $this->logger,
        );
    }

    /**
     * @return list<BasicFeatureStruct>
     */
    protected function getRequestedFeatures(): array
    {
        $features = [];
        $projectFeatures = $this->projectStructure->project_features;
        foreach ($projectFeatures as $feature) {
            if ($feature instanceof BasicFeatureStruct) {
                $features[] = $feature;
            } else {
                $features[] = new BasicFeatureStruct((array)$feature);
            }
        }

        return $features;
    }

    public function setTeam(TeamStruct $team): void
    {
        $this->projectStructure->team = $team;
        $this->projectStructure->id_team = $team->id;
    }


    /**
     * Save features in project metadata
     * @throws ReflectionException
     * @throws PDOException
     */
    protected function saveFeaturesInMetadata(): void
    {
        $dao = $this->getProjectsMetadataDao();

        $featureCodes = $this->features->getCodes();
        if (!empty($featureCodes)) {
            $dao->set(
                (int)$this->projectStructure->id_project,
                ProjectsMetadataMarshaller::FEATURES_KEY->value,
                implode(',', $featureCodes)
            );
        }
    }

    /**
     * Persist project-level metadata options via ProjectMetadataService.
     *
     * @throws Exception
     */
    protected function saveMetadata(): void
    {
        $service = $this->getProjectMetadataService();
        $service->save($this->projectStructure, $this->features);
    }

    /**
     * Get a ProjectMetadataService instance — overridable in tests.
     */
    protected function getProjectMetadataService(): ProjectMetadataService
    {
        return new ProjectMetadataService($this->getProjectsMetadataDao(), $this->logger);
    }

    /**
     * Get a ProjectsMetadataDao instance — overridable in tests.
     */
    protected function getProjectsMetadataDao(): ProjectsMetadataDao
    {
        return new ProjectsMetadataDao($this->dbHandler);
    }

    /**
     * Creates a record in the projects table and instantiates the project struct
     * internally.
     *
     * @throws ReflectionException|Exception
     */
    private function createProjectRecord(): void
    {
        $this->project = $this->getProjectManagerModel()->createProjectRecord(
            $this->projectStructure,
            $this->projectStructure->id_team,
            $this->projectStructure->status ?? ProjectStatus::STATUS_NEW,
            $this->projectStructure->id_assignee,
        );
    }

    /**
     * @throws AuthenticationError
     * @throws EndQueueException
     * @throws Exception
     * @throws NotFoundException
     * @throws PDOException
     * @throws ReQueueException
     * @throws ReflectionException
     * @throws ValidationError
     */
    protected function checkForProjectAssignment(): void
    {
        if (!empty($this->projectStructure->uid)) {
            //if this is a logged user, set the user as project assignee
            $this->projectStructure->id_assignee = $this->projectStructure->uid;

            /**
             * Normalize a team (array or TeamStruct) into TeamStruct
             */
            $teamData = $this->projectStructure->team instanceof TeamStruct
                ? $this->projectStructure->team->getArrayCopy()
                : (array)$this->projectStructure->team;
            $this->projectStructure->team = new TeamStruct($teamData);

            //clean the cache for the team member list of assigned projects
            $teamDao = $this->getTeamDao();
            $teamDao->destroyCacheAssigneeWithProjectsByTeam($this->projectStructure->team);
        }
    }

    /**
     * Get a TeamDao instance — overridable in tests.
     */
    protected function getTeamDao(): TeamDao
    {
        return new TeamDao($this->dbHandler);
    }

    /**
     * Run the whole creation. A failure before the commit records one error for the user, deletes the
     * records written so far and ends the queue message. A failure after it keeps the project.
     *
     * @throws EndQueueException
     * @throws Exception
     * @throws TypeError
     */
    public function createProject(): void
    {
        $fs = FilesStorageFactory::create();

        try {
            // Normalize xliff_parameters: after queue deserialization this arrives as
            // a plain array because XliffRulesModel::$ruleSets is private and
            // RecursiveArrayCopy::toArray() only sees public properties.
            if (!$this->projectStructure->xliff_parameters instanceof XliffRulesModel) {
                try {
                    $this->projectStructure->xliff_parameters = XliffRulesModel::fromArray(
                        is_array($this->projectStructure->xliff_parameters) ? $this->projectStructure->xliff_parameters : []
                    );
                } catch (DomainException $e) {
                    throw new ProjectCreationException(ProjectCreationError::INVALID_XLIFF_PARAMETERS, $e->getMessage(), $e);
                }
            }

            $this->initGdriveSession();
            $this->validateBeforeCreation();

            $firstTMXFileName = $this->sortFilesWithTmxFirst();
            $this->getTmKeyService()->setPrivateTMKeys($this->projectStructure, $firstTMXFileName);

            $linkFiles = $this->resolveUploadDirAndGetHashes($fs);
            $this->getTmKeyService()->pushTMXToMyMemory($this->projectStructure, $this->uploadDir);

            $this->getFileInsertionService()->registerNativeXliffsAsConverted(
                $fs, $this->projectStructure, $this->uploadDir, $linkFiles
            );
            $this->zipFileHandling($linkFiles);

            $this->resolveFilesExtractSegmentsAndStoreData($fs, $linkFiles);
            $this->finalizeProjectInTransaction();
        } catch (Throwable $e) {
            [$code, $message] = $this->describeCreationFailure($e);

            // Skipped on a validation failure: the validators have already recorded why the project is invalid.
            if (empty($this->projectStructure->result['errors'])) {
                $this->projectStructure->addError($code, $message);
            }

            // The id goes in the error line: the cleanup below removes every row that names it, unless another run
            // inserted the project, and its own lines are debug only.
            $this->logger->error(
                "Project creation failed: project " . $this->projectStructure->id_project,
                (new Error($e))->render(true)
            );
            $this->clearFailedProject();

            // Ack, never requeue: a second run would create the project again.
            throw new EndQueueException($e->getMessage(), $code, $e);
        } finally {
            // Ensure the upload directory is cleaned up even when an exception
            // interrupts project creation, preventing orphaned temp files.
            if (isset($this->uploadDir)) {
                $this->cleanupUploadDirectory($fs);
            }
        }

        // The project is committed: a failure from here on keeps it.
        // The activity log runs only now, so a finalize that rolls back never reports PROJECT_CREATED.
        // Best effort: whatever it throws, the creation goes on to populateResult() and reports the project.
        try {
            $this->pushActivityLog();
        } catch (Throwable $e) {
            $this->log("**** Activity Log failed for project {$this->projectStructure->id_project}. ****", $e);
        }

        // Built only now: the worker publishes the result whatever happens, and a rolled-back
        // project must not be reported as created.
        try {
            $this->populateResult();
        } catch (Throwable $e) {
            [$code, $message] = $this->describeCreationFailure($e);
            $this->projectStructure->addError($code, $message);
            $this->logger->error("Project created, but its result could not be built", (new Error($e))->render(true));

            throw new EndQueueException($e->getMessage(), $code, $e);
        }
    }

    /**
     * Initialize a Google Drive session if a UID is present in the session data.
     * @throws Exception
     * @throws TypeError
     */
    private function initGdriveSession(): void
    {
        if (!empty($this->projectStructure->session['uid'])) {
            // Rehydrated from the queue payload, which crossed the queue as json and so arrives as an
            // array. Passed to the Session explicitly now rather than left for it to find under the
            // 'user' key: that key is gone from the php session, and this array is a different thing
            // that merely shares its shape — the project-creation payload, not a live session.
            $actingUser = new UserStruct($this->projectStructure->session['user']);

            $this->projectStructure->session['user'] = $actingUser;
            $this->gdriveSession = Session::getInstanceForCLI($this->dbHandler, $this->projectStructure->session, $actingUser);
        }
    }

    /**
     * Run all pre-creation validations (assignment, quality framework, feature hooks).
     * Aborts with EndQueueException if any errors are found.
     *
     * @throws AuthenticationError
     * @throws EndQueueException
     * @throws NotFoundException
     * @throws PDOException
     * @throws ReQueueException
     * @throws ReflectionException
     * @throws ValidationError
     * @throws Exception
     */
    private function validateBeforeCreation(): void
    {
        // set creation date now
        $this->projectStructure->create_date = date('Y-m-d H:i:s');

        // A pre-confirmed 100% or 101% match stored as APPROVED2 needs the second revision phase,
        // whose chunk reviews are created only at project creation (PostProjectCreateEvent).
        if (
            ($this->projectStructure->pretranslate_101 && $this->projectStructure->pretranslate_101_status === TranslationStatus::STATUS_APPROVED2)
            || ($this->projectStructure->pretranslate_100 && $this->projectStructure->pretranslate_100_status === TranslationStatus::STATUS_APPROVED2)
        ) {
            $this->projectStructure->create_2_pass_review = true;
        }

        $this->checkForProjectAssignment();

        SecondPassReview::loadAndValidateQualityFramework($this->projectStructure);
        $this->features->dispatch(new ValidateProjectCreationEvent($this->projectStructure));

        if (count($this->projectStructure->result['errors']) > 0) {
            $this->log($this->projectStructure->result['errors']);

            throw new EndQueueException("Invalid project found.");
        }
    }

    /**
     * Sort array_files so TMX/glossary files come first. Returns the first TMX filename (or empty string).
     */
    private function sortFilesWithTmxFirst(): string
    {
        $sortedFiles = [];
        $sortedMeta = [];
        $firstTMXFileName = "";

        foreach ($this->projectStructure->array_files as $pos => $fileName) {
            $meta = $this->projectStructure->array_files_meta[$pos] ?? [];

            if (!empty($meta['getMemoryType'])) {
                if (!empty($meta['isTMX'])) {
                    $firstTMXFileName = (empty($firstTMXFileName) ? $fileName : null);
                }

                array_unshift($sortedFiles, $fileName);
                array_unshift($sortedMeta, $meta);
            } else {
                $sortedFiles[] = $fileName;
                $sortedMeta[] = $meta;
            }
        }

        $this->projectStructure->array_files = $sortedFiles;
        $this->projectStructure->array_files_meta = $sortedMeta;

        return $firstTMXFileName ?? '';
    }

    /**
     * Resolve the upload directory from config + upload token, and retrieve file hashes from storage.
     *
     * @return array<string, mixed> The link files structure with conversion hashes and zip hashes.
     */
    private function resolveUploadDirAndGetHashes(AbstractFilesStorage $fs): array
    {
        $this->uploadDir = AppConfig::$QUEUE_PROJECT_REPOSITORY . DIRECTORY_SEPARATOR . $this->projectStructure->uploadToken;
        $this->log($this->uploadDir);

        $linkFiles = $fs->getHashesFromDir($this->uploadDir);
        $this->log($linkFiles);

        return $linkFiles;
    }

    /**
     * Resolve and insert files, extract segments, create project record, store segments,
     * create jobs, insert pre-translations, and write analysis data.
     * Tolerates individual file extraction failures in multi-file projects.
     * A failure leaves the records written so far to createProject(), which deletes them.
     *
     * @param array<string, mixed> $linkFiles
     *
     * @throws Exception
     * @throws TypeError
     */
    private function resolveFilesExtractSegmentsAndStoreData(
        AbstractFilesStorage $fs,
        array $linkFiles
    ): void {
        $totalFilesStructure = $this->getFileInsertionService()->resolveAndInsertFiles(
            $fs, $this->projectStructure, $linkFiles
        );

        $this->extractSegmentsFromFiles($totalFilesStructure);

        if ($this->total_segments === 0) {
            throw new ProjectCreationException(
                ProjectCreationError::NO_TRANSLATABLE_TEXT,
                "No translatable content found in any uploaded file. The project cannot be created."
            );
        }

        if ($this->files_word_count > AppConfig::$MAX_SOURCE_WORDS) {
            throw new ProjectCreationException(
                ProjectCreationError::MAX_WORDS_EXCEEDED,
                "Matecat is unable to create your project. Please contact us at " . AppConfig::$SUPPORT_MAIL . ", we will be happy to help you!"
            );
        }

        $this->features->dispatch(new BeforeProjectCreationEvent(
            $this->projectStructure,
            [
                'total_project_segments' => $this->total_segments,
                'files_raw_wc' => $this->files_word_count,
            ]
        ));

        $this->createProjectRecord();
        $this->saveFeaturesInMetadata();
        $this->saveMetadata();

        foreach ($totalFilesStructure as $fid => $empty) {
            $this->storeSegments($fid);
        }

        $jobs = $this->createJobs();
        $this->linkFilesAndInsertPreTranslations($jobs);

        if (!empty($this->projectStructure->notes)) {
            $this->insertSegmentNotesForFile();
        }

        if (!empty($this->projectStructure->context_group)) {
            $this->insertContextsForFile();
        }

        $this->projectStructure->translations = [];

        $this->writeFastAnalysisData();

        $this->insertFileInstructions($totalFilesStructure);
    }

    /**
     * Iterate over the files structure, extracting segments from each file.
     *
     * Files that contain no translatable text are silently removed from the
     * structure (by reference) as long as at least one other file remains.
     * If the last file also fails, the exception is re-thrown so the caller
     * can handle it as a project-level error.
     *
     * @param array<int, array<string, mixed>> $totalFilesStructure
     *
     * @throws Exception
     * @throws TypeError
     */
    private function extractSegmentsFromFiles(array &$totalFilesStructure): void
    {
        $exceptionsFound = 0;
        foreach ($totalFilesStructure as $fid => $file_info) {
            try {
                $this->extractSegments($fid, $file_info);
            } catch (Exception $e) {
                $this->log($totalFilesStructure);
                $this->log("Count fileSt.: " . count($totalFilesStructure));
                $this->log("Exceptions: " . $exceptionsFound);
                $this->log("Failed to parse " . $file_info['original_filename'], $e);

                if ($e instanceof ProjectCreationException && $e->getCode() === ProjectCreationError::NO_TRANSLATABLE_TEXT->value && count($totalFilesStructure) > 1 && $exceptionsFound < count($totalFilesStructure)) {
                    $exceptionsFound += 1;
                    unset($totalFilesStructure[$fid]);
                    continue;
                }

                throw $e;
            }
        }
    }

    /**
     * The code and message to record for a failed project creation.
     *
     * A ProjectCreationException was thrown for the user, so its code and message are shown as they are.
     * Anything else is an internal failure, whatever its code: other subsystems throw with the same
     * numbers, so its message stays in the log and the user gets the generic error.
     *
     * @return array{int, string}
     */
    private function describeCreationFailure(Throwable $e): array
    {
        if ($e instanceof ProjectCreationException) {
            return [$e->getCode(), $e->getMessage()];
        }

        return [ProjectCreationError::CREATION_FAILED->value, 'Project creation failed. Please try again.'];
    }

    /**
     * Populate the result structure with success data.
     *
     * @throws Exception
     */
    private function populateResult(): void
    {
        if (AppConfig::$VOLUME_ANALYSIS_ENABLED) {
            $this->projectStructure->result['analyze_url'] = $this->getAnalyzeURL();
        }

        $this->projectStructure->result['code'] = 1;
        $this->projectStructure->result['data'] = "OK";
        $this->projectStructure->result['ppassword'] = $this->projectStructure->ppassword;
        $this->projectStructure->result['password'] = $this->projectStructure->array_jobs['job_pass'];
        $this->projectStructure->result['id_job'] = $this->projectStructure->array_jobs['job_list'];
        $this->projectStructure->result['job_segments'] = $this->projectStructure->array_jobs['job_segments'];
        $this->projectStructure->result['id_project'] = $this->projectStructure->id_project;
        $this->projectStructure->result['project_name'] = $this->projectStructure->project_name;
        $this->projectStructure->result['source_language'] = $this->projectStructure->source_language;
        $this->projectStructure->result['target_language'] = $this->projectStructure->target_language;
        $this->projectStructure->result['status'] = $this->projectStructure->status;
    }

    /**
     * Insert file-level instruction notes, matching files back to their original order.
     *
     * @param array<int, array<string, mixed>> $totalFilesStructure
     *
     * @throws Exception
     *
     * @throws TypeError
     */
    private function insertFileInstructions(array $totalFilesStructure): void
    {
        $array_files = $this->projectStructure->array_files;

        foreach ($totalFilesStructure as $fid => $file_info) {
            foreach ($array_files as $index => $filename) {
                if ($file_info['original_filename'] === $filename) {
                    if (isset($this->projectStructure->instructions[$index]) && !empty($this->projectStructure->instructions[$index])) {
                        $this->insertInstructions($fid, $this->projectStructure->instructions[$index]);
                    }
                }
            }
        }
    }

    /**
     * Finalize the project: evict caches, run post-create hooks, update analysis status.
     * @throws Exception
     * @throws Throwable the write runs inside a transaction scope, which aborts the transaction on
     *                   any throw and re-throws the original, whatever its type
     */
    private function finalizeProjectInTransaction(): void
    {
        $status = (AppConfig::$VOLUME_ANALYSIS_ENABLED) ? ProjectStatus::STATUS_NEW : ProjectStatus::STATUS_NOT_TO_ANALYZE;

        if ($this->show_in_cattool_segs_counter == 0) {
            $this->log("Segment Search: No segments in this project - \n");
            $status = ProjectStatus::STATUS_EMPTY;
        }

        $this->projectStructure->status = $status;

        // The scope stays the outermost one here. This runs in the project-creation daemon, at the
        // end of a creation that has already allocated its sequence ids, so there is no caller
        // transaction for it to join and nothing above it to widen.
        $this->dbHandler->transaction(function () use ($status): void {
            (new ProjectDao($this->dbHandler))->destroyCache((int)$this->projectStructure->id_project, $this->projectStructure->ppassword);

            $this->features->dispatch(new PostProjectCreateEvent($this->projectStructure));

            $projectId = $this->projectStructure->id_project
                ?? throw new RuntimeException('Project id must be available before updating analysis status');

            (new ProjectDao($this->dbHandler))->updateAnalysisStatus(
                $projectId,
                $status,
                $this->files_word_count * count($this->projectStructure->array_jobs['job_languages'])
            );
        });
    }

    /**
     * Delete the upload directory via the storage abstraction.
     */
    private function cleanupUploadDirectory(AbstractFilesStorage $fs): void
    {
        try {
            $this->log('Deleting upload directory: ' . $this->uploadDir);
            $fs->deleteQueue($this->uploadDir);
        } catch (Exception $e) {
            $output = "Exception: " . $e->getMessage() . "\n";
            $output .= "REQUEST URI: " . ($_SERVER['REQUEST_URI'] ?? '(unavailable)') . "\n";
            $output .= "REQUEST: " . print_r($_REQUEST, true) . "\n";
            $output .= "Trace:\n" . $e->getTraceAsString() . "\n";

            $this->log($output, $e);

            try {
                Utils::sendErrMailReport($output, $e->getMessage());
            } catch (Exception) {
            }
        }
    }

    /**
     * @param string $fileName
     *
     * @throws Exception
     * @throws TypeError
     */
    public function getSingleS3QueueFile(string $fileName): void
    {
        $fs = FilesStorageFactory::create();

        if (false === is_dir($this->uploadDir)) {
            mkdir($this->uploadDir, 0755);
        }

        /** @var S3FilesStorage $fs */
        $client = $fs::getStaticS3Client();
        $params['bucket'] = AppConfig::$AWS_STORAGE_BASE_BUCKET;
        $params['key'] = $fs::getQueueObjectKey((string)$fs->getTheLastPartOfKey($this->uploadDir), $fileName);
        $params['save_as'] = "$this->uploadDir/$fileName";
        $client->downloadItem($params);
    }

    /**
     * Best-effort deletion of the records a failed creation has written. A cleanup failure is logged,
     * never thrown, so it cannot hide the creation failure.
     */
    private function clearFailedProject(): void
    {
        $idProject = $this->projectStructure->id_project;

        if (empty($idProject)) {
            $this->log("No project ID available — nothing to clean up.");

            return;
        }

        try {
            // A redelivered message carries the id of a project another run inserted: one that finished, or one
            // still running if the broker redelivered while it worked. This run fails before the insert (the upload
            // directory is gone) or on it (duplicate key), and deleting by id would remove that project. The files
            // rows this run inserted before the projects insert (resolveAndInsertFiles()) stay under that id.
            // Known cost: a first run killed mid-creation (SIGKILL, OOM) after its insert cannot be told from a live
            // one, so its partial rows stay too. Also skipped, and left behind: this run's own row when
            // createProjectRecord() throws after its commit (the read-back came up empty), because $this->project is
            // then never set. Both stay NOT_READY_FOR_ANALYSIS, hidden from the project lists; to find them:
            // SELECT id FROM projects WHERE status_analysis = 'NOT_READY_FOR_ANALYSIS' AND create_date < NOW() - INTERVAL 1 DAY
            if (!isset($this->project) && $this->getProjectManagerModel()->projectExists($idProject)) {
                $this->logger->warning("Project $idProject was inserted by another run: cleanup skipped");

                return;
            }

            $this->log("Deleting Records.");
            $this->getProjectManagerModel()->deleteProject($idProject);
            $this->log("Cascade-deleted project ID: " . $idProject);
        } catch (Throwable $cleanupError) {
            $this->log(
                "Cleanup failed for project ID $idProject: " . $cleanupError->getMessage(),
                $cleanupError,
            );
        }
    }

    /**
     * Layer 0 to Layer 1 for the fast-analysis payload.
     *
     * The payload written here is what every MT/TM call of the analysis eventually
     * receives, so the handler set must be chosen the same way the editor chooses it
     * when it renders the same segment: a source carrying valid complex ICU syntax is
     * converted with the ICU-compliant handlers only, otherwise the project handlers
     * would wrap ICU arguments in PH tags and the pattern would stop parsing as ICU.
     *
     * @throws Exception
     * @throws TypeError
     */
    protected function subfilterForAnalysis(string $segment, bool $isIcuSource): string
    {
        return ($isIcuSource ? $this->icuCompliantFilter() : $this->filter)->fromLayer0ToLayer1($segment);
    }

    /**
     * Whether the raw source is an ICU message, by the same rule the editor applies:
     * ICU is enabled on the project and the pattern carries valid complex syntax.
     *
     * ICU presence is a property of the single segment, not of the project, hence the
     * per-segment decision.
     *
     * @throws DomainException
     */
    protected function sourceIsIcuMessage(string $rawSource): bool
    {
        $icuEnabled = (bool)($this->projectStructure->metadata[ProjectsMetadataMarshaller::ICU_ENABLED->value] ?? false);
        if (!$icuEnabled) {
            return false;
        }

        return ICUSourceSegmentDetector::sourceContainsIcu(
            new MessagePatternValidator((string)$this->projectStructure->source_language, $rawSource),
            true
        );
    }

    /**
     * @throws Exception
     * @throws TypeError
     */
    private function icuCompliantFilter(): MateCatFilter
    {
        if ($this->icuFilter === null) {
            /** @var MateCatFilter $icuFilter */
            $icuFilter = MateCatFilter::getInstance(
                $this->features,
                $this->projectStructure->source_language,
                (string)json_encode($this->projectStructure->target_language),
                [],
                json_decode($this->projectStructure->subfiltering_handlers ?? 'null'),
                true
            );
            $this->icuFilter = $icuFilter;
        }

        return $this->icuFilter;
    }

    /**
     * Fills in the per-segment fields of one fast-analysis row.
     *
     * `icu_source` records the decision taken here so the TM query can ship the same
     * reduced handler list the text was built with: MyMemory decodes what we send and
     * re-encodes the matches with the handlers it is given, and it has no ICU flag of
     * its own, so the full project list would bring the arguments back wrapped in PH
     * tags.
     *
     * @param array<string, mixed> $segmentElement
     *
     * @return array<string, mixed>
     *
     * @throws DomainException
     * @throws Exception
     * @throws TypeError
     */
    protected function decorateFastAnalysisSegment(array $segmentElement, string $job_id_passes): array
    {
        unset($segmentElement['internal_id']);
        unset($segmentElement['xliff_mrk_id']);
        unset($segmentElement['show_in_cattool']);

        $isIcuSource = $this->sourceIsIcuMessage((string)$segmentElement['segment']);

        $segmentElement['jsid'] = $segmentElement['id'] . "-" . $job_id_passes;
        $segmentElement['source'] = $this->projectStructure->source_language;
        $segmentElement['target'] = implode(",", $this->projectStructure->array_jobs['job_languages']);
        $segmentElement['payable_rates'] = $this->projectStructure->array_jobs['payable_rates'];
        $segmentElement['icu_source'] = $isIcuSource;
        $segmentElement['segment'] = $this->subfilterForAnalysis((string)$segmentElement['segment'], $isIcuSource);

        return $segmentElement;
    }

    /**
     * Writes the fast analysis payload: the segments the editor shows, in order.
     *
     * The TM analysis queries each segment with its neighbours in this list as context, while the
     * editor queries with the neighbours it shows. A hidden segment (show_in_cattool 0) left in the
     * list becomes the context of the segments around it, so a 101% match the editor finds falls to
     * 100% in the analysis. Pre-translations remove hidden segments too, but they run only when the
     * files carry translations.
     *
     * @throws DomainException
     * @throws Exception
     * @throws TypeError
     */
    protected function writeFastAnalysisData(): void
    {
        $this->getSegmentStorageService()->cleanSegmentsMetadata($this->projectStructure);

        $job_id_passes = ltrim(
            array_reduce(
                array_keys($this->projectStructure->array_jobs['job_segments']),
                function ($acc, $value) {
                    $acc .= "," . strtr((string)$value, '-', ':');

                    return $acc;
                },
                ''
            ),
            ","
        );

        foreach ($this->projectStructure->segments_metadata as &$segmentElement) {
            $segmentElement = $this->decorateFastAnalysisSegment($segmentElement, $job_id_passes);
        }
        unset($segmentElement); // break the reference to the last array element to avoid accidental overwrites

        $fs = $this->fastAnalysisStorage();
        $fs->storeFastAnalysisFile((string)$this->project->id, $this->projectStructure->segments_metadata);

        $this->logger->debug("Stored fast analysis data for project {$this->project->id} with " . count($this->projectStructure->segments_metadata) . " segments.");

        //free memory
        $this->projectStructure->segments_metadata = [];
    }

    /**
     * The storage the fast analysis payload is written to; tests replace it.
     *
     * @throws Exception
     * @throws TypeError
     */
    protected function fastAnalysisStorage(): AbstractFilesStorage
    {
        return FilesStorageFactory::create();
    }

    /**
     * The caller, createProject(), catches and logs any failure.
     *
     * @throws Exception
     */
    protected function pushActivityLog(): void
    {
        $activity = new ActivityLogStruct();
        $activity->id_project = $this->projectStructure->id_project;
        $activity->action = ActivityLogStruct::PROJECT_CREATED;
        $activity->ip = $this->projectStructure->user_ip ?? '';
        $activity->uid = $this->projectStructure->uid;
        $activity->event_date = date('Y-m-d H:i:s');

        WorkerClient::enqueueWithClient(
            AMQHandler::getNewInstanceForDaemons(),
            'ACTIVITYLOG',
            ActivityLogWorker::class,
            $activity->toArray(),
            ['persistent' => WorkerClient::$_HANDLER->persistent]
        );
    }

    /**
     * @throws Exception
     */
    public function getAnalyzeURL(): string
    {
        return CanonicalRoutes::analyze(
            [
                'project_name' => $this->projectStructure->project_name,
                'id_project' => $this->projectStructure->id_project,
                'password' => $this->projectStructure->ppassword
            ],
            [
                'http_host' => (is_null($this->projectStructure->HTTP_HOST) ?
                    AppConfig::$HTTPHOST :
                    $this->projectStructure->HTTP_HOST
                ),
            ]
        );
    }

    /**
     * @param array<string, mixed> $linkFiles
     *
     * @throws Exception
     * @throws TypeError
     */
    protected function zipFileHandling(array $linkFiles): void
    {
        $fs = FilesStorageFactory::create();

        //begin with zip hashes manipulation
        foreach ($linkFiles['zipHashes'] as $zipHash) {
            $result = $fs->linkZipToProject(
                $this->projectStructure->create_date,
                $zipHash,
                (string)$this->projectStructure->id_project
            );

            if (!$result) {
                $this->log("Failed to store the ZIP file $zipHash - \n");
                throw new ProjectCreationException(ProjectCreationError::ZIP_STORE_FAILED, "Failed to store the original ZIP $zipHash ");
                //Exit
            }
        } //end zip hashes manipulation

    }

    /**
     * @return list<JobStruct>
     * @throws Exception
     * @throws TypeError
     */
    protected function createJobs(): array
    {
        return $this->getJobCreationService()->createJobsForTargetLanguages(
            $this->projectStructure,
            $this->min_max_segments_id,
            $this->files_word_count,
        );
    }

    /**
     * For each created job, link project files and insert any pre-translations.
     *
     * @param list<JobStruct> $jobs
     * @throws Exception
     * @throws TypeError
     */
    private function linkFilesAndInsertPreTranslations(array $jobs): void
    {
        $this->getJobCreationService()->linkFilesAndInsertPreTranslations(
            $jobs,
            $this->projectStructure,
            $this->gdriveSession,
            $this->getSegmentStorageService(),
            $this->getQAProcessor(),
        );
    }

    /**
     * Extract sources and pre-translations from a xliff file and put them in Database.
     *
     * @param array<string, mixed> $file_info
     *
     * @throws Exception
     * @throws TypeError
     */
    protected function extractSegments(int $fid, array $file_info): void
    {
        $this->getSegmentExtractor()->extract($fid, $file_info, $this->projectStructure);
        $this->syncCountersFromExtractor();
    }

    /**
     * Copy the accumulated counters from the SegmentExtractor back to instance properties.
     */
    private function syncCountersFromExtractor(): void
    {
        $extractor = $this->getSegmentExtractor();
        $this->files_word_count = $extractor->getFilesWordCount();
        $this->total_segments = $extractor->getTotalSegments();
        $this->show_in_cattool_segs_counter = $extractor->getShowInCattoolSegsCounter();
    }

    /**
     * @param array<string, mixed>|string $value
     *
     * @throws AuthenticationError
     * @throws EndQueueException
     * @throws Exception
     * @throws NotFoundException
     * @throws ReQueueException
     * @throws ReflectionException
     * @throws ValidationError
     * @throws TypeError
     */
    protected function insertInstructions(int $fid, array|string $value): void
    {
        $event = new DecodeInstructionsEvent($value);
        $this->features->dispatch($event);
        $value = $event->getValue();

        $this->filesMetadataDao->insert((int)$this->projectStructure->id_project, $fid, 'instructions', (string)$value);
    }

    /**
     * Store segments for a file — delegates to SegmentStorageService.
     * @throws Exception
     * @throws TypeError
     */
    protected function storeSegments(int $fid): void
    {
        $this->getSegmentStorageService()->storeSegments($fid, $this->projectStructure);
        $this->min_max_segments_id = $this->getSegmentStorageService()->getMinMaxSegmentsId();
    }

    /**
     * @throws Exception
     * @throws TypeError
     */
    private function insertSegmentNotesForFile(): void
    {
        $event = new HandleJsonNotesBeforeInsertEvent($this->projectStructure);
        $this->features->dispatch($event);
        $this->projectStructure = $event->getProjectStructure();
        $this->getProjectManagerModel()->bulkInsertSegmentNotesAndMetadata($this->projectStructure->notes);
    }

    /**
     * @throws ProjectCreationException
     * @throws PDOException
     */
    private function insertContextsForFile(): void
    {
        $this->getProjectManagerModel()->bulkInsertContextsGroups(
            (int)$this->projectStructure->id_project,
            $this->projectStructure->context_group,
        );
    }

}
