<?php
/**
 * Created by PhpStorm.
 * User: fregini
 * Date: 30/01/2017
 * Time: 18:09
 */

namespace Controller\API\V2;


use Controller\Abstracts\JaguaController;
use Controller\API\Commons\Exceptions\AuthenticationError;
use Controller\API\Commons\Exceptions\NotFoundException;
use Controller\Traits\RateLimiterTrait;
use Exception;
use Model\ApiKeys\ApiKeyDao;
use Utils\Tools\Utils;

class KeyCheckController extends JaguaController
{

    use RateLimiterTrait;

    private ?ApiKeyDao $apiKeyDao = null;

    private function getApiKeyDao(): ApiKeyDao
    {
        return $this->apiKeyDao ??= new ApiKeyDao($this->getDatabase());
    }

    /**
     * @throws AuthenticationError
     * @throws Exception
     */
    public function ping(): void
    {
        $checkRateLimitEmail = $this->checkAndIncrementRateLimit($this->response, $this->getUser()->email ?? "BLANK_EMAIL", '/api/v2/user/ping', 3);
        $checkRateLimitIp = $this->checkAndIncrementRateLimit($this->response, Utils::getRealIpAddr() ?? "127.0.0.1", '/api/v2/user/ping', 3);

        if ($checkRateLimitEmail) {
            $this->response = $checkRateLimitEmail;

            return;
        }

        if ($checkRateLimitIp) {
            $this->response = $checkRateLimitIp;

            return;
        }

        if (!$this->getApiRecord()) {
            throw new AuthenticationError();
        }

        $this->response->code(200);
    }

    /**
     * @throws NotFoundException
     * @throws AuthenticationError
     * @throws Exception
     */
    public function getUID(): void
    {
        $checkRateLimitEmail = $this->checkAndIncrementRateLimit($this->response, $this->getUser()->email ?? "BLANK_EMAIL", '/api/v2/user/[:user_api_key]', 3);
        $checkRateLimitIp = $this->checkAndIncrementRateLimit($this->response, Utils::getRealIpAddr() ?? "127.0.0.1", '/api/v2/user/[:user_api_key]', 3);

        if ($checkRateLimitEmail) {
            $this->response = $checkRateLimitEmail;

            return;
        }

        if ($checkRateLimitIp) {
            $this->response = $checkRateLimitIp;

            return;
        }

        if (!$this->getApiRecord()) {
            throw new AuthenticationError('Unauthorized', 401);
        }

        // Route params only: in $this->params a JSON body or the query string could replace them.
        // The route /api/v2/user/[a:user_api_key]-[a:user_api_secret] sets both, never empty.
        $routeParams = $this->request->paramsNamed();
        $api_record  = $this->getApiKeyDao()->findByKey($routeParams->get('user_api_key'));

        if ($api_record && $api_record->validSecret($routeParams->get('user_api_secret'))) {
            $userJson = ['user' => ['uid' => $api_record->uid]];
            $this->response->json($userJson);

            return;
        }

        throw new NotFoundException("User not found.", 404);
    }

}
