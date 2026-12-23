<?php
/**
 * Created by PhpStorm.
 * User: Domenico <ostico@gmail.com>, <domenico@translated.net>
 * Date: 19/09/2024
 * Time: 09:38
 */

namespace Controller\API\App\Authentication;

use Controller\Abstracts\AbstractStatefulKleinController;
use Controller\Abstracts\Authentication\AuthCookie;
use Controller\Abstracts\Authentication\AuthenticationHelper;
use Controller\Abstracts\Authentication\SessionTokenStoreHandler;
use Controller\Services\RateLimiterService;
use Controller\Traits\RateLimiterTrait;
use Exception;
use Klein\Response;
use Model\Exceptions\NotFoundException;
use Model\Jobs\JobStruct;
use Model\Teams\TeamDao;
use Model\Users\RedeemableProject;
use Model\Users\UserDao;
use ReflectionException;
use Throwable;
use TypeError;
use Utils\ActiveMQ\SocketClock;
use Utils\ActiveMQ\SocketRooms;
use Utils\Registry\AppConfig;
use Utils\Tools\CatUtils;
use Utils\Tools\SimpleJWT;
use Utils\Tools\Utils;

class LoginController extends AbstractStatefulKleinController
{
    use RateLimiterTrait;

    // Klein keys its headers as the server hands them over (HTTP_X_JOB_ID becomes X-Job-Id) and
    // looks them up case-sensitively, so these must be spelled the same way. Clients may send any case.
    public const string SOCKET_JOB_ID_HEADER = 'X-Job-Id';
    public const string SOCKET_JOB_PASSWORD_HEADER = 'X-Job-Password';

    /**
     * The token tells whether a job id and password match (the claims are readable by anyone), so
     * the failed matches of one user on one job are capped per rate-limiter window (61-120s). A
     * legitimate tab with a rotated password fails once per reconnect; past the cap it gets no rooms
     * without a lookup, which is what a mismatch gives it anyway. Per job, so the stale tabs of one
     * job never cost the user's tabs on another job their rooms.
     */
    public const int SOCKET_JOB_MAX_FAILED_MATCHES = 10;
    private const string SOCKET_JOB_MATCH_ROUTE = '/api/app/user/login/socket#job-password';

    /** Injected by the tests; built on first use otherwise. */
    protected ?RateLimiterService $socketJobMatchLimiter = null;

    /**
     * @throws ReflectionException
     * @throws Exception
     * @throws TypeError
     */
    public function directLogout(): void
    {
        $this->logout();
        $this->response->code(200);
    }

    /**
     * @throws Exception
     * @throws TypeError
     * @throws Throwable
     */
    public function login(): void
    {
        $params = filter_var_array($this->request->params(), [
            'email' => FILTER_SANITIZE_EMAIL,
            // Compared against a stored hash byte for byte, so it has to arrive exactly as typed. This
            // must stay in step with how the signup and reset paths store it.
            'password' => FILTER_UNSAFE_RAW
        ]);

        $emailIdentifier = is_string($params['email']) && $params['email'] !== '' ? $params['email'] : 'BLANK_EMAIL';

        $rateLimitEmailResponse = $this->checkAndIncrementRateLimit($this->response, $emailIdentifier, '/api/app/user/login', 5);
        $rateLimitIpResponse = $this->checkAndIncrementRateLimit($this->response, Utils::getRealIpAddr() ?? "127.0.0.1", '/api/app/user/login', 5);

        if ($rateLimitEmailResponse instanceof Response) {
            $this->response = $rateLimitEmailResponse;

            return;
        }

        if ($rateLimitIpResponse instanceof Response) {
            $this->response = $rateLimitIpResponse;

            return;
        }

        // XSRF-Token (Signed Double-Submit): verify signature + expiry, then bind to the session
        $xsrfToken = $this->request->headers()->get(AppConfig::$XSRF_TOKEN);

        if (!is_string($xsrfToken)) {
            $this->response->code(403);

            return;
        }

        try {
            $jwt = SimpleJWT::getValidatedInstanceFromString($xsrfToken, AppConfig::$AUTHSECRET);
        } catch (Exception) {
            $this->response->code(403);

            return;
        }

        // single-use: the token must match the csrf issued to THIS browser session (CWE-352)
        $sessionCsrf = $this->sessionStore()->get('login_csrf');
        $this->sessionStore()->remove('login_csrf');

        $tokenCsrf = $jwt['csrf'];
        if (!is_string($sessionCsrf) || !is_string($tokenCsrf) || !hash_equals($sessionCsrf, $tokenCsrf)) {
            $this->response->code(403);

            return;
        }

        $dao = $this->createUserDao();
        $user = is_string($params['email']) ? $dao->getByEmail($params['email']) : null;

        if ($user && is_string($params['password']) && $user->passwordMatch($params['password']) && !is_null($user->email_confirmed_at)) {
            // The password has just been verified, so this is one of the only two moments the
            // plaintext is in hand. Accounts stored with an empty salt get one now, silently — the
            // updateUser() below writes every column, so it costs no extra query.
            $user->rotateEmptySalt($params['password']);

            $user->clearAuthToken();

            $dao->updateUser($user);
            $dao->destroyCache($user);

            $project = new RedeemableProject(
                $user,
                $this->sessionStore(),
                new TeamDao($this->getDatabase())
            );
            $project->tryToRedeem();

            (new AuthCookie(new SessionTokenStoreHandler()))->setCredentials($user);
            AuthenticationHelper::fromRequest($this->sessionStore(), $this->getDatabase());

            $this->response->code(200);
        } else {
            $this->response->code(404);
        }
    }

