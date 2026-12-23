<?php
/**
 * Created by PhpStorm.
 * @author domenico domenico@translated.net / ostico@gmail.com
 * Date: 27/10/17
 * Time: 13.25
 *
 */

namespace Controller\API\V2;


use Controller\Abstracts\JaguaController;
use Controller\API\Commons\Validators\LoginValidator;
use Exception;
use Model\Engines\EngineDAO;
use Model\Engines\Structs\EngineStruct;
use Model\Engines\Structs\NONEStruct;
use View\API\V2\Json\Engine;

class EnginesController extends JaguaController
{

    protected function registerValidators(): void
    {
        $this->appendValidator(new LoginValidator($this));
    }

    /**
     * @throws Exception
     */
    public function listEngines(): void
    {
        $engineDAO = new EngineDAO($this->getDatabase());
        $engineStruct = EngineStruct::getStruct();
        $engineStruct->uid = $this->user->uid;
        $engineStruct->active = true;

        $eng = $engineDAO->setCacheTTL(60 * 5)->read($engineStruct);
        // A row whose engine class no longer exists (a retired ModernMT engine) is read back as the
        // NONE placeholder. It is not an engine the user can pick, so the list leaves it out.
        $eng = array_filter($eng, static fn(EngineStruct $engine): bool => !$engine instanceof NONEStruct);
        $formatter = new Engine($eng);
        $this->response->json($formatter->render());
    }

}