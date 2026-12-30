<?php

namespace Controller\Abstracts;

use Controller\API\Commons\Exceptions\AuthenticationError;
use Controller\API\Commons\Exceptions\ValidationError as ControllerValidationError;
use Controller\API\Commons\ViewValidators\MandatoryKeysValidator;
use Controller\Exceptions\RenderTerminatedException;
use Exception;
use InvalidArgumentException;
use Matecat\Jagua\App;
use Matecat\Jagua\Exceptions\LockedResponseException;
use Matecat\Jagua\Exceptions\ResponseAlreadySentException;
use Matecat\Jagua\Request;
use Matecat\Jagua\Response;
use Matecat\Jagua\ServiceProvider;
use Model\ConnectedServices\Oauth\Facebook\FacebookProvider;
use Model\ConnectedServices\Oauth\Github\GithubProvider;
use Model\ConnectedServices\Oauth\Google\GoogleProvider;
use Model\ConnectedServices\Oauth\LinkedIn\LinkedInProvider;
use Model\ConnectedServices\Oauth\Microsoft\MicrosoftProvider;
use Model\ConnectedServices\Oauth\OauthClient;
use Model\Exceptions\NotFoundException;
use Model\Exceptions\ValidationError;
use Model\FeaturesBase\Hook\Event\Filter\ContentSecurityPolicySourcesEvent;
use Model\FeaturesBase\Hook\Event\Filter\IsAnInternalUserEvent;
use Model\FeaturesBase\Hook\Event\Run\DecorateViewEvent;
use PHPTAL;
use TypeError;
use Utils\Registry\AppConfig;
use Utils\TaskRunner\Exceptions\EndQueueException;
use Utils\TaskRunner\Exceptions\ReQueueException;
use Utils\Templating\BootstrapConfig;
use Utils\Templating\PHPTalBoolean;
use Utils\Templating\PHPTalMap;
use Utils\Templating\PHPTALWithAppend;
use Utils\Tools\Utils;

/**
 * Created by PhpStorm.
 * User: fregini
 * Date: 06/10/16
 * Time: 10:24
 */
abstract class BaseJaguaViewController extends AbstractStatefulJaguaController implements IController
{

    protected bool $isView = true;

    /**
     * Whether a search engine may list this view's URL. Off unless a view opts in, because most of
     * them address a specific job and carry its password in the URL: the link is the credential, so
     * one published on a crawlable page puts the address in a search index.
     *
     * A `Disallow` in robots.txt did not prevent that — it stops the fetch, not the listing, and an
     * address reached through an inbound link is listed without ever being read. Only
     * `X-Robots-Tag: noindex` removes it, and a crawler reads that on the page itself, which is why
     * the answer has to come from here rather than from a file listing paths.
     *
     * Opting in is a deliberate choice for a page that exists to be found: the entry page, sign-in
     * and the public converter. A new view is not indexable by omission.
     *
     * Opting in is not enough on its own: the installation has to allow indexing too, see
     * mayBeIndexed().
     */
    protected bool $isIndexable = false;

    /**
     * @var PHPTALWithAppend
     */
    protected PHPTAL $view;

    /**
     * @var integer
     */
    protected int $httpCode = 500;

