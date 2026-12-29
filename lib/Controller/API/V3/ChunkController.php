<?php
/**
 * Created by PhpStorm.
 * User: vincenzoruffa
 * Date: 13/09/2018
 * Time: 13:03
 */

namespace Controller\API\V3;

use Controller\Abstracts\JaguaController;
use Controller\API\Commons\Validators\ChunkPasswordValidator;
use Controller\API\Commons\Validators\LoginValidator;
use Controller\Traits\ChunkNotFoundHandlerTrait;
use Exception;
use Model\Exceptions\NotFoundException;
use Model\FeaturesBase\FeatureSet;
use Model\LQA\ChunkReviewDao;
use Model\LQA\ChunkReviewStruct;
use Model\Projects\ProjectDao;
use Model\Projects\ProjectStruct;
use View\API\V3\Json\Chunk;

class ChunkController extends JaguaController
{
    use ChunkNotFoundHandlerTrait;

    /**
     * @var ProjectStruct
     */
    protected ProjectStruct $project;
    /**
     * @var ChunkReviewStruct[]
     */
    private array $chunk_reviews;

    /**
     * @throws Exception
     * @throws NotFoundException
     * @throws \TypeError
     */
    public function show(): void
    {
        $format = new Chunk($this->getDatabase());
        $format->setUser($this->user);
        $format->setCalledFromApi(true);
        $format->setChunkReviews($this->chunk_reviews);

        $this->return404IfTheJobWasDeleted();

        $this->response->json($format->renderOne($this->chunk));
    }

    protected function registerValidators(): void
    {
        $this->appendValidator(new LoginValidator($this));

        $Validator = new ChunkPasswordValidator($this);
        $Validator->onSuccess(function () use ($Validator): void {
            $this->chunk = $Validator->getChunk();
            $this->project = $Validator->getChunk()->getProject(new ProjectDao($this->getDatabase()));
            $this->featureSet = FeatureSet::forProject($this->project, $this->getDatabase());
            $this->chunk_reviews = (new ChunkReviewDao($this->getDatabase()))->findChunkReviews($Validator->getChunk());
        });
        $this->appendValidator($Validator);
    }

}