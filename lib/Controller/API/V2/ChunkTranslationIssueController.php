<?php
/**
 * Created by PhpStorm.
 * User: fregini
 * Date: 2/24/16
 * Time: 11:56 AM
 */

namespace Controller\API\V2;

use Controller\Abstracts\JaguaController;
use Controller\API\Commons\Validators\ChunkPasswordValidator;
use Controller\API\Commons\Validators\LoginValidator;
use Controller\Traits\ChunkNotFoundHandlerTrait;
use InvalidArgumentException;
use Model\Exceptions\NotFoundException;
use Model\LQA\EntryCommentDao;
use Model\LQA\EntryDao;
use RuntimeException;
use View\API\V2\Json\SegmentTranslationIssue as JsonFormatter;

class ChunkTranslationIssueController extends JaguaController
{
    use ChunkNotFoundHandlerTrait;

    /**
     * @throws RuntimeException
     * @throws InvalidArgumentException
     * @throws NotFoundException
     */
    public function index(): void
    {
        $this->return404IfTheJobWasDeleted();

        // find all issues by chunk and return the json representation.
        $result = (new EntryDao($this->getDatabase()))->findAllByChunk($this->chunk);

        $json = new JsonFormatter(new EntryCommentDao($this->getDatabase()));
        $rendered = $json->render($result);

        $this->response->json(['issues' => $rendered]);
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