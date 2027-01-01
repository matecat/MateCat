<?php
/**
 * Created by PhpStorm.
 * @author ostico domenico@translated.net / ostico@gmail.com
 * Date: 30/05/19
 * Time: 12.05
 *
 */

namespace Controller\API\App;


use Controller\Abstracts\JaguaController;
use Controller\API\Commons\Validators\EngineOwnershipValidator;
use Controller\API\Commons\Validators\LoginValidator;
use Exception;
use Utils\Engines\Intento;

class IntentoController extends JaguaController
{

    protected Intento $intentoEngine;

    /**
     * The routing list is fetched with the engine owner's API key, so the engine must be an active
     * Intento engine of the logged-in user.
     */
    protected function registerValidators(): void
    {
        $loginValidator = new LoginValidator($this);
        // The cast only satisfies the int parameter: without strict_types PHP coerces the numeric string anyway.
        // @infection-ignore CastInt
        $engineOwnerValidator = new EngineOwnershipValidator($this, (int)filter_var($this->request->param('engineId'), FILTER_SANITIZE_NUMBER_INT), Intento::class);

        $loginValidator->onSuccess(function () use ($engineOwnerValidator): void {
            $engineOwnerValidator->validate();
        })->onSuccess(function () use ($engineOwnerValidator): void {
            $this->intentoEngine = $engineOwnerValidator->getEngine();
        });

        $this->appendValidator($loginValidator);
    }

    /**
     * @throws Exception
     */
    public function routingList(): void
    {
        $this->response->json($this->intentoEngine->getRoutingList());
    }

}
