<?php

namespace Model\Users\Authentication;

use Controller\Abstracts\Authentication\AuthCookie;
use Controller\Abstracts\Authentication\AuthenticationHelper;
use Controller\Abstracts\Authentication\SessionTokenStoreHandler;
use Controller\Abstracts\FlashMessage;
use Defuse\Crypto\Exception\EnvironmentIsBrokenException;
use Exception;
use Model\ConnectedServices\Oauth\OauthTokenEncryption;
use Model\ConnectedServices\Oauth\ProviderUser;
use Model\DataAccess\IDatabase;
use Model\Teams\TeamDao;
use Model\Users\Identity\UserIdentityDao;
use Model\Users\MetadataDao;
use Model\Users\RedeemableProject;
use Model\Users\UserDao;
use Model\Users\UserStruct;
use ReflectionException;
use RuntimeException;
use Throwable;
use TypeError;
use Utils\Email\WelcomeEmail;
use Utils\Session\SessionStore;
use Utils\Tools\CatUtils;
use Utils\Tools\Utils;

/**
 * Created by PhpStorm.
 * User: fregini
 * Date: 27/02/2018
 * Time: 17:34
 */
class OAuthSignInModel
{

    protected UserStruct $user;

    public function __construct(
        protected SessionStore $session,
        private readonly ProviderUser $remoteUser,
        private readonly UserDao $userDao,
        private readonly MetadataDao $metadataDao,
        private readonly TeamDao $teamDao,
        private readonly UserIdentityDao $identityDao
    ) {
        // Normalised for the same reasons the profile-edit and signup paths normalise: this name
        // reaches the same columns, the same JSON responses and the same email templates. It had no
        // treatment at all before, which made the identity provider the only thing standing between
        // a CR in a display name and the Subject header of a MateCat notification.
        //
        // It also has to be cut to fit. `users`.`first_name` is a varchar(100) and Google's provider
        // puts the account's *full* name in it, so overflow is ordinary rather than hostile —
        // refusing would refuse the login.
        $firstName = CatUtils::stripMaliciousContentFromAName($remoteUser->name);
        $lastName = CatUtils::stripMaliciousContentFromAName($remoteUser->lastName ?? '');

        if ($firstName === '') {
            $firstName = "Anonymous";
        }

        if ($lastName === '') {
            $lastName = "User";
        }

        $this->user = new UserStruct([
            'first_name' => $firstName,
            'last_name' => $lastName,
            'email' => $remoteUser->email
        ]);
    }

    /**
     * @throws TypeError
     */
    public static function create(SessionStore $session, ProviderUser $remoteUser, IDatabase $database): self
    {
        return new self(
            $session,
            $remoteUser,
            new UserDao($database),
            new MetadataDao($database),
            new TeamDao($database),
            new UserIdentityDao($database)
        );
    }

    public function getUser(): UserStruct
    {
        return $this->user;
    }

    /**
     * Signs in the user this provider account is linked to, whatever its email says now.
     *
     * An account that is not linked yet is matched by email, so the email has to be verified. When
     * it is not, nothing is read or written about the user it names and the answer is false: the
     * caller has to have the address confirmed first.
     *
     * @throws ReflectionException
     * @throws Exception
     * @throws TypeError
     * @throws Throwable see _createNewUser()
     */
    public function signIn(): bool
    {
        $linkedUser = $this->findLinkedUser();

        if ($linkedUser === null && !$this->remoteUser->emailVerified) {
            return false;
        }

        $this->user->oauth_access_token = $this->encryptAccessToken();

        $existingUser = $linkedUser ?? $this->userDao->getByEmail($this->remoteUser->email);

        if ($existingUser) {
            $welcome_new_user = !$existingUser->everSignedIn();
            $this->_updateExistingUser($existingUser);
        } else {
            $welcome_new_user = true;
            $this->_createNewUser();
        }

        if ($linkedUser === null) {
            $this->identityDao->link(
                $this->remoteUser,
                $this->user->uid ?? throw new RuntimeException('User uid must be set before linking an identity')
            );
        }

        if ($welcome_new_user) {
            $this->_welcomeNewUser();
        }

        if (!is_null($this->remoteUser->picture)) {
            $this->_updateProfilePicture();
        }

        $this->_updateProvider();
        $this->_authenticateUser();

        $this->createRedeemableProject()->tryToRedeem();

        return true;
    }

