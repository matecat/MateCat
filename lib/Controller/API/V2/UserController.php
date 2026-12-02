<?php

namespace Controller\API\V2;

use Controller\Abstracts\AbstractStatefulKleinController;
use Controller\API\Commons\Validators\JSONRequestValidator;
use Controller\API\Commons\Validators\LoginValidator;
use Exception;
use InvalidArgumentException;
use Klein\Exceptions\LockedResponseException;
use Klein\Exceptions\ResponseAlreadySentException;
use Model\Users\MetadataDao;
use Model\Users\UserDao;
use Throwable;
use TypeError;
use Utils\Tools\CatUtils;

class UserController extends AbstractStatefulKleinController
{
    /**
     * RFC 5321 caps a mailbox at 254 characters, and FILTER_VALIDATE_EMAIL refuses anything longer.
     * Checked first so a long address is told why rather than called invalid.
     */
    private const int COMMUNICATION_EMAIL_MAX_LENGTH = 254;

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
     * Set or clear the user's communication email.
     *
     * Body: `{"communication_email": "name@example.com"}`. An empty string or null clears it, and
     * the login email is used again.
     *
     * @throws LockedResponseException
     * @throws ResponseAlreadySentException
     * @throws TypeError
     * @throws Throwable the update runs inside a transaction scope, which aborts the transaction on
     *                   any throw and re-throws the original, whatever its type
     */
    public function editCommunicationEmail(): void
    {
        try {
            $communicationEmail = self::validateCommunicationEmail(json_decode($this->request->body() ?? '', true));
            $uid = $this->user->uid ?? throw new InvalidArgumentException('User not authenticated', 403);
        } catch (InvalidArgumentException $exception) {
            $this->response->code($exception->getCode());
            $this->response->json([
                'error' => $exception->getMessage()
            ]);

            return;
        }

        $user = (new UserDao($this->getDatabase()))->updateCommunicationEmail($uid, $communicationEmail);

        $this->response->json([
            'uid' => $user->uid,
            'email' => $user->email,
            'communication_email' => $user->communication_email,
        ]);
    }

    /**
     * Returns the normalized address, or null when the request clears it.
     *
     * FILTER_VALIDATE_EMAIL without FILTER_FLAG_EMAIL_UNICODE accepts ASCII only, so no address
     * that passes can carry a character the column could fail to store. The address will be used
     * for emails, so three forms the filter accepts are refused too: a quoted local part, which is
     * the only place control characters can hide (`"a\r\nBcc:x@evil.com"@example.com`); an IP
     * literal (`a@[127.0.0.1]`); and `/ ? #`, which make it read as a link, as in TeamModel.
     *
     * @param mixed $json the decoded request body
     *
     * @throws InvalidArgumentException
     */
    private static function validateCommunicationEmail(mixed $json): ?string
    {
        if (!is_array($json) || !array_key_exists('communication_email', $json)) {
            throw new InvalidArgumentException('Communication email is required', 400);
        }

        $value = $json['communication_email'];

        if ($value === null) {
            return null;
        }

        if (!is_string($value)) {
            throw new InvalidArgumentException('Invalid communication email', 400);
        }

        $value = trim($value);

        if ($value === '') {
            return null;
        }

        if (mb_strlen($value) > self::COMMUNICATION_EMAIL_MAX_LENGTH) {
            throw new InvalidArgumentException(
                'Communication email must be at most ' . self::COMMUNICATION_EMAIL_MAX_LENGTH . ' characters',
                400
            );
        }

        if (filter_var($value, FILTER_VALIDATE_EMAIL) === false || strpbrk($value, '"[/?#') !== false) {
            throw new InvalidArgumentException('Invalid communication email', 400);
        }

        return $value;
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
        $json = $this->request->body();

        $filters = [
            'key' => FILTER_SANITIZE_SPECIAL_CHARS,
            'value' => FILTER_SANITIZE_SPECIAL_CHARS,
        ];

        $options = [
            'key' => [
                'flags' => FILTER_NULL_ON_FAILURE
            ],
            'value' => [
                'flags' => FILTER_NULL_ON_FAILURE
            ],
        ];

        $json = json_decode($json ?? '', true);

        $filtered = [];
        foreach ((array)$json as $key => $value) {
            if (is_array($value)) {
                $filtered[$key] = filter_var($value, FILTER_UNSAFE_RAW, FILTER_REQUIRE_ARRAY);
            } else {
                $filtered[$key] = filter_var($value, $filters[$key], $options[$key]);
            }
        }

        if (!isset($filtered['key']) || !is_string($filtered['key'])) {
            throw new InvalidArgumentException('`key` required', 400);
        }

        if (!isset($filtered['value']) ||
            (!is_string($filtered['value']) && !is_array($filtered['value']))
        ) {
            throw new InvalidArgumentException('`value` required', 400);
        }

        $uid = $this->user->uid ?? throw new InvalidArgumentException('User not authenticated', 403);

        try {
            $userMetaDao = new MetadataDao($this->getDatabase());
            $metadata = $userMetaDao->set(
                $uid,
                $filtered['key'],
                $filtered['value']
            );

            $this->response->json($metadata);
        } catch (Exception $exception) {
            $this->response->code($exception->getCode() > 0 ? $exception->getCode() : 500);

            $this->response->json([
                'error' => $exception->getMessage()
            ]);
        }
    }
}
