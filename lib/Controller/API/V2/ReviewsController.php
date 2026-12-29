<?php

namespace Controller\API\V2;

use Controller\Abstracts\JaguaController;
use Controller\API\Commons\Exceptions\ValidationError;
use Controller\API\Commons\Validators\ProjectAccessValidator;
use Controller\API\Commons\Validators\ProjectPasswordValidator;
use Controller\API\Commons\Validators\TeamProjectValidator;
use Exception;
use Model\Jobs\JobDao;
use Model\Jobs\JobStruct;
use Model\LQA\ChunkReviewDao;
use Model\LQA\ChunkReviewStruct;
use Model\Projects\ProjectDao;
use Model\Projects\ProjectStruct;
use PDOException;
use Plugins\Features\RevisionFactory;
use TypeError;

class ReviewsController extends JaguaController
{
    /**
     * @var ProjectStruct $project
     */
    protected ProjectStruct $project;

    /**
     * @var JobStruct
     */
    protected JobStruct $chunk;

    protected int $nextSourcePage;

    /**
     * @var ChunkReviewStruct|null
     */
    protected ?ChunkReviewStruct $latestChunkReview = null;

    /**
     * @throws Exception
     * @throws TypeError
     */
    public function createReview(): void
    {
        // create a new chunk revision password
        $records = $this->initRevisionFromProject($this->project)->getRevisionFeature()->createQaChunkReviewRecords(
            [$this->chunk],
            $this->project,
            [
                'source_page' => $this->nextSourcePage
            ]
        );

        // destroy project data cache
        $projectId = $this->project->id ?? throw new Exception('Project not found');
        (new ProjectDao($this->getDatabase()))->destroyCache((int)$projectId, $this->project->password);

        // The created record names the job and the project it belongs to, which is every address a
        // qa_chunk_reviews row is cached under, so the door reaches all of them - including the read
        // of the phase just written, which carries its own key map that no unfiltered eviction hits.
        (new ChunkReviewDao($this->getDatabase()))->destroyCache($records[0]);

        $this->response->json([
                'chunk_review' => [
                    'id' => $records[0]->id,
                    'id_job' => $records[0]->id_job,
                    'review_password' => $records[0]->review_password
                ]
            ]
        );
    }

    /**
     * @throws Exception
     */
    protected function initRevisionFromProject(ProjectStruct $project): RevisionFactory
    {
        return RevisionFactory::initFromProject($project, $this->getDatabase());
    }

    protected function registerValidators(): void
    {
        $Validator = new ProjectPasswordValidator($this);

        $Validator->onSuccess(function () use ($Validator): void {
            $this->project = $Validator->getProject() ?? throw new Exception('Project not found');
        })->onSuccess(function (): void {
            //Add more specific validations, it's necessary to append after the first validation run because we need the project struct
            (new TeamProjectValidator($this))->setProject($this->project)->validate();
        })->onSuccess(function (): void {
            (new ProjectAccessValidator($this, $this->project, $this->getUser()))->validate();
        });

        $this->appendValidator($Validator);
    }

    /**
     * add more specific validations
     *
     * @throws ValidationError
     * @throws PDOException
     */
    protected function afterValidate(): void
    {
        $post = $this->request->paramsPost();

        $requiredParams = [
            'id_job',
            'password',
        ];

        foreach ($requiredParams as $requiredParam) {
            if (!isset($post[$requiredParam])) {
                throw new ValidationError($requiredParam . ' param is not provided');
            }
        }

        $id_job = $post['id_job'];
        $password = $post['password'];
        $revision_number = 2;

        $chunkReviewDao = new ChunkReviewDao($this->getDatabase());

        // check if the $revision_number exists
        if (false === $chunkReviewDao->exists($id_job, $password, $revision_number)) {
            throw new ValidationError("Revision " . ($revision_number - 1) . " link does not exists.");
        }

        // check if the $revision_number + 1 exists
        if (true === $chunkReviewDao->exists($id_job, $password, ($revision_number + 1))) {
            throw new ValidationError("Revision " . $revision_number . " link already exists.");
        }

        $this->nextSourcePage = $revision_number + 1;
        $this->latestChunkReview = $chunkReviewDao->findLastReviewByJobIdPasswordAndSourcePage($id_job, $password, $revision_number);

        if ($this->latestChunkReview === null) {
            throw new ValidationError("Revision link not found");
        }

        if ($this->latestChunkReview->id_project != $this->project->id) {
            throw new ValidationError("Job id / password combination is not in projects list");
        }

        $this->chunk = $this->latestChunkReview->getChunk(new JobDao($this->getDatabase()));
    }
}
