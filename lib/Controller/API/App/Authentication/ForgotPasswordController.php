<?php
/**
 * Created by PhpStorm.
 * @author hashashiyyin domenico@translated.net / ostico@gmail.com
 * Date: 10/09/24
 * Time: 15:21
 *
 */

namespace Controller\API\App\Authentication;

use Controller\Abstracts\AbstractStatefulJaguaController;
use Controller\Abstracts\Authentication\SessionTokenStoreHandler;
use Controller\Abstracts\FlashMessage;
use Controller\API\Commons\Exceptions\ValidationError;
use Controller\Traits\RateLimiterTrait;
use Exception;
use Matecat\Jagua\Response;
use Model\Teams\TeamDao;
use Model\Users\Authentication\PasswordResetModel;
use Model\Users\Authentication\PasswordRules;
use Model\Users\Authentication\SignupModel;
use Model\Users\UserDao;
use Predis\PredisException;
use ReflectionException;
use RuntimeException;
use Stomp\Exception\ConnectionException;
use TypeError;
use Utils\Registry\AppConfig;
use Utils\Session\SessionStore;
use Utils\Tools\Utils;
use Utils\Url\CanonicalRoutes;

class ForgotPasswordController extends AbstractStatefulJaguaController
{

    use RateLimiterTrait;
    use PasswordRules;

    /**
     * Step 1
     *
     * Sends a password reset email to the provided email address.
     *
     * @return void
     * @throws PredisException
     * @throws Exception
     */
    public function forgotPassword(): void
    {
        $checkRateLimitEmail = $this->checkAndIncrementRateLimit($this->response, $this->request->param('email') ?? "BLANK_EMAIL", '/api/app/user/forgot_password', 5);
        $checkRateLimitIp = $this->checkAndIncrementRateLimit($this->response, Utils::getRealIpAddr() ?? "127.0.0.1", '/api/app/user/forgot_password', 5);

        if ($checkRateLimitIp instanceof Response) {
            $this->response = $checkRateLimitIp;

            return;
        }

        if ($checkRateLimitEmail instanceof Response) {
            $this->response = $checkRateLimitEmail;

            return;
        }

        $filtered = filter_var_array(
            [
                'email' => $this->request->param('email'),
                'wanted_url' => $this->request->param('wanted_url')
            ],
            [
                'email' => FILTER_SANITIZE_EMAIL,
                'wanted_url' => [
                    'filter' => FILTER_CALLBACK,
                    'options' => function ($wanted_url) {
                        $wanted_url = (string) filter_var($wanted_url, FILTER_SANITIZE_URL);
                        $parsedWanted = parse_url($wanted_url);
                        $parsedHost = parse_url(AppConfig::$HTTPHOST);

                        return ($parsedWanted['host'] ?? '') !== ($parsedHost['host'] ?? '') ? AppConfig::$HTTPHOST : $wanted_url;
                    }
                ]
            ]
        );

        $signupModel = $this->createSignupModel($filtered, $this->sessionStore());

        $doForgotPassword = $this->doForgotPassword($signupModel);

        $this->response->code($doForgotPassword['code']);
        $this->response->json([
            'email' => $signupModel->getParams()['email'],
            'wanted_url' => $signupModel->getParams()['wanted_url'],
            'errors' => $doForgotPassword['errors'],
        ]);
    }

    /**
     *
     * Step 2
     *
     * Authenticates a user for a password reset.
     *
     * This method checks the rate limit, validates the user
     * and redirects the user to the desired URL if successful.
     * If an error occurs during the process, it increments the rate limit counter
     * and redirects the user to the application root.
     *
     * Rate Limiter
     *
     * This is the trade-off: 10+ people behind the same NAT all clicking password-reset links within a ~2 minute window would trigger rate limiting.
     * In practice this is extremely unlikely for a password reset endpoint (unlike a login page).
     *
     * @throws PredisException
     * @throws Exception
     * @throws TypeError
     */
    public function authForPasswordReset(): void
    {
        $ip = Utils::getRealIpAddr() ?? '127.0.0.1';
        $route = '/api/app/user/password_reset';

        $rateLimitResponse = $this->checkAndIncrementRateLimit($this->response, $ip, $route);
        if ($rateLimitResponse instanceof Response) {
            $this->response = $rateLimitResponse;
            return;
        }

        try {
            $reset = $this->createPasswordResetModel($this->sessionStore(), $this->request->param('token'));
            $reset->validateUser();
            $this->response->redirect($reset->flushWantedURL());

            (new FlashMessage($this->sessionStore()))->set('popup', 'passwordReset', FlashMessage::SERVICE);
        } catch (ValidationError $e) {
            (new FlashMessage($this->sessionStore()))->set('passwordReset', $e->getMessage(), FlashMessage::ERROR);
            $this->response->redirect(CanonicalRoutes::appRoot());
        }
    }

    /**
     * Step 3
     *
     * Set the new password
     *
     * @throws ValidationError
     * @throws ReflectionException
     * @throws ConnectionException
     * @throws Exception
     * @throws TypeError
     */
    public function setNewPassword(): void
    {
        $reset = $this->createPasswordResetModel($this->sessionStore());
        $this->rejectControlCharacters($this->request->param('password'));
        $this->rejectControlCharacters($this->request->param('password_confirmation'));
        // Unescaped on purpose: this value is hashed, and the login form compares against that hash.
        $new_password = (string)$this->request->param('password');
        $password_confirmation = (string)$this->request->param('password_confirmation');
        $this->validatePasswordRequirements($new_password, $password_confirmation);
        $reset->resetPassword($new_password);
        $this->user = $reset->getUser() ?? throw new RuntimeException('User not found after password reset');
        $this->broadcastLogout();

        $this->response->code(200);
    }

    /**
     * @param array<string, mixed> $params
     * @return SignupModel
     */
    protected function createSignupModel(array $params, SessionStore $session): SignupModel
    {
        return new SignupModel($params, $session, new UserDao($this->getDatabase()), new TeamDao($this->getDatabase()));
    }

    /**
     * @param string|null $token
     *
     * @return PasswordResetModel
     * @throws TypeError
     */
    protected function createPasswordResetModel(SessionStore $session, ?string $token = null): PasswordResetModel
    {
        return new PasswordResetModel($session, new UserDao($this->getDatabase()), new SessionTokenStoreHandler(), $token);
    }

    /**
     * @param SignupModel $signupModel
     *
     * @return array{errors: list<string>, code: int}
     * @throws Exception
     */
    private function doForgotPassword(SignupModel $signupModel): array
    {
        $params = $signupModel->getParams();

        $email = $params['email'];
        $wanted_url = $params['wanted_url'];
        $errors = [];
        $code = 200;

        if (!$email) {
            $errors[] = 'email is a mandatory field.';
            $code = 400;
        }

        if (!$wanted_url) {
            $errors[] = 'wanted_url is a mandatory field.';
            $code = 400;
        }

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'email is not valid.';
            $code = 400;
        }

        if (!filter_var($wanted_url, FILTER_VALIDATE_URL)) {
            $errors[] = 'wanted_url is not a valid URL.';
            $code = 400;
        }

        if (empty($errors)) {
            $signupModel->forgotPassword();
        }

        return [
            'errors' => $errors,
            'code' => $code,
        ];
    }

}
