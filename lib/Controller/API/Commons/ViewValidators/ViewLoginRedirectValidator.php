<?php
/**
 * Created by PhpStorm.
 * @author domenico domenico@translated.net / ostico@gmail.com
 * Date: 14/04/17
 * Time: 21.19
 *
 */

namespace Controller\API\Commons\ViewValidators;


use Controller\Abstracts\BaseJaguaViewController;
use Controller\API\Commons\Validators\Base;

class ViewLoginRedirectValidator extends Base
{

    /**
     * @param BaseJaguaViewController $controller
     */
    public function __construct(BaseJaguaViewController $controller)
    {
        parent::__construct($controller);
    }

    public function _validate(): void
    {
        if (!$this->controller->isLoggedIn()) {
            /** @var BaseJaguaViewController $controller */
            $controller = $this->controller;
            $controller->redirectToSignin();
        } else {
            /** @var BaseJaguaViewController $controller */
            $controller = $this->controller;

            // handle redirect after login
            if ($controller->hasWantedUrl()) {
                $controller->redirectToWantedUrl();
            }
        }
    }
}