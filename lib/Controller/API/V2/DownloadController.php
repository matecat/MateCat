<?php

namespace Controller\API\V2;

use Controller\Abstracts\AbstractDownloadController;
use Controller\API\Commons\Exceptions\AuthenticationError;
use Controller\API\Commons\Exceptions\ExternalServiceException;
use Controller\Views\TemplateDecorator\DownloadOmegaTOutputDecorator;
use Exception;
use Google_Client;
use Google_Service_Drive_DriveFile;
use InvalidArgumentException;
use Matecat\XliffParser\Exception\NotSupportedVersionException;
use Matecat\XliffParser\Exception\NotValidFileException;
use Matecat\XliffParser\Utils\Files as XliffFiles;
use Matecat\XliffParser\XliffParser;
use Matecat\XliffParser\XliffUtils\XliffProprietaryDetect;
use Model\ActivityLog\Activity;
use Model\ActivityLog\ActivityLogStruct;
use Model\ConnectedServices\ConnectedServiceDao;
use Model\ConnectedServices\ConnectedServiceStruct;
use Model\ConnectedServices\GDrive\GDriveTokenVerifyModel;
use Model\ConnectedServices\GDrive\RemoteFileService;
use Model\ConnectedServices\Oauth\Google\GoogleProvider;
use Model\Conversion\Filters;
use Model\Conversion\ZipArchiveHandler;
use Model\Exceptions\NotFoundException;
use Model\Exceptions\ValidationError;
use Model\FeaturesBase\FeatureSet;
use Model\FilesStorage\AbstractFilesStorage;
use Model\FilesStorage\FsFilesStorage;
use Model\Jobs\JobDao;
use Model\Jobs\JobStruct;
use Model\LQA\ChunkReviewDao;
use Model\Projects\ProjectDao;
use Model\RemoteFiles\RemoteFileDao;
use Model\Segments\SegmentDao;
use PDOException;
use ReflectionException;
use RuntimeException;
use Throwable;
use TypeError;
use Utils\Logger\LoggerFactory;
use Utils\Redis\RedisHandler;
use Utils\Registry\AppConfig;
use Utils\TaskRunner\Exceptions\EndQueueException;
use Utils\TaskRunner\Exceptions\ReQueueException;
use Utils\Tools\CatUtils;
use Utils\Tools\Utils;
use Utils\XliffReplacer\SilentXliffReplacerCallback;
use Utils\XliffReplacer\XliffReplacerCallback;
use View\API\Commons\ZipContentObject;

class DownloadController extends AbstractDownloadController
{

    protected ?string $download_type = null;
    protected JobStruct $job;
    protected bool $forceXliff = false;
    protected ?string $downloadToken = null;

    /**
     * @var RemoteFileService
     */
    protected RemoteFileService $remoteFileService;

    protected bool $openOriginalFiles = false;
    protected ?int $id_file = null;

    protected ?bool $thereIsARemoteFile = null;

    /**
     * @var Google_Service_Drive_DriveFile[]
     */
    protected array $remoteFiles = [];

    const int FILES_CHUNK_SIZE = 3;

    private ?bool $disableErrorCheck = null;
    private ?RemoteFileDao $remoteFileDao = null;

    private function getRemoteFileDao(): RemoteFileDao
    {
        return $this->remoteFileDao ??= new RemoteFileDao($this->getDatabase());
    }

    /**
     * @throws AuthenticationError
     * @throws EndQueueException
     * @throws Exception
     * @throws NotFoundException
     * @throws NotSupportedVersionException
     * @throws NotValidFileException
     * @throws ReQueueException
     * @throws ReflectionException
     * @throws TypeError
     * @throws ValidationError
     */
    public function index(): void
    {
        $this->downloadFile();
    }

    /**
     * @throws AuthenticationError
     * @throws EndQueueException
     * @throws Exception
     * @throws NotFoundException
     * @throws NotSupportedVersionException
     * @throws NotValidFileException
     * @throws ReQueueException
     * @throws ReflectionException
     * @throws TypeError
     * @throws ValidationError
     */
    public function forceXliff(): void
    {
        $this->downloadFile(true);
    }

