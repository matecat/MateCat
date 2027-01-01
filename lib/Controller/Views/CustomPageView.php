<?php

namespace Controller\Views;

use Controller\Abstracts\BaseJaguaViewController;
use Matecat\Jagua\App;
use Matecat\Jagua\Request;
use Matecat\Jagua\Response;
use Model\DataAccess\IDatabase;

/**
 * Created by PhpStorm.
 * @author domenico domenico@translated.net / ostico@gmail.com
 * Date: 09/05/2025
 * Time: 12.08
 *
 */
class CustomPageView extends BaseJaguaViewController
{

    public function __construct(IDatabase $database)
    {
        $app = new App();
        $app->register('getDatabase', fn(): IDatabase => $database);
        parent::__construct(Request::createFromGlobals(), new Response(), null, $app);
    }

}
