<?php

namespace Controller\Traits;

use Exception;
use Model\Exceptions\NotFoundException;
use Model\Jobs\JobDao;
use Model\Jobs\JobStruct;
use Model\LQA\ChunkReviewDao;
use ReflectionException;

trait ChunkNotFoundHandlerTrait
{

    /**
     * @var JobStruct
     */
    protected JobStruct $chunk;

    /**
     * @param int $id_job
     * @param string $password
     *
     * @return ?JobStruct
     * @throws ReflectionException
     * @throws Exception
     */
    protected function getJob(int $id_job, string $password): ?JobStruct
    {
        $job = (new JobDao($this->getDatabase()))->getByIdAndPassword($id_job, $password);

        if (null === $job) {
            $chunkReview = (new ChunkReviewDao($this->getDatabase()))->findByReviewPasswordAndJobId($password, $id_job);
            if ($chunkReview) {
                $job = $chunkReview->getChunk(new JobDao($this->getDatabase()));
            }
        }

        return $job;
    }

    /**
     * Refuses the request when the chunk was deleted: the error handler answers 404 with the usual error JSON.
     *
     * It throws instead of answering and exiting, so the code after it never runs and the response is sent once,
     * by the router.
     *
     * Example: GET /api/v3/jobs/42/abc/files on a deleted job answers 404
     * {"errors":[{"code":0,"message":"No job found."}],"data":[]}.
     *
     * @throws NotFoundException When the chunk was deleted
     */
    protected function return404IfTheJobWasDeleted(): void
    {
        if ($this->chunk->isDeleted()) {
            throw new NotFoundException('No job found.');
        }
    }
}