<?php
/**
 * Created by PhpStorm.
 * User: fregini
 * Date: 24/11/2016
 * Time: 18:13
 */

namespace Controller\Abstracts;

use Exception;
use Matecat\Jagua\App;
use Matecat\Jagua\Request;
use Matecat\Jagua\Response;
use Matecat\Jagua\ServiceProvider;
use TypeError;

abstract class AbstractStatefulJaguaController extends JaguaController implements IController
{

    protected bool $useSession = true;

    /**
     * @param Request $request
     * @param Response $response
     * @param ServiceProvider|null $service
     * @param App|null $app
     *
     * @throws Exception
     * @throws TypeError
     */
    public function __construct(Request $request, Response $response, ?ServiceProvider $service = null, ?App $app = null)
    {
        parent::__construct($request, $response, $service, $app);
    }

}