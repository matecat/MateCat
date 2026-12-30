<?php

namespace Controller\Views;

use Controller\Abstracts\BaseJaguaViewController;
use Controller\Abstracts\FlashMessage;
use Controller\API\Commons\Exceptions\AuthenticationError;
use Controller\API\Commons\Exceptions\ValidationError as ControllerValidationError;
use Controller\Exceptions\RenderTerminatedException;
use Controller\Traits\RateLimiterTrait;
use Defuse\Crypto\Exception\EnvironmentIsBrokenException;
use Exception;
use InvalidArgumentException;
use Matecat\Jagua\Exceptions\LockedResponseException;
use Matecat\Jagua\Exceptions\ResponseAlreadySentException;
use Model\ConnectedServices\Oauth\OauthClient;
use Model\ConnectedServices\Oauth\ProviderUser;
use Model\ConnectedServices\Oauth\UnidentifiedAccountException;
use Model\Exceptions\NotFoundException;
use Model\Exceptions\ValidationError;
use Model\Users\Authentication\OAuthSignInModel;
use Model\Users\Authentication\PendingOauthLink;
use ReflectionException;
use Throwable;
use TypeError;
use Utils\Email\OauthLinkEmail;
use Utils\Registry\AppConfig;
use Utils\TaskRunner\Exceptions\EndQueueException;
use Utils\TaskRunner\Exceptions\ReQueueException;
use Utils\Tools\Utils;

class OauthResponseHandlerController extends BaseJaguaViewController
{

    use RateLimiterTrait;

    /**
     * @var ProviderUser
     */
    private ProviderUser $remoteUser;

    /**
     * @throws Exception
     * @throws InvalidArgumentException
     * @throws ReflectionException
     * @throws EnvironmentIsBrokenException
     * @throws RenderTerminatedException
     * @throws ResponseAlreadySentException
     * @throws TypeError
     */
    public function renderView(): void
    {
        $params = filter_var_array($this->request->params(), [
            'provider' => ['filter' => FILTER_SANITIZE_SPECIAL_CHARS],
            'state' => ['filter' => FILTER_SANITIZE_SPECIAL_CHARS],
            'code' => ['filter' => FILTER_SANITIZE_SPECIAL_CHARS],
            'error' => ['filter' => FILTER_SANITIZE_SPECIAL_CHARS]
        ]);

        if (empty($params['state']) || $this->sessionStore()->get($params['provider'] . '-' . AppConfig::$XSRF_TOKEN) !== $params['state']) {
            $this->render(401);
        }

        if (!empty($params['code'])) {
            $provider = is_string($params['provider']) ? $params['provider'] : null;
            $this->_processSuccessfulOAuth($params['code'], $provider);
        }

        $this->render(200);
    }

    /**
     * @throws Exception
     */
    protected function initDependencies(): void
    {
        $this->setView('oauth_response_handler.html', ['wanted_url' => $this->sessionStore()->get('wanted_url')]); //https://dev.matecat.com/translate/205-txt/en-GB-it-IT/25-8a4ee829fb52
    }

    /**
     * Successful OAuth2 authentication handling
     *
     * @param string   $code
     * @param string|null $provider
     *
     * @throws Exception
     * @throws EnvironmentIsBrokenException
     * @throws ReflectionException
     * @throws RenderTerminatedException
     * @throws TypeError
     */
    protected function _processSuccessfulOAuth(string $code, ?string $provider = null): void
    {
        // OAuth2 authentication
        $this->_initRemoteUser($code, $provider);

        $model = OAuthSignInModel::create($this->sessionStore(), $this->remoteUser, $this->getDatabase());

        if (!$model->signIn()) {
            $this->requestEmailConfirmation();
        }
    }

    /**
     * Nobody has been signed in: the address is mailed a link that completes the login.
     *
     * @throws Exception
     * @throws TypeError
     * @throws Throwable
     */
    private function requestEmailConfirmation(): void
    {
        if ($this->remoteUser->email === '') {
            $this->logger->warning("{$this->remoteUser->provider} OAuth: no usable email address");

            $this->setPopup('oauthEmailNotVerified');
            $this->render(403);
        }

        $route = '/api/app/user/oauth_link';

        // An IP address can be a whole office, so its limit is looser than the one of a mailbox.
        $isLimited = $this->checkAndIncrementRateLimit($this->response, strtolower($this->remoteUser->email), $route, 3)
            ?? $this->checkAndIncrementRateLimit($this->response, Utils::getRealIpAddr() ?? '127.0.0.1', $route, 30);

        if ($isLimited !== null) {
            $this->setPopup('oauthTooManyAttempts');
            $this->render(429);
        }

        $token = (new PendingOauthLink($this->sessionStore()))->store($this->remoteUser);
        $this->createOauthLinkEmail($token)->send();

        $this->setPopup('oauthConfirmEmail');
    }

    protected function createOauthLinkEmail(string $token): OauthLinkEmail
    {
        return new OauthLinkEmail($this->remoteUser, $token);
    }

    /**
     * This page is a popup that closes itself, so the message is for the page that opened it, which
     * reloads.
     */
    private function setPopup(string $name): void
    {
        (new FlashMessage($this->sessionStore()))->set('popup', $name, FlashMessage::SERVICE);
    }

    /**
     * This method fetches the remote user
     * from the OAuth2 provider
     *
     * @param string      $code
     * @param string|null $provider
     *
     * @throws InvalidArgumentException
     * @throws RenderTerminatedException
     * @throws ResponseAlreadySentException
     * @throws LockedResponseException
     * @throws TypeError
     * @throws AuthenticationError
     * @throws ControllerValidationError
     * @throws EndQueueException
     * @throws NotFoundException
     * @throws ReQueueException
     * @throws ValidationError
     */
    protected function _initRemoteUser(string $code, ?string $provider = null): void
    {
        try {
            $client = OauthClient::getInstance($provider)->getProvider();
            $token = $client->getAccessTokenFromAuthCode($code);
            $remoteUser = $client->getResourceOwner($token);

            // ASCII only: the database may compare an accented address equal to a plain one. The login
            // goes on without an address, because an account that is already linked does not need it.
            if (filter_var($remoteUser->email, FILTER_VALIDATE_EMAIL) === false) {
                $remoteUser->email = '';
                $remoteUser->emailVerified = false;
            }

            $this->remoteUser = $remoteUser;
        } catch (UnidentifiedAccountException $exception) {
            $this->logger->warning($exception->getMessage());

            $this->setPopup('oauthEmailNotVerified');
            $this->render($exception->getCode());
        } catch (Exception $exception) {
            $this->render($exception->getCode() >= 400 && $exception->getCode() < 500 ? $exception->getCode() : 400);
        }
    }

}