    /**
     * @throws ReflectionException
     * @throws Exception
     */
    private function findLinkedUser(): ?UserStruct
    {
        $identity = $this->identityDao->findByRemoteUser($this->remoteUser);

        // Null too when the linked user has been deleted: the account can then be linked again.
        return $identity === null ? null : $this->userDao->getByUid($identity->uid);
    }

    /**
     * @throws EnvironmentIsBrokenException
     * @throws Exception
     * @throws TypeError
     */
    private function encryptAccessToken(): string
    {
        $token = $this->remoteUser->authToken;

        return OauthTokenEncryption::getInstance()->encrypt(json_encode($token) ?: $token);
    }

    /**
     * @throws Exception
     * @throws ReflectionException
     * @throws RuntimeException
     * @throws TypeError
     */
    protected function _updateProfilePicture(): void
    {
        $uid = $this->user->uid ?? throw new RuntimeException('User uid must be set before updating profile picture');
        $profilePictureUrl = $this->remoteUser->picture ?? throw new RuntimeException('Profile picture url must be set before updating profile picture');

        $this->metadataDao->set($uid, $this->remoteUser->provider . '_picture', $profilePictureUrl);
    }

    /**
     * @throws Exception
     * @throws ReflectionException
     * @throws RuntimeException
     * @throws TypeError
     */
    protected function _updateProvider(): void
    {
        $uid = $this->user->uid ?? throw new RuntimeException('User uid must be set before updating provider metadata');

        $this->metadataDao->set($uid, 'oauth_provider', $this->remoteUser->provider);
    }

    /**
     * @throws ReflectionException
     * @throws Exception
     * @throws TypeError
     * @throws Throwable the write runs inside a transaction scope, which aborts the transaction
     *                   on any throw and re-throws the original, whatever its type
     */
    protected function _createNewUser(): void
    {
        $this->user->create_date = Utils::mysqlTimestamp(time());
        $this->user->uid = $this->userDao->insertStruct($this->user) ?: throw new RuntimeException('User uid must be set after OAuth insert');

        $this->teamDao->getDatabaseHandler()->transaction(fn() => $this->teamDao->createPersonalTeam($this->user));
    }

    /**
     * @throws Exception
     * @throws TypeError
     */
    protected function _updateExistingUser(UserStruct $existing_user): void
    {
        $fields = ['oauth_access_token'];

        // A password set at signup is worth nothing until the address is confirmed, and whoever set
        // it never proved to own the address. The owner is here now: the password must not start
        // working when they confirm it later.
        if ($existing_user->email_confirmed_at === null && $existing_user->pass !== null) {
            $existing_user->pass = null;
            $existing_user->salt = null;
            $existing_user->clearAuthToken();
            array_push($fields, 'pass', 'salt', 'confirmation_token', 'confirmation_token_created_at');
        }

        // From here on the stored user is the one signing in: its email can differ from the provider's.
        $existing_user->oauth_access_token = $this->user->oauth_access_token;
        $this->user = $existing_user;

        // Not the whole user, because the DAO logs the struct it is given. The other $fields are null.
        $changes = new UserStruct([
            'uid' => $this->user->uid,
            'oauth_access_token' => $this->user->oauth_access_token,
        ]);

        $this->userDao->updateStruct($changes, ['fields' => $fields]);
        $this->userDao->destroyCache($this->user);
    }

    /**
     * @throws Exception
     * @throws TypeError
     */
    protected function _authenticateUser(): void
    {
        (new AuthCookie(new SessionTokenStoreHandler()))->setCredentials($this->user);
        $this->buildAuthHelper();
    }

    protected function buildAuthHelper(): AuthenticationHelper
    {
        return AuthenticationHelper::fromRequest($this->session, $this->teamDao->getDatabaseHandler());
    }

    /**
     * @throws Exception
     */
    protected function _welcomeNewUser(): void
    {
        $this->createWelcomeEmail()->send();
        (new FlashMessage($this->session))->set('popup', 'profile', FlashMessage::SERVICE);
    }

    protected function createWelcomeEmail(): WelcomeEmail
    {
        return new WelcomeEmail($this->user);
    }

    protected function createRedeemableProject(): RedeemableProject
    {
        return new RedeemableProject(
            $this->user,
            $this->session,
            $this->teamDao
        );
    }

}