    /**
     * @param bool $forceXliff
     *
     * @throws AuthenticationError
     * @throws EndQueueException
     * @throws Exception
     * @throws NotFoundException
     * @throws NotSupportedVersionException
     * @throws NotValidFileException
     * @throws ReQueueException
     * @throws ReflectionException
     * @throws TypeError
     * @throws ValidationError
     */
    private function downloadFile(bool $forceXliff = false): void
    {
        set_time_limit(180);

        $__postInput = filter_var_array($this->request->params(), [
            'filename' => [
                'filter' => FILTER_SANITIZE_SPECIAL_CHARS,
                'flags' => FILTER_FLAG_STRIP_LOW | FILTER_FLAG_STRIP_HIGH
            ],
            'id_file' => ['filter' => FILTER_SANITIZE_NUMBER_INT],
            'id_job' => ['filter' => FILTER_SANITIZE_NUMBER_INT],
            'download_type' => [
                'filter' => FILTER_SANITIZE_SPECIAL_CHARS,
                'flags' => FILTER_FLAG_STRIP_LOW | FILTER_FLAG_STRIP_HIGH
            ],
            'password' => [
                'filter' => FILTER_SANITIZE_SPECIAL_CHARS,
                'flags' => FILTER_FLAG_STRIP_LOW | FILTER_FLAG_STRIP_HIGH
            ],
            'downloadToken' => [
                'filter' => FILTER_SANITIZE_SPECIAL_CHARS,
                'flags' => FILTER_FLAG_STRIP_LOW | FILTER_FLAG_STRIP_HIGH
            ],
            'forceXliff' => [],
            'original' => ['filter' => FILTER_SANITIZE_NUMBER_INT],
            'disableErrorCheck' => ['filter' => FILTER_VALIDATE_BOOLEAN],

        ]);

        $this->_user_provided_filename = $__postInput['filename'] ?: null;

        $this->id_file = !empty($__postInput['id_file']) ? (int)$__postInput['id_file'] : null;
        $this->id_job = (int)($__postInput['id_job'] ?? 0);
        $this->download_type = $__postInput['download_type'] ?: null;
        $this->password = (string)($__postInput['password'] ?? '');
        $this->downloadToken = $__postInput['downloadToken'] ?: null;

        $this->disableErrorCheck = (!empty($__postInput['disableErrorCheck']) && $__postInput['disableErrorCheck'] == 1);
        $this->forceXliff = (!empty($__postInput['forceXliff']) && $__postInput['forceXliff'] == 1);
        $this->openOriginalFiles = (!empty($__postInput['original']) && $__postInput['original'] == 1);

        if ($forceXliff) {
            $this->forceXliff = true;
        }

        $this->featureSet = new FeatureSet($this->getDatabase());

        try {
            $this->processDownload();
            $this->finalize($forceXliff);
        } finally {
            $this->deleteWorkDir();
        }
    }

