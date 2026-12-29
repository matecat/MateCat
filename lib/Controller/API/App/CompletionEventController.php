<?php
/**
 * Created by PhpStorm.
 * User: fregini
 * Date: 31/05/2017
 * Time: 14:57
 */


namespace Controller\API\App;

use Controller\Abstracts\JaguaController;
use Controller\API\Commons\Validators\ChunkPasswordValidator;
use Controller\API\Commons\Validators\LoginValidator;
use Exception;
use Model\ChunksCompletion\ChunkCompletionEventDao;
use Model\ChunksCompletion\ChunkCompletionEventStruct;
use Model\Exceptions\NotFoundException;
use Model\FeaturesBase\Hook\Event\Run\AlterChunkReviewStructEvent;
use Model\Jobs\JobStruct;
use Model\Projects\ProjectDao;
use Throwable;

class CompletionEventController extends JaguaController
{

    /**
     * @var JobStruct
     */
    protected JobStruct $chunk;

    /**
     * @var ChunkCompletionEventStruct
     */
    protected ChunkCompletionEventStruct $event;

    /**
     * @throws Exception
     */
    protected function registerValidators(): void
    {
        $this->appendValidator(new LoginValidator($this));

        $Validator = new ChunkPasswordValidator($this);
        $Validator->onSuccess(function () use ($Validator): void {
            $event = (new ChunkCompletionEventDao($this->getDatabase()))->getByIdAndChunk($this->getParams()['id_event'], $Validator->getChunk());

            if (!$event) {
                throw new NotFoundException("Event not found.", 404);
            }

            $this->chunk = $Validator->getChunk();
            $this->event = $event;
            $this->featureSet->loadForProject($this->chunk->getProject(new ProjectDao($this->getDatabase()), 60 * 60));
        });

        $this->appendValidator($Validator);
    }

    /**
     * @throws Exception
     * @throws Throwable
     */
    public function delete(): void
    {
        $this->__performUndo();
        $this->response->code(200);
        $this->response->send();
    }

    /**
     * @throws Exception
     * @throws Throwable the write runs inside a transaction scope, which aborts the transaction
     *                   on any throw and re-throws the original, whatever its type
     */
    private function __performUndo(): void
    {
        $this->getDatabase()->transaction(function (): void {
            /**
             * This method means to allow project_completion to work alone, the undo feature belongs to AbstractRevisionFeature
             */
            $this->featureSet->dispatch(new AlterChunkReviewStructEvent($this->event));

            (new ChunkCompletionEventDao($this->getDatabase()))->deleteEvent($this->event);
        });
    }

}
