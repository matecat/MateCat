<?php

namespace Controller\API\V3;

use Controller\Abstracts\JaguaController;
use Controller\API\Commons\Validators\EngineOwnershipValidator;
use Controller\API\Commons\Validators\LoginValidator;
use Exception;
use Lara\LaraException;
use Utils\Engines\Lara;

class LaraController extends JaguaController
{

    protected Lara $laraEngine;

    protected function registerValidators(): void
    {
        $loginValidator = new LoginValidator($this);
        $engineOwnerValidator = new EngineOwnershipValidator($this, (int)filter_var($this->request->param('engineId'), FILTER_SANITIZE_NUMBER_INT), Lara::class);

        $loginValidator->onSuccess(function () use ($engineOwnerValidator): void {
            $engineOwnerValidator->validate();
        })->onSuccess(function () use ($engineOwnerValidator): void {
            $this->laraEngine = $engineOwnerValidator->getEngine();
        });

        $this->appendValidator($loginValidator);
    }

    /**
     * Get all the customer's Lara glossaries
     * @throws LaraException
     * @throws Exception
     */
    public function glossaries(): void
    {
        $glossaries = $this->laraEngine->getGlossaries();

        $this->response->status()->setCode(200);
        $this->response->json($glossaries);
    }

}