    /**
     * Process the download of the file
     *
     * @return void
     * @throws AuthenticationError
     * @throws NotFoundException
     * @throws NotSupportedVersionException
     * @throws NotValidFileException
     * @throws ReflectionException
     * @throws ValidationError
     * @throws EndQueueException
     * @throws ReQueueException
     * @throws Exception
     * @throws TypeError
     */
    private function processDownload(): void
    {
        // get Job Info, we need only a row of jobs (split)
        $jobData = (new JobDao($this->getDatabase()))->getByIdAndPassword($this->id_job, $this->password);

        // if no job was found, check if the provided password is a password_review
        if (empty($jobData)) {
            $chunkReviewStruct = (new ChunkReviewDao($this->getDatabase()))->findByReviewPasswordAndJobId($this->password, $this->id_job);
            if (empty($chunkReviewStruct)) {
                throw new NotFoundException("Not found.");
            }
            $jobData = $chunkReviewStruct->getChunk(new JobDao($this->getDatabase()));
        }

        $this->job = $jobData;

        $this->project = $this->job->getProject(new ProjectDao($this->getDatabase()));

        $this->featureSet->loadForProject($this->project);

        //get storage object
        $fs = $this->getFilesStorage();
        $files_job = $fs->getFilesForJob($this->getDatabase(), $this->id_job);

        $output_content = [];

        /*
            The procedure:
            1) The original XLIFF file is read directly from the disk, and a file handler is obtained.
            2) The file is processed chunk by chunk using a stream parser. For each trans-unit encountered, the target segment is replaced or added with the corresponding translation obtained from the database.
            3) The parsed portion of the XLIFF in the buffer is written to a temporary file.
            4) The temporary file is passed to the converter, which generates an updated version of the original file.
            5) Finally, the temporary file is deleted.
         */
        $sDao = new SegmentDao($this->getDatabase());

        //File array is chunked. Each chunk will be used for a parallel conversion request.
        $files_job = array_chunk($files_job, self::FILES_CHUNK_SIZE);
        foreach ($files_job as $chunk) {
            $files_to_be_converted = [];

            foreach ($chunk as $file) {
                $fileID = $file['id_file'];
                $current_filename = $file['filename'];

                //get the path for the output file converted to know its right extension
                $xliffFilePath = $file['xliffFilePath'];

                $_fileName = explode(DIRECTORY_SEPARATOR, $xliffFilePath);
                $outputPath = $this->getWorkDir() .
                    DIRECTORY_SEPARATOR .
                    $fileID .
                    DIRECTORY_SEPARATOR .
                    uniqid('', true) . "_.out." . array_pop($_fileName);

                //make dir if it doesn't exist
                if (!file_exists(dirname($outputPath))) {
                    $this->logger->debug('Create Directory ' . escapeshellarg(dirname($outputPath)));
                    mkdir(dirname($outputPath), 0700, true);
                }

                /** @var array<int|string, array<string, mixed>> $data */
                $data = $sDao->getSegmentsDownload($this->job, $fileID);

                $transUnits = [];

                foreach ($data as $i => $k) {
                    //create a secondary indexing mechanism on segments' array; this will be useful
                    //prepend a string so non-trans unit id (ex: numerical) are not overwritten
                    $internalId = (string)$k['internal_id'];

                    $segmentIndex = is_int($i) ? $i : (int)$i;

                    $transUnits[$internalId] [] = $segmentIndex;
                }

                // if FileStorage is on S3, download the file on a temp dir
                if (AbstractFilesStorage::isOnS3()) {
                    $basename = $this->pathinfoString($xliffFilePath, PATHINFO_BASENAME);
                    // The prefix keeps a name that starts with a dot out of the dotfiles deleteDir() skips.
                    $localXliff = dirname($outputPath) . DIRECTORY_SEPARATOR . 'source_' . $basename;
                    $this->downloadFromS3($xliffFilePath, $localXliff);
                    $xliffFilePath = $localXliff;
                }

                $fileType = (new XliffProprietaryDetect())->getInfo($xliffFilePath);

                // if data is empty, copy the original file in the outputPath
                if (empty($data)) {
                    copy($xliffFilePath, $outputPath);
                } else {
                    // instantiate parser
                    $xsp = new XliffParser();

                    // Instantiate XliffReplacer callback
                    // if the error check is disabled, call a dummy xliff replacer callback
                    if ($this->disableErrorCheck === true) {
                        $xliffReplacerCallback = new SilentXliffReplacerCallback();
                    } else {
                        $xliffReplacerCallback = new XliffReplacerCallback($this->featureSet, $this->job->source, $jobData['target'], $this->job, $this->getDatabase());
                    }

                    // run xliff replacer
                    $this->logger->debug("work on " . $fileID . " " . $current_filename);
                    $setSourceInTarget = $this->download_type === 'omegat';
                    $xsp->replaceTranslation($xliffFilePath, $data, $transUnits, $jobData['target'], $outputPath, $setSourceInTarget, $xliffReplacerCallback);

                    //free memory
                    unset($xsp);
                    unset($data);
                }

                // The xliff stays on disk: Filters and the zip read it from there, so a large file
                // is never held in memory.
                $output_content[$fileID]['document_content'] = null;
                $output_content[$fileID]['input_filename'] = $outputPath;
                $output_content[$fileID]['output_filename'] = $this->outputFilename($current_filename, $fileType['proprietary_short_name']);

                /**
                 * Conversion Enforce
                 */
                $convertBackToOriginal = true;

                // When the 'proprietary' flag is set to false, the xliff
                // is not passed to any converter, because is handled
                // directly inside MateCAT.
                $xliffWasNotConverted = ($fileType['proprietary'] === false);

                if (empty(AppConfig::$FILTERS_ADDRESS) || ($file['originalFilePath'] == $file['xliffFilePath'] and $xliffWasNotConverted) or $this->forceXliff) {
                    $convertBackToOriginal = false;
                    $this->logger->debug("SDLXLIFF: {$file['filename']} --- FALSE");
                } else {
                    $this->logger->debug("NO SDLXLIFF, Conversion enforced: {$file['filename']} --- TRUE");
                }

                if ($convertBackToOriginal) {
                    $output_content[$fileID]['out_xliff_name'] = $outputPath;
                    $output_content[$fileID]['source'] = $jobData['source'];
                    $output_content[$fileID]['target'] = $jobData['target'];

                    $files_to_be_converted [$fileID] = $output_content[$fileID];
                }
            }

            $filters = $this->createFilters();
            $convertResult = $filters->xliffToTarget($files_to_be_converted);

            // check for errors and log them on fatal_errors.txt
            foreach ($convertResult as $result) {
                if ($result['successful'] === false and isset($result['errorMessage'])) {
                    $this->logger->debug("FILE CONVERSION ERROR: " . $result['errorMessage']);
                }
            }

            foreach (array_keys($files_to_be_converted) as $pos => $fileID) {
                $filters->logConversionToTarget($convertResult[$fileID], $files_to_be_converted[$fileID]['out_xliff_name'], $jobData, $chunk[$pos]);
            }

            // a failed file would ship the intermediate XLIFF in place of the document
            $this->abortOnFailedConversions($convertResult, $files_to_be_converted);

            foreach (array_keys($files_to_be_converted) as $fileID) {
                $output_content[$fileID]['input_filename'] = $this->storeConvertedDocument(
                    $convertResult[$fileID]['document_content'],
                    $files_to_be_converted[$fileID]['output_filename'],
                    $files_to_be_converted[$fileID]['out_xliff_name']
                );

                // Free the converted document before the next file of the group is handled.
                unset($convertResult[$fileID]);
            }
        }

        foreach ($output_content as $idFile => $fileInformation) {
            $zipPathInfo = ZipArchiveHandler::zipPathInfo($fileInformation['output_filename'] ?? '');
            if (is_array($zipPathInfo)) {
                $output_content[$idFile]['zipfilename'] = $zipPathInfo['zipfilename'];
                $output_content[$idFile]['zipinternalPath'] = $zipPathInfo['dirname'];
                $output_content[$idFile]['output_filename'] = $zipPathInfo['basename'];
            }
        }

        if ($this->download_type == 'omegat') {
            $OtDownloadDecorator = new DownloadOmegaTOutputDecorator($this);
            $output_content = array_merge($output_content, $OtDownloadDecorator->decorate());
            $OtDownloadDecorator->createOmegaTZip($output_content);
        } else {
            try {
                $pathinfo = AbstractFilesStorage::pathinfo_fix($this->getDefaultFileName($this->project));

                if ($this->anyRemoteFile() && !$this->forceXliff) {
                    $filename = $this->generateFilename($this->getDefaultFileName($this->project), $jobData['target']);

                    $this->setFilename($filename);
                    $this->startRemoteFileService($output_content);

                    if ($this->openOriginalFiles) {
                        $this->outputResultForOriginalFiles();
                    } else {
                        $this->updateRemoteFiles($this->getOutputContentsWithZipFiles($output_content));
                        $this->outputResultForRemoteFiles();
                    }
                } else {
                    $output_content = $this->getOutputContentsWithZipFiles($output_content);

                    if (count($output_content) > 1) {
                        // cast $output_content elements to ZipContentObject
                        foreach ($output_content as $key => $__output_content_elem) {
                            $output_content[$key] = new ZipContentObject($__output_content_elem);
                        }

                        if ($this->forceXliff) {
                            $_fName = (string)$this->id_job;
                        } else {
                            $_fName = is_array($pathinfo) ? ($pathinfo['basename'] ?? '') : (string)$pathinfo;
                        }

                        $nFinfo = AbstractFilesStorage::pathinfo_fix($_fName);
                        $this->setFilename((($nFinfo['extension'] ?? '') === 'zip') ? $_fName : $_fName . ".zip");

                        $this->setOutputContent(new ZipContentObject([
                            'output_filename' => $this->_filename,
                            'input_filename' => self::composeZip($output_content, $this->getWorkDir() . DIRECTORY_SEPARATOR . 'download.zip'),
                        ]));

                    } else {
                        // always an array with 1 element, pop it, Ex: array( array() )
                        $oContent = array_pop($output_content);
                        if (!$oContent instanceof ZipContentObject) {
                            throw new Exception('Unexpected output content');
                        }

                        $this->setFilename($this->singleFileDownloadName($oContent->output_filename));
                        $this->setOutputContent($oContent);
                    }

                    $this->setMimeType();
                }
            } catch (Exception $e) {
                $msg = "\n\n Error retrieving file content, Conversion failed??? \n\n Error: {$e->getMessage()} \n\n" . var_export($e->getTraceAsString(), true);
                $msg .= "\n\n Get: " . var_export($this->request->params(), true);
                LoggerFactory::getLogger('conversion')->debug($msg);
                $this->unlockToken(
                    [
                        "code" => -110,
                        "message" => "Download failed. Please, try again in 5 minutes. If it still fails, please, contact " . AppConfig::$SUPPORT_MAIL
                    ]
                );

                throw $e; // avoid sent Headers and empty file content with finalize method
            }
        }

        $this->saveActivityOrLog();
    }

