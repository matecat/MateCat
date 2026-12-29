<?php
/**
 * Created by PhpStorm.
 * User: fregini
 * Date: 08/11/2017
 * Time: 15:24
 */

namespace Controller\API\V2;

use Controller\Abstracts\JaguaController;
use Controller\API\Commons\Validators\JobPasswordValidator;
use Controller\API\Commons\Validators\LoginValidator;
use Controller\API\Commons\Validators\SegmentTranslation;
use Controller\Traits\ChunkNotFoundHandlerTrait;
use Exception;
use Model\Exceptions\NotFoundException;
use Model\Jobs\JobDao;
use Model\Projects\ProjectDao;
use Plugins\Features\TranslationVersions\Model\TranslationVersionDao;
use ReflectionException;
use View\API\V2\Json\SegmentVersion;

class ReviseTranslationIssuesController extends JaguaController
{
    use ChunkNotFoundHandlerTrait;

    private SegmentTranslation $translationValidator;

    protected function registerValidators(): void
    {
        $this->appendValidator(new LoginValidator($this));
        $validator = new JobPasswordValidator($this);
        $validator->onSuccess(function () use ($validator): void {
            $this->featureSet->loadForProject($validator->getJob()->getProject(new ProjectDao($this->getDatabase())));
            $this->chunk = $validator->getJob();
        });
        $this->appendValidator($validator);
        $this->translationValidator = new SegmentTranslation($this);
        $this->appendValidator($this->translationValidator);
    }

    /**
     * @throws ReflectionException
     * @throws NotFoundException
     * @throws Exception
     */
    public function index(): void
    {
        $records = (new TranslationVersionDao($this->getDatabase()))->setCacheTTL(0)->getVersionsForRevision(
            $this->request->param('id_job'),
            $this->translationValidator->getTranslation()->id_segment ?? throw new NotFoundException('Translation not found')
        );

        $chunk = (new JobDao($this->getDatabase()))->getByIdAndPasswordOrFail($this->params['id_job'], $this->params['password']);

        $this->chunk = $chunk;
        $this->return404IfTheJobWasDeleted();

        $version_formatter = new SegmentVersion($chunk, $records, true, $this->featureSet);
        $this->response->json(['versions' => $version_formatter->render()]);
    }

}