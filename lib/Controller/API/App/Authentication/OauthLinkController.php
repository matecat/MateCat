<?php

namespace Controller\API\App\Authentication;

use Controller\Abstracts\AbstractStatefulJaguaController;
use Controller\API\Commons\Exceptions\ValidationError;
use Controller\Exceptions\RenderTerminatedException;
use Controller\Views\CustomPageView;
use Exception;
use InvalidArgumentException;
use Matecat\Jagua\Exceptions\ResponseAlreadySentException;
use Model\ConnectedServices\Oauth\ProviderUser;
use Model\Users\Authentication\OAuthSignInModel;
use Model\Users\Authentication\PendingOauthLink;
use TypeError;
use Utils\Url\CanonicalRoutes;

/**
 * Completes a provider login whose email address had to be confirmed.
 */
class OauthLinkController extends AbstractStatefulJaguaController
{

    /**
     * @throws Exception
     * @throws TypeError
     */
    public function confirm(): void
    {
        $token = $this->request->param('token');

        try {
            $remoteUser = (new PendingOauthLink($this->sessionStore()))->redeem(is_string($token) ? $token : '');
        } catch (ValidationError) {
            $this->renderErrorPage();

            return;
        }

        $this->createSignInModel($remoteUser)->signIn();

        $this->response->redirect($this->takeDestination());
    }

    /**
     * The page the user was after when asked to log in. Pages store it as a path without the leading
     * slash, signup as a full URL. Anything that is not on this host is taken as a path, so that it
     * cannot lead away from it.
     *
     * @throws Exception
     */
    private function takeDestination(): string
    {
        $root = CanonicalRoutes::appRoot();
        $wantedUrl = $this->sessionStore()->get('wanted_url');
        $this->sessionStore()->remove('wanted_url');

        if (!is_string($wantedUrl) || $wantedUrl === '') {
            return $root;
        }

        return str_starts_with($wantedUrl, $root) ? $wantedUrl : $root . $wantedUrl;
    }

    /**
     * @throws TypeError
     */
    protected function createSignInModel(ProviderUser $remoteUser): OAuthSignInModel
    {
        return OAuthSignInModel::create($this->sessionStore(), $remoteUser, $this->getDatabase());
    }

    /**
     * @throws Exception
     * @throws RenderTerminatedException
     * @throws InvalidArgumentException
     * @throws ResponseAlreadySentException
     * @throws TypeError
     */
    protected function renderErrorPage(): void
    {
        $controllerInstance = new CustomPageView($this->getDatabase());
        $controllerInstance->setView('410.html', [], 410);
        $controllerInstance->render();
    }

}