    /**
     * Logs the download in the activity log, and only logs a warning when that fails.
     *
     * By now the response is ready and a Google Drive file may already be updated: an exception here would
     * replace the file or the links with an error, and a retry would update the remote file again. Example: with
     * the broker down, the user still gets {"urls":[...]} and fatal_errors.txt gets "Download activity not logged".
     */
    private function saveActivityOrLog(): void
    {
        try {
            $this->_saveActivity();
        } catch (Throwable $e) {
            LoggerFactory::getLogger('exception_handler', 'fatal_errors.txt')->warning(
                'Download activity not logged for job ' . $this->id_job . ': ' . $e->getMessage(),
                ['exception' => $e]
            );
        }
    }

    /**
     * @throws ReflectionException
     * @throws Exception
     * @throws TypeError
     */
    protected function _saveActivity(): void
    {
        $redisHandler = new RedisHandler();
        $job_complete = $redisHandler->getConnection()->get('job_completeness:' . $this->id_job);

        if ($this->download_type == 'omegat') {
            $action = ActivityLogStruct::DOWNLOAD_OMEGAT;
        } elseif ($this->forceXliff) {
            $action = ActivityLogStruct::DOWNLOAD_XLIFF;
        } elseif ($this->anyRemoteFile()) {
            $action = ($job_complete ? ActivityLogStruct::DOWNLOAD_GDRIVE_TRANSLATION : ActivityLogStruct::DOWNLOAD_GDRIVE_PREVIEW);
        } else {
            $action = ($job_complete ? ActivityLogStruct::DOWNLOAD_TRANSLATION : ActivityLogStruct::DOWNLOAD_PREVIEW);
        }

        $activity = new ActivityLogStruct();
        $activity->id_job = $this->id_job;
        $activity->id_project = $this->job['id_project'];
        $activity->action = $action;
        $activity->ip = Utils::getRealIpAddr();
        $activity->uid = $this->user->uid;
        $activity->event_date = date('Y-m-d H:i:s');
        Activity::save($activity);
    }

