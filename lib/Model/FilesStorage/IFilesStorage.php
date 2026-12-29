<?php

namespace Model\FilesStorage;

use Exception;
use Model\FilesStorage\Exceptions\FileSystemException;

/**
 * Interface IFilesStorage
 *
 * INDEX
 * -------------------------------------------------------------------------
 * 1. CACHE PACKAGE
 * 2. PROJECT
 * 3. QUEUE
 * 4. FAST ANALYSIS
 *
 * @package FilesStorage
 */
interface IFilesStorage
{

    /**
     **********************************************************************************************
     * 1. CACHE PACKAGE
     **********************************************************************************************
     */

    /**
     * Creates the Cache Package.
     * Directory structure:
     *
     * cache
     *    |_sha1+lang
     *      |_package
     *          |_manifest
     *          |_orig
     *          |    |_original file
     *          |_work
     *          |_xliff file
     *
     * @throws FileSystemException
     */
    public function makeCachePackage(string $hash, string $lang, ?string $originalPath, string $xliffPath): bool;

    /**
     * Rebuild the filename that will be taken from disk in the cache directory
     */
    public function getOriginalFromCache(string $hash, string $lang): false|string;

    public function getXliffFromCache(string $hash, string $lang): false|string;

    /**
     * @return array{conversionHashes: array<string, mixed>, zipHashes: list<string>}
     */
    public function getHashesFromDir(string $dirToScan): array;

    /**
     **********************************************************************************************
     * 2. PROJECT
     **********************************************************************************************
     */

    /**
     * Creates the file's folder.
     * Directory structure:
     *
     * files
     *    |_YYYYMMDD
     *      |_{id}
     *          |_orig
     *          |_package
     *          |_work
     */
    public function moveFromCacheToFileDir(string $dateHashPath, string $lang, string $idFile, ?string $newFileName = null): bool;

    /**
     * Rebuild the filename that will be taken from disk in files directory
     */
    public function getOriginalFromFileDir(string $id, string $dateHashPath): false|string;

    public function getXliffFromFileDir(string $id, string $dateHashPath): false|string;

    /**
     **********************************************************************************************
     * 3. QUEUE
     **********************************************************************************************
     */

    /**
     * Moves the files from upload session folder to queue path
     */
    public function moveFileFromUploadSessionToQueuePath(string $uploadSession): void;

    /**
     * Deletes the queue directory (and any associated converted-files directory).
     *
     * @throws Exception
     */
    public function deleteQueue(string $uploadDir): void;

    /**
     **********************************************************************************************
     * 4. FAST ANALYSIS
     **********************************************************************************************
     */

    /**
     * Stores a serialized file to fast analysis storage
     *
     * @param array<string|int, mixed> $segments_metadata
     *
     * @throws \UnexpectedValueException
     * @throws \ReflectionException
     */
    public function storeFastAnalysisFile(string $id_project, array $segments_metadata = []): void;

    /**
     * Gets a serialized file from fast analysis storage
     *
     * @return array<string|int, mixed>
     * @throws \UnexpectedValueException
     * @throws \ReflectionException
     */
    public function getFastAnalysisData(int $id_project): array;

    /**
     * Deletes a serialized file from fast analysis storage
     */
    public function deleteFastAnalysisFile(string $id_project): bool;

    /**
     **********************************************************************************************
     * 5. ZIP ARCHIVES HANDLING
     **********************************************************************************************
     */

    /**
     * Make a temporary cache copy for the original zip file
     */
    public function cacheZipArchive(string $hash, string $zipPath): bool;

    public function linkZipToProject(string $create_date, string $zipHash, string $projectID): bool;

    public function getOriginalZipPath(string $projectDate, string $projectID, string $zipName): string;

    public function getOriginalZipDir(string $projectDate, string $projectID): string;

    /**
     **********************************************************************************************
     * 6. TRANSFER FILES
     **********************************************************************************************
     */

    /**
     * @throws Exception
     */
    public function transferFiles(string $source, string $destination): bool;

}
