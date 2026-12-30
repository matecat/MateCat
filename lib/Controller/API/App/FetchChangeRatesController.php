<?php

namespace Controller\API\App;

use Controller\Abstracts\JaguaController;
use Controller\API\Commons\Validators\LoginValidator;
use InvalidArgumentException;
use Matecat\Jagua\Exceptions\LockedResponseException;
use Matecat\Jagua\Exceptions\ResponseAlreadySentException;
use Utils\Currency\ChangeRatesFetcher;
use Utils\Currency\TranslatedChangeRatesFetcher;

class FetchChangeRatesController extends JaguaController
{

    protected function registerValidators(): void
    {
        $this->appendValidator(new LoginValidator($this));
    }

    protected function getChangeRatesFetcher(): ChangeRatesFetcher
    {
        return new TranslatedChangeRatesFetcher();
    }

    /**
     * @throws LockedResponseException
     * @throws ResponseAlreadySentException
     * @throws InvalidArgumentException
     */
    public function fetch(): void
    {
        $changeRatesFetcher = $this->getChangeRatesFetcher();
        $changeRatesFetcher->fetchChangeRates();

        $this->response->json([
            "errors" => [],
            "code" => 1,
            'data' => $changeRatesFetcher->getChangeRates()
        ]);
    }
}