<?php


namespace Controller\API\App;


use Controller\Abstracts\JaguaController;
use InvalidArgumentException;
use Matecat\Jagua\Exceptions\LockedResponseException;
use Matecat\Jagua\Exceptions\ResponseAlreadySentException;
use Matecat\Locales\Languages;

class SupportedLanguagesController extends JaguaController
{


    /**
     * @throws LockedResponseException
     * @throws ResponseAlreadySentException
     * @throws InvalidArgumentException
     */
    public function index(): void
    {
        $lang_handler = Languages::getInstance();
        $languages_array = $lang_handler->getEnabledLanguages();
        $this->response->json(
            array_values($languages_array)
        );
    }

}