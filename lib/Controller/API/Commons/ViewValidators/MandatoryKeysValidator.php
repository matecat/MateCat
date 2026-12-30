<?php
/**
 * Created by PhpStorm.
 * @author Domenico Lupinetti (hashashiyyin) domenico@translated.net / ostico@gmail.com
 * Date: 15/05/25
 * Time: 11:14
 *
 */

namespace Controller\API\Commons\ViewValidators;

use Controller\Abstracts\BaseJaguaViewController;
use Controller\API\Commons\Validators\Base;
use Utils\Registry\AppConfig;

class MandatoryKeysValidator extends Base
{

    /**
     * @param BaseJaguaViewController $controller
     */
    public function __construct(BaseJaguaViewController $controller)
    {
        parent::__construct($controller);
    }

    /**
     * @inheritDoc
     */
    protected function _validate(): void
    {
        if (!AppConfig::areMandatoryKeysPresent()) {
            /** @var BaseJaguaViewController $controller */
            $controller = $this->controller;
            $controller->setView('badConfiguration.html', [], 503);
            $controller->render();
        }
    }
}