<?php

namespace Controller\Traits;

use Controller\Exceptions\RenderTerminatedException;
use Exception;
use InvalidArgumentException;
use Matecat\Jagua\Exceptions\LockedResponseException;
use Matecat\Jagua\Exceptions\ResponseAlreadySentException;
use Model\Jobs\JobDao;
use Model\Jobs\JobStruct;
use Model\LQA\ChunkReviewDao;
use ReflectionException;
use Utils\Registry\AppConfig;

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
     * Return 404 if chunk was deleted
     *
     * @throws RenderTerminatedException
     * @throws LockedResponseException
     * @throws ResponseAlreadySentException
     * @throws InvalidArgumentException
     */
    protected function return404IfTheJobWasDeleted(): void
    {
        if ($this->chunk->isDeleted()) {
            $this->response->status()->setCode(404);
            $this->response->json([
                'errors' => [
                    'code' => 0,
                    'message' => 'No job found.'
                ]
            ]);

            // Production terminates the request after the 404 has been sent.
            // Under tests a throwable is raised instead so the PHPUnit worker
            // survives and the branch is assertable (matches BaseJaguaViewController
            // and DownloadQRController). RenderTerminatedException is unchecked.
            if (AppConfig::$ENV === 'testing') {
                throw new RenderTerminatedException();
            }

            exit();
        }
    }
}