    /**
     * Remove the tag mrk if the file is a xliff and if the file is a globalsight file
     *
     * Also, check for encoding and transform utf16 to utf8 and back
     *
     * @param string $documentContent
     * @param string $path
     *
     * @return string
     * @throws Exception
     * @throws NotSupportedVersionException
     * @throws NotValidFileException
     */
    public function ifGlobalSightXliffRemoveTargetMarks(string $documentContent, string $path): string
    {
        if (!XliffFiles::isXliff($path)) {
            return $documentContent;
        }

        $is_utf8 = true;
        $original_charset = 'utf-8'; //not used, useful only to avoid IDE warning for not used variable

        //The file is UTF-16 Encoded
        if (stripos(substr($documentContent, 0, 100), "<?xml ") === false) {
            $is_utf8 = false;
            [$original_charset, $documentContent] = CatUtils::convertEncoding('UTF-8', $documentContent);
            $documentContent = $documentContent !== false ? $documentContent : '';
        }

        //Let's avoid in-memory copy of very large files if possible
        $detect_result = (new XliffProprietaryDetect())->getInfoByStringData(substr($documentContent, 0, 1024));

        //clean mrk tags for GlobalSight application compatibility
        //this should be a sax parser instead of in memory copy for every trans-unit
        if ($detect_result['proprietary_short_name'] == 'globalsight') {
            // Getting Trans-units
            $trans_units = explode('<trans-unit', $documentContent);

            foreach ($trans_units as $pos => $trans_unit) {
                // The First element in the XLIFF split is the header, not the first file
                if ($pos > 0) {
                    //remove seg-source tags
                    $trans_unit = preg_replace('|<seg-source.*?</seg-source>|si', '', $trans_unit) ?? $trans_unit;
                    //take the target content
                    $trans_unit = preg_replace('#<mrk[^>]+>|</mrk>#i', '', $trans_unit) ?? $trans_unit;

                    $trans_units[$pos] = $trans_unit;
                }
            } // End of trans-units

            $documentContent = implode('<trans-unit', $trans_units);
        }

        if (!$is_utf8) {
            [, $documentContent] = CatUtils::convertEncoding($original_charset, $documentContent);
            $documentContent = $documentContent !== false ? $documentContent : '';
        }

        return $documentContent;
    }

    /**
     * Writes a document converted back by Filters next to its xliff and returns the new path, so
     * the converted documents of a job are not all kept in memory until the zip is built. Each file
     * has its own folder, so a short fixed name is enough: a suffix on the xliff name could exceed
     * the 255 bytes a file name can have.
     * Example: `<work dir>/7/x_.out.a.docx.sdlxliff` gives `<work dir>/7/converted`.
     *
     * A `.strings` file is written as UTF-16 with no BOM, as iOS expects it.
     *
     * @throws Exception
     * @throws NotSupportedVersionException
     * @throws NotValidFileException
     */
    private function storeConvertedDocument(string $documentContent, string $outputFilename, string $xliffPath): string
    {
        $documentContent = $this->ifGlobalSightXliffRemoveTargetMarks($documentContent, $outputFilename);

        if (strtoupper($this->pathinfoString($outputFilename, PATHINFO_EXTENSION)) === 'STRINGS') {
            $converted = CatUtils::convertEncoding('UTF-16', $documentContent)[1];
            if ($converted === false) {
                throw new RuntimeException("Failed to convert encoding for .strings file");
            }

            //strip the BOM added by the conversion
            $documentContent = Utils::stripFileBOM($converted, 16);
        }

        $path = dirname($xliffPath) . DIRECTORY_SEPARATOR . 'converted';
        if (file_put_contents($path, $documentContent) === false) {
            throw new RuntimeException("Failed to write the converted file: $path");
        }

        return $path;
    }

    /**
     * Initializes remoteFiles property reading entries from the database
     *
     * Cached result to avoid the query executed more than once
     *
     * @return bool
     * @throws PDOException
     */
    private function anyRemoteFile(): bool
    {
        if (is_null($this->thereIsARemoteFile)) {
            $this->thereIsARemoteFile = $this->getRemoteFileDao()->jobHasRemoteFiles($this->id_job);
        }

        return $this->thereIsARemoteFile;
    }

    /**
     * Name of a single job file in the download, both standalone and inside a multi-file zip.
     * With forceXliff this is where the one and only .xlf extension is added.
     *
     * @param string $filename the file name as uploaded
     * @param string|null $proprietaryShortName from XliffProprietaryDetect::getInfo()
     *
     * @return string
     */
    private function outputFilename(string $filename, ?string $proprietaryShortName): string
    {
        if (!$this->forceXliff) {
            return $filename;
        }

        //clean the output filename by removing
        // the unique hash identifier 55e5739b467109.05614837_.out.Test_English.doc.sdlxliff
        $filename .= ".xlf";

        if ($proprietaryShortName === 'matecat_converter') {
            // Set the XLIFF extension to .xlf
            // Internally, Matecat continues using .sdlxliff as default
            // extension for the XLIFF behind the projects.
            // Changing this behavior requires a huge refactoring that
            // it's scheduled for future versions.
            // We quickly fixed the behavior from the user standpoint
            // using the following line of code, that changes the XLIFF's
            // extension just a moment before it is downloaded by the user.
            $filename = preg_replace("|\\.sdlxliff$|i", ".xlf", $filename) ?? $filename;
            $filename = preg_replace("#(\\.xlf)+#i", ".xlf", $filename) ?? $filename;
        }

        return $filename;
    }

