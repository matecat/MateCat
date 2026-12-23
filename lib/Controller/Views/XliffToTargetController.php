<?php

namespace Controller\Views;

use Controller\Abstracts\BaseJaguaViewController;
use Exception;

class XliffToTargetController extends BaseJaguaViewController
{

    protected bool $isIndexable = true;

    /**
     * @throws Exception
     */
    public function renderView(): never
    {
        $this->setView("xliffToTarget.html");
        $this->render();
    }

}
