<?php

namespace Model\Jobs;

use Exception;
use Model\LQA\ChunkReviewDao;
use Model\Projects\ProjectDao;
use PDOException;
use ReflectionException;
use TypeError;
use Utils\ActiveMQ\JobRoomRevoker;

/**
 * Evicts every cached read a rotated job credential is the key or the content of.
 *
 * The sweep has to run once the rotation is committed. While the transaction is still open every
 * other connection keeps reading the pre-rotation row, so a request presenting the replaced
 * password misses the cache, resolves the job against that row and caches the credential as valid
 * again, for the whole TTL, behind the eviction that has just run.
 *
 * The two rotations are not symmetric, and each evicts only what its own credential reaches:
 *
 * - the job password lives in jobs.password and, mirrored, in the password column of every phase row
 *   of qa_chunk_reviews, so rotating it stales the reads keyed on the job credential and every read
 *   keyed on a review password, whose cached row would keep pointing at the replaced job password;
 * - a review password is one column of one phase row, so rotating it leaves the other phases and the
 *   job row alone. Beyond its own keys only the two entries that carry it in their value go: the
 *   list of review links and the review link the editor of that phase is handed.
 *
 * Both end by dropping every socket from the job room (JobRoomRevoker), which any password of the job
 * lets a tab into.
 */
readonly class JobCredentialCacheInvalidator
{
    public function __construct(
        private JobDao $jobDao,
        private ChunkReviewDao $chunkReviewDao,
        private ProjectDao $projectDao,
        private MetadataDao $jobMetadataDao,
        private JobRoomRevoker $roomRevoker,
    ) {
    }

    /**
     * @param JobStruct $chunk The chunk as it stands after the rotation.
     * @param string $oldPassword The job password that was replaced.
     * @param string $newPassword The job password replacing it: it may hold a miss cached by a
     *                            lookup made before the rotation.
     *
     * @throws Exception
     * @throws PDOException
     * @throws ReflectionException
     * @throws TypeError
     */
    public function sweepAfterJobPasswordRotation(JobStruct $chunk, string $oldPassword, string $newPassword): void
    {
        $idJob = $chunk->id ?? throw new TypeError('JobStruct::$id cannot be null');

        try {
            $this->evictJobPasswordReads($chunk, $idJob, $oldPassword, $newPassword);
        } finally {
            // A socket in the job room is not a cached read, but it was let in by a password just like
            // one, and it would keep receiving the job's translations on the rotated one. Revoked even
            // when an eviction fails: revoke() never throws.
            $this->roomRevoker->revoke($idJob);
        }
    }

    /**
     * @throws Exception
     * @throws PDOException
     * @throws ReflectionException
     * @throws TypeError
     */
    private function evictJobPasswordReads(JobStruct $chunk, int $idJob, string $oldPassword, string $newPassword): void
    {

        $this->jobDao->destroyCache($chunk, $oldPassword);

        foreach ($this->credentials($oldPassword, $newPassword) as $password) {
            $this->chunkReviewDao->destroyCachesByJobAndPassword($idJob, $password);

            // JobDao::changePassword() moved the job_metadata rows onto the new password, so both
            // credentials hold a stale answer: the old one the settings that no longer live there,
            // the new one an emptiness cached by any lookup made before the rotation. Every key has
            // to be named, not just the credential: JobSettingsResolver reads one setting at a time
            // through get(), which binds the key too, so those entries hash into a different place
            // from the bulk read's and would answer the retired password for the whole TTL.
            $this->jobMetadataDao->destroyCacheForCredential($idJob, $password);
        }

        // The rotation renamed the password column of every phase row, so the reads keyed on a review
        // password hold a row that resolves to no chunk any more: the review links would answer 404
        // until their entries expired. findByIdJob() is not cached, and running after the commit it
        // returns the phases as they stand now.
        foreach ($this->chunkReviewDao->findByIdJob($idJob) as $chunkReview) {
            $reviewPassword = (string)$chunkReview->review_password;
            if ($reviewPassword === '') {
                continue;
            }

            $this->chunkReviewDao->destroyCacheByReviewPasswordAndJobId($reviewPassword, $idJob);
        }

        // Project data is cached for a day and embeds the job password. The list of the project's
        // jobs is keyed on the project, not on a credential, but it is the rows themselves that are
        // cached, so it publishes the password too.
        $this->destroyProjectDataCache($chunk);
        $this->jobDao->destroyCacheByProjectId(
            $chunk->id_project ?? throw new TypeError('JobStruct::$id_project cannot be null')
        );
    }

    /**
     * @param JobStruct $chunk The chunk the rotated phase belongs to.
     * @param int $sourcePage The phase whose review password was rotated.
     * @param string $oldPassword The review password that was replaced.
     * @param string $newPassword The review password replacing it: it may hold a miss cached by a
     *                            lookup made before the rotation.
     *
     * @throws Exception
     * @throws PDOException
     * @throws ReflectionException
     * @throws TypeError
     */
    public function sweepAfterReviewPasswordRotation(JobStruct $chunk, int $sourcePage, string $oldPassword, string $newPassword): void
    {
        $idJob = $chunk->id ?? throw new TypeError('JobStruct::$id cannot be null');

        try {
            $this->evictReviewPasswordReads($chunk, $idJob, $sourcePage, $oldPassword, $newPassword);
        } finally {
            // A review password lets a tab into the same job room as the job password.
            $this->roomRevoker->revoke($idJob);
        }
    }

    /**
     * @throws Exception
     * @throws PDOException
     * @throws ReflectionException
     * @throws TypeError
     */
    private function evictReviewPasswordReads(JobStruct $chunk, int $idJob, int $sourcePage, string $oldPassword, string $newPassword): void
    {
        $jobPassword = (string)$chunk->password;

        foreach ($this->credentials($oldPassword, $newPassword) as $password) {
            $this->chunkReviewDao->destroyCacheByReviewPasswordAndJobId($password, $idJob);
            $this->chunkReviewDao->destroyCacheIsTOrR1OrR2($idJob, $password);
        }

        // These two are keyed on the job credential, so they belong to the other pages as much as to
        // this one, but their value is where the rotated review password is published: the list of
        // review links, and the link the editor of this phase is handed. Nothing else the job
        // credential keys carries a review password, and no other phase is touched.
        if ($jobPassword !== '') {
            $this->chunkReviewDao->destroyCacheChunkReviews($chunk);
            $this->chunkReviewDao->destroyCacheChunkReviewsForSourcePage($chunk, $sourcePage);
        }
    }

    /**
     * @return list<string>
     */
    private function credentials(string $oldPassword, string $newPassword): array
    {
        return array_values(array_filter(array_unique([$oldPassword, $newPassword])));
    }

    /**
     * @throws Exception
     * @throws ReflectionException
     * @throws TypeError
     */
    private function destroyProjectDataCache(JobStruct $chunk): void
    {
        $project = $chunk->getProject($this->projectDao);
        $projectId = $project->id ?? throw new TypeError('ProjectStruct::$id cannot be null');

        $this->projectDao->destroyCache($projectId);
    }
}