    /**
     * Download name of a job with a single output file.
     * The .xlf extension of a forced XLIFF is already part of $outputFilename (see outputFilename()).
     *
     * @param string $outputFilename
     *
     * @return string
     * @throws Exception
     */
    private function singleFileDownloadName(string $outputFilename): string
    {
        $filename = $this->generateFilename($outputFilename);

        if ($this->pathinfoString($filename, PATHINFO_EXTENSION) == 'zip') {
            return $filename;
        }

        return self::forceOcrExtension($filename);
    }

    /**
     * @param string $originalFilename
     * @param string|null $target
     *
     * @return string
     * @throws Exception
     */
    private function generateFilename(string $originalFilename, string $target = null): string
    {
        $extension = $this->pathinfoString($originalFilename, PATHINFO_EXTENSION);
        $extension = ($this->isAnIWorkFile($extension)) ? $this->overrideExtensionForIWorkFiles($extension) : $extension;

        $filename = '';

        $dirname = $this->pathinfoString($originalFilename, PATHINFO_DIRNAME);
        if ($dirname !== '') {
            $filename .= $dirname . DIRECTORY_SEPARATOR;
        }

        $filename .= $this->pathinfoString($originalFilename, PATHINFO_FILENAME);

        if ($target) {
            $filename .= "_" . $target;
        }

        $filename .= "." . $extension;

        return $filename;
    }

    /**
     * @param string $extension
     *
     * @return bool
     */
    private function isAnIWorkFile(string $extension): bool
    {
        return in_array($extension, ['pages', 'numbers', 'key']);
    }

    /**
     * We need to convert iWorks file extensions
     * because Matecat filters converts them
     * to the corresponding MS Office format
     *
     * @param string $extension
     *
     * @return string
     */
    private function overrideExtensionForIWorkFiles(string $extension): string
    {
        return match ($extension) {
            "key" => "pptx",
            "numbers" => "xlsx",
            default => "docx",
        };
    }

    /**
     * This prepares the object that will handle communication with remote file service.
     * We assume that the whole project was created with files coming from the same remote account.
     * We look for the first remote_file record and seek for the connected service to read for the auth_token.
     *
     * @param array<int|string, array<string, mixed>> $output_content
     *
     * @throws Exception
     * @throws TypeError
     */
    private function startRemoteFileService(array $output_content): void
    {
        $keys = array_keys($output_content);
        $firstFileId = (int)$keys[0];

        // find the proper remote file by id_job and file_id
        $remoteFile = $this->getRemoteFileDao()->getByFileAndJob($firstFileId, (int)$this->job->id);
        if ($remoteFile === null) {
            throw new Exception('Remote file not found');
        }

        $dao = new ConnectedServiceDao($this->getDatabase());
        $connectedService = $dao->fetchById($remoteFile->connected_service_id, ConnectedServiceStruct::class);

        if (!$connectedService || $connectedService->disabled_at) {
            throw new Exception('Connected service missing or disabled');
        }

        $verifier = new GDriveTokenVerifyModel($connectedService, $dao);
        $raw_token = $connectedService->getDecryptedOauthAccessToken();

        $client = (new GoogleProvider())->getClient(AppConfig::$HTTPHOST . "/gdrive/oauth/response");

        if ($verifier->validOrRefreshed($client)) {
            $this->remoteFileService = $this->createRemoteFileService($raw_token ?? throw new Exception('Token not available'), $client);
        } else {
            throw new Exception('Unable to refresh token for service');
        }
    }

    /**
     * @throws Exception
     */
    private function outputResultForOriginalFiles(): void
    {
        $files = $this->getRemoteFileDao()->getOriginalsByJobId($this->id_job);

        $response = ['urls' => []];

        foreach ($files as $file) {
            $gdriveFile = $this->remoteFileService->getFileLink($file->remote_id);

            if (empty($gdriveFile['webViewLink'])) {
                throw new Exception('alternateLink was not found for file with local ID ' . $file->id);
            }

            $response['urls'][] = [
                'localId' => $file->id,
                'alternateLink' => $gdriveFile->getWebViewLink()
            ];
        }

        $this->sendGDriveLinks($response);
    }

    /**
     * @throws Exception
     */
    private function outputResultForRemoteFiles(): void
    {
        $response = ['urls' => []];

        foreach ($this->remoteFiles as $localId => $file) {
            $response['urls'][] = [
                'localId' => $localId,
                'alternateLink' => $file['webViewLink']
            ];
        }

        $this->sendGDriveLinks($response);
    }

    /**
     * Sends the Google Drive links of the files as JSON, for example
     * `{"urls":[{"localId":12,"alternateLink":"https://docs.google.com/..."}]}`.
     *
     * json() only sets the body and the headers: the router sends the response, with the download
     * token cookie, after the controller returns.
     *
     * @param array<string, mixed> $response
     *
     * @throws Exception
     */
    private function sendGDriveLinks(array $response): void
    {
        $this->unlockToken();
        $this->response->json($response);
    }

