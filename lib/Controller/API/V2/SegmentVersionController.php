<?php

namespace Controller\API\V2;

use Controller\Abstracts\JaguaController;
use Controller\API\Commons\Validators\JobPasswordValidator;
use Controller\API\Commons\Validators\LoginValidator;
use Controller\API\Commons\Validators\SegmentValidator;
use Controller\Traits\ChunkNotFoundHandlerTrait;
use Exception;
use Model\Exceptions\NotFoundException;
use Model\Jobs\JobDao;
use Plugins\Features\TranslationVersions\Model\TranslationVersionDao;
use ReflectionException;
use View\API\V2\Json\SegmentVersion;


class SegmentVersionController extends JaguaController
{
    use ChunkNotFoundHandlerTrait;

    protected function registerValidators(): void
    {
        $this->appendValidator(new LoginValidator($this));
        $this->appendValidator(new SegmentValidator($this));
        $validator = new JobPasswordValidator($this);
        $validator->onSuccess(function () use ($validator): void {
            $this->chunk = $validator->getJob();
        });
    }

    /**
     * @throws ReflectionException
     * @throws NotFoundException
     * @throws Exception
     */
    public function index(): void
    {
        $results = (new TranslationVersionDao($this->getDatabase()))->getVersionsForTranslation(
            $this->request->param('id_job'),
            $this->request->param('id_segment')
        );

        $chunk = (new JobDao($this->getDatabase()))->getByIdAndPasswordOrFail($this->params['id_job'], $this->params['password']);

        $this->chunk = $chunk;
        $this->return404IfTheJobWasDeleted();

        $formatted = new SegmentVersion($chunk, $results, false, $this->featureSet);

        $this->response->json([
            'versions' => $formatted->render()
        ]);
    }

    /**
     * @throws ReflectionException
     * @throws NotFoundException
     * @throws Exception
     */
    public function detail(): void
    {
        $results = (new TranslationVersionDao($this->getDatabase()))->getVersionsForTranslation(
            $this->request->param('id_job'),
            $this->request->param('id_segment'),
            $this->request->param('version_number')
        );

        $chunk = (new JobDao($this->getDatabase()))->getByIdAndPasswordOrFail($this->params['id_job'], $this->params['password']);

        $this->chunk = $chunk;
        $this->return404IfTheJobWasDeleted();

        $formatted = new SegmentVersion($chunk, $results, false, $this->featureSet);

        $this->response->json([
            'versions' => $formatted->render()
        ]);
    }

}