    protected function createUserDao(): UserDao
    {
        return new UserDao($this->getDatabase());
    }

    /**
     * Signed Double-Submit Cookie
     * @throws Exception
     * @throws TypeError
     */
    public function token(): void
    {
        $csrf = Utils::uuid4();
        $this->sessionStore()->set('login_csrf', $csrf);

        $jwt = new SimpleJWT(
            [
                "csrf" => $csrf
            ],
            AppConfig::MATECAT_USER_AGENT . AppConfig::$BUILD_NUMBER,
            AppConfig::$AUTHSECRET,
            60
        );
        $this->response->header(AppConfig::$XSRF_TOKEN, $jwt->jsonSerialize());
        $this->response->code(200);
    }

    /**
     * Signed Double-Submit Cookie
     * @throws Exception
     * @throws TypeError
     */
    public function socketToken(): void
    {
        // Two conditions, and both are load-bearing.
        //
        // isLoggedIn() is the ring-proven one: it is false unless this request presented a cookie
        // whose token is still live in active_user_login_tokens:<uid>. Without it this route minted
        // an identity from the session alone, and authenticate() does not clear session['uid'] when
        // the ring rejects — only destroyAuthentication() does. So a user whose tokens had been
        // revoked elsewhere (logout on another device, password change, password reset) went on
        // being handed freshly signed socket credentials for their own uid until the session died
        // of idleness, which for anyone still making requests is never. This route carries no
        // LoginValidator, so nothing else was checking.
        //
        // The session uid is still required, so the set of requests answered 406 does not grow: an
        // api-key caller passes isLoggedIn() but never reaches setUserSession(), so it holds no
        // session uid and is refused exactly as before. This route is the UI's, not the stateless
        // API's.
        //
        // The minted uid is read from the ring-proven identity rather than from the session, so the
        // token cannot name an account the ring did not just authenticate on this request.
        $uid = $this->isLoggedIn() ? $this->user->uid : null;

        if ($uid === null || $this->sessionStore()->get('uid') === null) {
            $this->response->code(406);

            return;
        }

        $claims = ["uid" => $uid];

        // The rooms of the job the editor is open on (see SocketRooms). The claims are optional: a page
        // with no job sends no headers and gets only its uid. An id or password that no longer matches
        // (rotated, split, merged) gives a token without the rooms, never an error: the editor retries
        // a failed token every two seconds, forever, and would lose its logout and global messages.
        $chunk = $this->resolveSocketChunk($uid);
        if ($chunk !== null) {
            // A loaded chunk always has its id; the cast only narrows ?int.
            // @infection-ignore CastInt
            $idJob = (int)$chunk->id;
            $claims['id_job'] = $idJob;
            $claims['id_project'] = $chunk->id_project;
            $claims['room'] = SocketRooms::job($idJob);
            // To the millisecond, unlike `iat`: node drops the rooms of a token issued before the last
            // revocation of the room (JobRoomRevokedMessage).
            $claims['room_issued_at'] = SocketClock::nowMs();
        }

        $jwt = new SimpleJWT(
            $claims,
            AppConfig::MATECAT_USER_AGENT . AppConfig::$BUILD_NUMBER,
            AppConfig::$AUTHSECRET,
            60
        );

        $this->response->header(AppConfig::$XSRF_TOKEN, $jwt->jsonSerialize());
        $this->response->code(200);
    }

    /**
     * The chunk named by the `X-Job-Id` and `X-Job-Password` request headers, when the password is
     * its translate password or one of its review passwords. Headers rather than the query string,
     * so the password stays out of the access logs.
     */
    private function resolveSocketChunk(int $uid): ?JobStruct
    {
        $idJob = (int)$this->request->headers()->get(self::SOCKET_JOB_ID_HEADER);
        $password = (string)$this->request->headers()->get(self::SOCKET_JOB_PASSWORD_HEADER);

        if ($idJob <= 0 || $password === '') {
            return null;
        }

        // Any failure, a database or Redis error included, gives a token without the rooms, never an
        // error: see socketToken().
        try {
            $limiter = $this->socketJobMatchLimiter ?? new RateLimiterService();
            $limiterKey = 'uid:' . $uid . ':job:' . $idJob;

            if ($limiter->isLimited($limiterKey, self::SOCKET_JOB_MATCH_ROUTE, self::SOCKET_JOB_MAX_FAILED_MATCHES)) {
                $this->logger->warning('Socket token minted without job rooms: too many failed job password matches', ['id_job' => $idJob, 'uid' => $uid]);

                return null;
            }

            $chunk = $this->findSocketChunk($idJob, $password);
            if ($chunk === null) {
                $this->logger->debug('Socket token minted without job rooms: the job id and password do not match', ['id_job' => $idJob]);
                $limiter->increment($limiterKey, self::SOCKET_JOB_MATCH_ROUTE, 1);
            }

            return $chunk;
        } catch (Throwable $e) {
            $this->logger->error('Socket token minted without job rooms: the job lookup failed: ' . $e->getMessage(), ['id_job' => $idJob]);

            return null;
        }
    }

    /**
     * @throws Exception
     */
    private function findSocketChunk(int $idJob, string $password): ?JobStruct
    {
        try {
            return (new CatUtils($this->getDatabase()))->getJobFromIdAndAnyPassword($idJob, $password);
        } catch (NotFoundException) {
            // A review password whose chunk is gone: no rooms, never an error.
            return null;
        }
    }

}