    /**
     * @param ZipContentObject[] $output_content
     *
     * @throws Exception
     * @throws TypeError
     */
    private function updateRemoteFiles(array $output_content): void
    {
        foreach ($output_content as $id_file => $output_file) {
            $remoteFile = $this->getRemoteFileDao()->getByFileAndJob((int)$id_file, (int)$this->job->id);
            if ($remoteFile === null) {
                throw new Exception('Remote file not found');
            }
            $this->remoteFiles[$remoteFile->id] = $this->remoteFileService->updateFile($remoteFile, $output_file->getContent() ?? '');
        }
    }

    /**
     * Fails the whole download when Filters could not convert a file back to its original format,
     * instead of sending the intermediate XLIFF under the target filename. The filenames go to the
     * log only: the client renders the token message as HTML.
     *
     * @param array<int|string, array<string, mixed>> $convertResult        Filters responses, keyed by file id
     * @param array<int|string, array<string, mixed>> $filesToBeConverted   the files sent to Filters, keyed by file id
     *
     * @throws ExternalServiceException
     * @throws Exception
     */
    private function abortOnFailedConversions(array $convertResult, array $filesToBeConverted): void
    {
        $failedConversions = [];
        foreach ($filesToBeConverted as $fileID => $file) {
            if (empty($convertResult[$fileID]['document_content'])) {
                $failedConversions[] = $file['output_filename'] ?? (string)$fileID;
            }
        }

        if (empty($failedConversions)) {
            return;
        }

        LoggerFactory::getLogger('conversion')->debug(
            "Conversion to target failed for job {$this->id_job}: " . implode(', ', $failedConversions)
        );

        $message = "Download failed: a file could not be converted back to its original format. Please try again in 5 minutes. If it still fails, contact " . AppConfig::$SUPPORT_MAIL;

        $this->unlockToken(["code" => -110, "message" => $message]);

        throw new ExternalServiceException($message);
    }

    /**
     * @param array<int|string, array<string, mixed>> $output_content
     *
     * @return array<int|string, ZipContentObject>
     * @throws Exception
     * @throws TypeError
     */
    private function getOutputContentsWithZipFiles(array $output_content): array
    {
        $zipFiles = [];
        $newOutputContent = [];

        //group files by zip archive
        foreach ($output_content as $idFile => $fileInformation) {
            $fileInformation['output_filename'] = $this->generateFilename($fileInformation['output_filename']);
            $output_content[$idFile]['output_filename'] = $fileInformation['output_filename'];

            // If this file comes from a ZIP, add it to $zipFiles
            if (isset($fileInformation['zipfilename'])) {
                $zipFileName = $fileInformation['zipfilename'];

                $zipFiles[$zipFileName][] = $fileInformation;
                unset($output_content[$idFile]);
            }
        }

        unset($idFile);
        unset($fileInformation);

        //for each zip file index, compose zip again, save it to a temporary location and add it into output_content
        foreach ($zipFiles as $zipFileName => $internalFile) {
            foreach ($internalFile as $__idx => $fileInformation) {
                if ($fileInformation['zipinternalPath'] != "") {
                    $internalDirName = $fileInformation['zipinternalPath'] . DIRECTORY_SEPARATOR;
                } else {
                    $internalDirName = null;
                }

                $zipFiles[$zipFileName][$__idx]['output_filename'] = $internalDirName . $fileInformation['output_filename'];

                unset($zipFiles[$zipFileName][$__idx]['zipinternalPath']);
                unset($zipFiles[$zipFileName][$__idx]['zipfilename']);
                unset($zipFiles[$zipFileName][$__idx]['source']);
                unset($zipFiles[$zipFileName][$__idx]['target']);
                unset($zipFiles[$zipFileName][$__idx]['out_xliff_name']);
            }

            $internalFile = $zipFiles[$zipFileName];
            $internalFile = $this->getOutputContentsWithZipFiles($internalFile);

            foreach ($internalFile as $key => $iFile) {
                $internalFile[$key] = new ZipContentObject($iFile);
            }

            $zip = $this->reBuildZipContent($zipFileName, $internalFile);

            $newOutputContent[] = new ZipContentObject([
                'output_filename' => $zipFileName,
                'document_content' => null,
                'input_filename' => $zip,
            ]);
        }

        foreach ($output_content as $idFile => $content) {
            //this is true only for files that are not inside a zip (normal uploaded files)
            if (isset($content['out_xliff_name'])) {
                //remove the keys ZipContentObject does not have
                unset($output_content[$idFile]['out_xliff_name']);
                unset($output_content[$idFile]['source']);
                unset($output_content[$idFile]['target']);
            }

            $output_content[$idFile] = new ZipContentObject($output_content[$idFile]);
        }

        return $newOutputContent + $output_content;
    }

