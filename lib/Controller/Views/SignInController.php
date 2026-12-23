<?php

namespace Controller\Views;

use Controller\Abstracts\BaseJaguaViewController;
use Exception;

class SignInController extends BaseJaguaViewController
{

    protected bool $isIndexable = true;

    /**
     * Renders the appropriate view based on the user's session and login status.
     *
     * @return never
     * @throws Exception
     */
    public function renderView(): never
    {
        if ($this->isLoggedIn() && $this->sessionStore()->has('wanted_url')) {
            $this->redirectToWantedUrl();
        }

        $this->setView("signin.html");
        $this->render();
    }

}