<?php
/**
 * Created by PhpStorm.
 * User: fregini
 * Date: 12/05/16
 * Time: 15:08
 */

namespace Controller\API\V2;

use Controller\Abstracts\JaguaController;
use Controller\API\Commons\Validators\ChunkPasswordValidator;
use Controller\API\Commons\Validators\LoginValidator;
use Controller\Traits\ChunkNotFoundHandlerTrait;
use Exception;
use Model\Comments\CommentDao;

class CommentsController extends JaguaController
{
    use ChunkNotFoundHandlerTrait;

    /**
     * @throws Exception
     */
    public function index(): void
    {
        $this->return404IfTheJobWasDeleted();

        $comments = (new CommentDao($this->getDatabase()))->getCommentsForChunk($this->chunk, [
            'from_id' => $this->request->param('from_id')
        ]);

        $this->response->json(['comments' => $comments]);
    }

    protected function registerValidators(): void
    {
        $this->appendValidator(new LoginValidator($this));
        $Validator = new ChunkPasswordValidator($this);
        $Validator->onSuccess(function () use ($Validator): void {
            $this->chunk = $Validator->getChunk();
        });
        $this->appendValidator($Validator);
    }

}