    /**
     * @param string $zipFileName
     * @param ZipContentObject[] $newInternalZipFiles
     *
     * @return string
     * @throws ReflectionException
     * @throws Exception
     * @throws TypeError
     */
    public function reBuildZipContent(string $zipFileName, array $newInternalZipFiles): string
    {
        $project = (new ProjectDao($this->getDatabase()))->findById($this->job['id_project']) ?? throw new Exception('Project not found');

        // this is the filesystem path
        $zipFile = (new FsFilesStorage())->getOriginalZipPath($project->create_date, $this->job['id_project'], $zipFileName);
        $tmpFName = tempnam($this->getWorkDir(), "ZIP");
        if ($tmpFName === false) {
            throw new Exception('Unable to create a temporary file for the zip archive');
        }

        $isFsOnS3 = AbstractFilesStorage::isOnS3();
        if ($isFsOnS3 and false === file_exists($zipFile)) {
            // transfer the zip file to tmp path
            $fs = $this->getFilesStorage();
            $zipPath = $fs->getOriginalZipPath($project->create_date, $this->job['id_project'], $zipFileName);
            $this->downloadFromS3($zipPath, $tmpFName);
        } else {
            copy($zipFile, $tmpFName);
        }

        $zip = new ZipArchiveHandler();
        $opened = $zip->open($tmpFName);
        if ($opened !== true) {
            throw new Exception('Unable to open the zip file ' . $zipFileName . ': error ' . $opened);
        }

        $zip->createTree();

        //rebuild the real name of files in the zip archive
        foreach ($zip->treeList as $filePath) {
            $realZipFilePath = str_replace(
                [
                    ZipArchiveHandler::INTERNAL_SEPARATOR,
                    $this->pathinfoString($tmpFName, PATHINFO_BASENAME)
                ],
                [DIRECTORY_SEPARATOR, ""],
                $filePath
            );
            $realZipFilePath = ltrim($realZipFilePath, "/");
            $newRealZipFilePath = $this->generateFilename($realZipFilePath);

            //remove the tmx from the original zip (we want not to be exported as preview)
            if ($this->pathinfoString($newRealZipFilePath, PATHINFO_EXTENSION) == 'tmx') {
                $zip->deleteName($newRealZipFilePath);
                $zip->deleteName($realZipFilePath);
                continue;
            }

            // fix the file names inside the zip file, so we compare with our files,
            // and if matches we can substitute them with the converted ones
            foreach ($newInternalZipFiles as $newInternalZipFile) {
                if ($this->forceXliff) {
                    //
                    // ---------------------------------------------
                    // NOTE 2021-06-11
                    // ---------------------------------------------
                    //
                    // If we are downloading intermediate xlf files at this point we have files in this format:
                    //
                    // xxxx.xlf
                    //
                    // If the zip contains xliff files we have for example:
                    //
                    // test.sdlxliff.xlf
                    //
                    // And we can't use the regex /\.xlf|\.xliff|\.sdlxliff$/, because in this case we obtain:
                    //
                    // test
                    //
                    // (the regex trimmed out .sdlxliff.xlf)
                    //
                    // Much better using AbstractFilesStorage::pathinfo_fix function to get the real filename (with no xlf extension)
                    //
                    $declaredOutputFileName = $this->pathinfoString($newInternalZipFile->output_filename, PATHINFO_FILENAME);
                    $newRealZipFilePathBaseName = $this->pathinfoString($newRealZipFilePath, PATHINFO_BASENAME);
                    $isTheSameFile = ($declaredOutputFileName == $newRealZipFilePathBaseName);
                } else {
                    $isTheSameFile = ($newInternalZipFile->output_filename == $newRealZipFilePath);
                }

                if ($isTheSameFile) {
                    $zip->deleteName($realZipFilePath);
                    $zip->deleteName($newRealZipFilePath);

                    if ($this->pathinfoString($newRealZipFilePath, PATHINFO_EXTENSION) == 'pdf') {
                        $newRealZipFilePath .= '.docx';
                    } elseif ($this->forceXliff) {
                        $newRealZipFilePath = $newInternalZipFile->output_filename; //xlf
                    }

                    $newInternalZipFile->addToZip($zip, $newRealZipFilePath);
                }
            }
        }

        self::closeZip($zip, $zipFileName);

        return $tmpFName;
    }

    /**
     * The client that converts the xliffs back to their original format. A method so a test
     * can answer for the converter.
     */
    protected function createFilters(): Filters
    {
        return new Filters();
    }

    /**
     * The client that reads and writes the files on Google Drive. A method so a test can answer
     * for Google. Example: `createRemoteFileService('{"access_token":"..."}', $client)`.
     *
     * @throws Exception
     * @throws TypeError
     * @throws InvalidArgumentException
     */
    protected function createRemoteFileService(string $token, Google_Client $client): RemoteFileService
    {
        return new RemoteFileService($token, $client);
    }

    /**
     * @throws Exception
     */
    private function pathinfoString(string $path, int $options): string
    {
        $result = AbstractFilesStorage::pathinfo_fix($path, $options);
        if (!is_string($result)) {
            throw new Exception('Unexpected pathinfo result');
        }

        return $result;
    }
}
