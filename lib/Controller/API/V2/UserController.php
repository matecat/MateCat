<?php

namespace Controller\API\V2;

use Controller\Abstracts\AbstractStatefulJaguaController;
use Controller\API\Commons\Validators\JSONRequestValidator;
use Controller\API\Commons\Validators\LoginValidator;
use Exception;
use InvalidArgumentException;
use Matecat\Jagua\Exceptions\LockedResponseException;
use Matecat\Jagua\Exceptions\ResponseAlreadySentException;
use Model\Users\MetadataDao;
use Model\Users\UserDao;
use Model\Users\UserPreference;
use Throwable;
use TypeError;
use Utils\Tools\CatUtils;

class UserController extends AbstractStatefulJaguaController
{
    protected function registerValidators(): void
    {
        $this->appendValidator(new LoginValidator($this));
        $this->appendValidator(new JSONRequestValidator($this));
    }

    /**
     * Edit the user profile
     *
     * @throws LockedResponseException
     * @throws ResponseAlreadySentException
     * @throws TypeError
     * @throws Throwable the update runs inside a transaction scope, which aborts the transaction on
     *                   any throw and re-throws the original, whatever its type
     */
    public function edit(): void
    {
        $json = $this->request->body();
        $json = json_decode($json ?? '', true);

        $data = filter_var_array(
            $json,
            [
                'first_name' => [
                    'filter' => FILTER_CALLBACK,
                    'options' => function ($firstName) {
                        return CatUtils::stripMaliciousContentFromAName($firstName);
                    }
                ],
                'last_name' => [
                    'filter' => FILTER_CALLBACK,
                    'options' => function ($lastName) {
                        return CatUtils::stripMaliciousContentFromAName($lastName);
                    }
                ],
            ]
        );


        try {
            if (empty($data['first_name'])) {
                throw new InvalidArgumentException('First name must contain at least one letter', 400);
            }

            if (empty($data['last_name'])) {
                throw new InvalidArgumentException('Last name must contain at least one letter', 400);
            }

            $user = $this->user;
            $user->first_name = $data['first_name'];
            $user->last_name = $data['last_name'];
            $userDao = new UserDao($this->getDatabase());
            $userDao->updateUser($user);
            // The bust is the whole invalidation: the session does not cache the user row, so there
            // is nothing left here to re-stamp after a rename. The next request resolves the user
            // through getByUid() or getByEmail(), and the door empties both entries.
            $userDao->destroyCache($user);

            $this->response->json([
                'uid' => $user->uid,
                'email' => $user->email,
                'first_name' => $user->first_name,
                'last_name' => $user->last_name,
                'create_date' => $user->create_date,
            ]);
        } catch (Exception $exception) {
            $this->response->code($exception->getCode());

            $this->response->json([
                'error' => $exception->getMessage()
            ]);
        }
    }

    /**
     * @return void
     * @throws InvalidArgumentException
     * @throws LockedResponseException
     * @throws ResponseAlreadySentException
     * @throws TypeError
     */
    public function setMetadata(): void
    {
        $json = (array)json_decode($this->request->body() ?? '', true);

        if (!is_string($json['key'] ?? null)) {
            throw new InvalidArgumentException('`key` required', 400);
        }

        $preference = UserPreference::tryFrom($json['key'])
            ?? throw new InvalidArgumentException('`key` is not a user preference', 400);

        $value = $json['value'] ?? throw new InvalidArgumentException('`value` required', 400);
        $value = is_array($value)
            ? filter_var($value, FILTER_UNSAFE_RAW, FILTER_REQUIRE_ARRAY)
            : filter_var($value, FILTER_SANITIZE_SPECIAL_CHARS);

        if (!is_string($value) && !is_array($value)) {
            throw new InvalidArgumentException('`value` required', 400);
        }

        $uid = $this->user->uid ?? throw new InvalidArgumentException('User not authenticated', 403);

        try {
            $userMetaDao = new MetadataDao($this->getDatabase());
            $metadata = $userMetaDao->set($uid, $preference->value, $value);

            $this->response->json($metadata);
        } catch (Exception $exception) {
            $this->response->code($exception->getCode() > 0 ? $exception->getCode() : 500);

            $this->response->json([
                'error' => $exception->getMessage()
            ]);
        }
    }
}