    /**
     * Routed entry point for every view controller.
     *
     * Concrete controllers build their view (setView) and emit it (render).
     * May terminate the request (`never`) — a covariant-compatible return type.
     *
     * @return void
     * @throws Exception
     */
    public function renderView(): void
    {
        $this->render();
    }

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
        $this->timingLogFileName = 'view_controller_calls_time.log';
        $this->appendValidator(new MandatoryKeysValidator($this));
    }

    /**
     * @param string $template_name
     * @param array<string, mixed> $params
     * @param int $code
     *
     * @return void
     * @throws Exception
     */
    public function setView(string $template_name, array $params = [], int $code = 200): void
    {
        $templatePath = AppConfig::$TEMPLATE_ROOT . "/$template_name";
        $this->view = new PHPTALWithAppend($templatePath);
        $this->httpCode = $code;

        // Part of setting up the view, not of filling it: it holds no values of its own, it reads the
        // view's back and encodes them at the moment the template renders it. Whatever has been
        // assigned by then is in the document, so nothing here depends on the order below.
        $this->view->set('config_json', new BootstrapConfig($this->view));

        // `?: '/'` reproduces here, once, the `| string:/` fallback the templates used to apply
        // inline. `| string:/` only fires on an empty value, so a value that is already '/' renders
        // identically wherever that fallback is still written.
        $this->view->{'basepath'} = AppConfig::$BASEURL ?: '/';
        $this->view->{'hostpath'} = AppConfig::$HTTPHOST ?: '/';
        $this->view->{'build_number'} = AppConfig::$BUILD_NUMBER;
        $this->view->{'support_mail'} = AppConfig::$SUPPORT_MAIL;
        $this->view->{'enableMultiDomainApi'} = new PHPTalBoolean(AppConfig::$ENABLE_MULTI_DOMAIN_API);
        $this->view->{'ajaxDomainsNumber'} = AppConfig::$AJAX_DOMAINS;
        $this->view->{'maxFileSize'} = AppConfig::$MAX_UPLOAD_FILE_SIZE;
        $this->view->{'maxTMXFileSize'} = AppConfig::$MAX_UPLOAD_TMX_FILE_SIZE;
        $this->view->{'flashMessages'} = (new FlashMessage($this->sessionStore()))->flush();

        if ($this->isLoggedIn()) {
            $this->getFeatureSet()->loadFromUserEmail($this->user->email ?? '');
        }

        $this->view->{'user_plugins'} = new PHPTalMap($this->getFeatureSet()->getCodes());
        $this->view->{'isLoggedIn'} = new PHPTalBoolean($this->isLoggedIn());
        $this->view->{'userMail'} = $this->getUser()->email ?? '';
        $this->view->{'isAnInternalUser'} = new PHPTalBoolean($this->getFeatureSet()->dispatch(new IsAnInternalUserEvent($this->getUser()->email ?? ''))->isInternal());

        $this->view->{'footer_js'} = [];
        $this->view->{'config_js'} = [];

        /**
         * This is a unique ID generated at runtime.
         * It is injected into the nonce attribute of `< script >` tags to allow browsers to safely execute the contained CSS and JavaScript.
         */
        $nonce = Utils::uuid4();
        $this->view->{'x_nonce_unique_id'} = $nonce;

        // init oauth clients — graceful degradation on provider init failure
        try {
            $this->view->{'googleAuthURL'} = (AppConfig::$GOOGLE_OAUTH_CLIENT_ID) ? OauthClient::getInstance(GoogleProvider::PROVIDER_NAME)->getAuthorizationUrl($this->sessionStore()) : "";
            $this->view->{'githubAuthUrl'} = (AppConfig::$GITHUB_OAUTH_CLIENT_ID) ? OauthClient::getInstance(GithubProvider::PROVIDER_NAME)->getAuthorizationUrl($this->sessionStore()) : "";
            $this->view->{'linkedInAuthUrl'} = (AppConfig::$LINKEDIN_OAUTH_CLIENT_ID) ? OauthClient::getInstance(LinkedInProvider::PROVIDER_NAME)->getAuthorizationUrl($this->sessionStore()) : "";
            $this->view->{'microsoftAuthUrl'} = (AppConfig::$MICROSOFT_OAUTH_CLIENT_ID) ? OauthClient::getInstance(MicrosoftProvider::PROVIDER_NAME)->getAuthorizationUrl($this->sessionStore()) : "";
            $this->view->{'facebookAuthUrl'} = (AppConfig::$FACEBOOK_OAUTH_CLIENT_ID) ? OauthClient::getInstance(FacebookProvider::PROVIDER_NAME)->getAuthorizationUrl($this->sessionStore()) : "";
        } catch (TypeError) {
            $this->view->{'googleAuthURL'} = "";
            $this->view->{'githubAuthUrl'} = "";
            $this->view->{'linkedInAuthUrl'} = "";
            $this->view->{'microsoftAuthUrl'} = "";
            $this->view->{'facebookAuthUrl'} = "";
        }

        $this->view->{'googleDriveEnabled'} = new PHPTalBoolean(AppConfig::isGDriveConfigured());
        try {
            $this->view->{'gdriveAuthURL'} = ($this->isLoggedIn() && AppConfig::isGDriveConfigured()) ? OauthClient::getInstance(
                GoogleProvider::PROVIDER_NAME,
                AppConfig::$HTTPHOST . "/gdrive/oauth/response"
            )->getAuthorizationUrl($this->sessionStore(), 'drive') : "";
        } catch (TypeError) {
            $this->view->{'gdriveAuthURL'} = "";
        }

        $parsedHost = parse_url(AppConfig::$HTTPHOST);
        $this->view->{'x_self_ajax_location_hosts'} = AppConfig::$ENABLE_MULTI_DOMAIN_API && is_array($parsedHost) && isset($parsedHost['host'])
            ? " *.ajax." . $parsedHost['host']
            : null;

        $this->addParamsToView($params);
        $this->view->setOutputMode(PHPTAL::HTML5);

        $this->getFeatureSet()->dispatch(new DecorateViewEvent($this->view, $template_name, $nonce));
    }

    /**
     * @param array<string, mixed> $params
     *
     * @throws Exception
     */
    public function addParamsToView(array $params): void
    {
        if (!isset($this->view)) {
            throw new Exception('View not set. Method `setView` must be called before `addParams`');
        }

        foreach ($params as $key => $value) {
            $this->view->{$key} = $value;
        }
    }

    /**
     * @param $httpCode integer
     */
    public function setCode(int $httpCode): void
    {
        $this->httpCode = $httpCode;
    }

    /**
     * @param int|null $code
     *
     * @return never
     *
     * @throws LockedResponseException
     * @throws RenderTerminatedException
     * @throws AuthenticationError
     * @throws ControllerValidationError
     * @throws EndQueueException
     * @throws NotFoundException
     * @throws ReQueueException
     * @throws ValidationError
     * @throws ResponseAlreadySentException
     * @throws InvalidArgumentException
     */
    public function render(?int $code = null): never
    {
        $this->response->noCache();

        if (!$this->mayBeIndexed()) {
            $this->response->header('X-Robots-Tag', 'noindex, nofollow');
        }

        $this->response->code($code ?? $this->httpCode);

        if (isset($this->view)) {
            // Dispatched here, not in setView(): the cattool and the context preview load the project's
            // features after setView(), and the hosts a page needs belong to the project's plugins.
            $this->view->{'x_plugin_csp'} = $this->getFeatureSet()
                ->dispatch(new ContentSecurityPolicySourcesEvent())
                ->getSources();
            $this->response->body($this->view->execute());
        }

        $this->response->send();
        $this->_logWithTime();

        if (AppConfig::$ENV === 'testing') {
            throw new RenderTerminatedException();
        }

        die();
    }

    /**
     * Whether a post-login destination was recorded. Public so ViewLoginRedirectValidator can ask
     * without the store leaking out of the controller.
     */
    public function hasWantedUrl(): bool
    {
        return $this->sessionStore()->has('wanted_url');
    }

    /**
     * A view that must not be listed has to say so on a redirect as well. A crawler reaching a job
     * URL carries no session, so it is sent to sign-in and never reaches render(): without the
     * header on that response the address it followed is still eligible to be listed.
     *
     * The two redirects below write headers directly instead of going through the Jagua response,
     * so this one goes out the same way. Kept overridable so a test can observe it, since a header
     * emitted under CLI cannot be read back.
     */
    protected function sendNoIndexHeaderOnRedirect(): void
    {
        if (!$this->mayBeIndexed()) {
            $this->emitRawHeader('X-Robots-Tag: noindex, nofollow');
        }
    }

    /**
     * Whether a search engine may list this response. Three conditions, all required:
     * the view opts in ($isIndexable), the installation allows indexing
     * (AppConfig::$ALLOW_SEARCH_INDEXING), and the request reached the installation's own host.
     *
     * The host check keeps an alias out of the index. Example: with HTTPHOST
     * `https://www.matecat.com`, a request to `1.ajax.www.matecat.com` gets noindex, while
     * `WWW.MATECAT.COM:443` does not (case and port are ignored).
     */
    private function mayBeIndexed(): bool
    {
        if (!$this->isIndexable || !AppConfig::$ALLOW_SEARCH_INDEXING) {
            return false;
        }

        $ownHost     = parse_url(AppConfig::$HTTPHOST, PHP_URL_HOST);
        $requestHost = parse_url('//' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST);

        return is_string($ownHost) && is_string($requestHost) && strcasecmp($ownHost, $requestHost) === 0;
    }

    /**
     * The one line a test can replace: a header emitted under CLI cannot be read back. Every raw
     * header on the redirect path goes through here, so a test observing this observes all of them.
     */
    protected function emitRawHeader(string $header, bool $replace = true): void
    {
        header($header, $replace);
    }

    public function redirectToWantedUrl(): never
    {
        $this->sendNoIndexHeaderOnRedirect();

        $wantedUrl = $this->sessionStore()->get('wanted_url');
        $wantedUrl = is_string($wantedUrl) ? $wantedUrl : '';
        $this->sessionStore()->remove('wanted_url');

        $this->emitRawHeader("Location: " . AppConfig::$HTTPHOST . AppConfig::$BASEURL . $wantedUrl, false);

        if (AppConfig::$ENV === 'testing') {
            throw new RenderTerminatedException();
        }

        die();
    }

    public function redirectToSignin(): never
    {
        $this->sendNoIndexHeaderOnRedirect();

        $this->sessionStore()->set('wanted_url', ltrim($_SERVER['REQUEST_URI'], '/'));
        $this->emitRawHeader("Location: " . AppConfig::$HTTPHOST . AppConfig::$BASEURL . "signin", false);

        if (AppConfig::$ENV === 'testing') {
            throw new RenderTerminatedException();
        }

        die();
    }

}
