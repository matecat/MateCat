<?php

namespace Controller\API\V3;

use Controller\Abstracts\JaguaController;
use Controller\API\Commons\Validators\LoginValidator;
use DivisionByZeroError;
use Exception;
use InvalidArgumentException;
use Matecat\Jagua\Exceptions\LockedResponseException;
use Matecat\Jagua\Exceptions\ResponseAlreadySentException;
use Matecat\Jagua\Response;
use Model\LQA\QAModelTemplate\QAModelTemplateDao;
use RuntimeException;
use Swaggest\JsonSchema\InvalidValue;
use Throwable;
use TypeError;
use Utils\Registry\AppConfig;
use Utils\Validator\JSONSchema\Errors\JSONValidatorException;
use Utils\Validator\JSONSchema\Errors\JsonValidatorGenericException;
use Utils\Validator\JSONSchema\JSONValidator;
use Utils\Validator\JSONSchema\JSONValidatorObject;


class QAModelTemplateController extends JaguaController
{
    private ?QAModelTemplateDao $qaModelTemplateDao = null;

    private function getQaModelTemplateDao(): QAModelTemplateDao
    {
        return $this->qaModelTemplateDao ??= new QAModelTemplateDao($this->getDatabase());
    }

    protected function registerValidators(): void
    {
        $this->appendValidator(new LoginValidator($this));
    }

    /**
     * @param ?string $json
     *
     * @throws JSONValidatorException
     * @throws JsonValidatorGenericException
     * @throws Exception
     */
    private function validateJSON(?string $json): void
    {
        $validatorObject = new JSONValidatorObject($json);
        $validator = new JSONValidator('qa_model.json', true);
        $validator->validate($validatorObject);
    }

    /**
     * fetch all
     *
     * @return Response
     * @throws Exception
     * @throws TypeError
     * @throws DivisionByZeroError
     */
    public function index(): Response
    {
        try {
            $currentPage = max(1, (int)($this->request->param('page') ?? 1));
            $pagination = max(1, min(200, (int)($this->request->param('perPage') ?? 20)));

            $uid = $this->getUser()->uid ?? throw new TypeError('User not authenticated');

            return $this->response->json($this->getQaModelTemplateDao()->getAllPaginated($uid, "/api/v3/qa_model_template?page=", $currentPage, $pagination));
        } catch (Exception $exception) {
            $code = ($exception->getCode() > 0) ? $exception->getCode() : 500;
            $this->response->status()->setCode($code);

            return $this->response->json([
                'error' => $exception->getMessage()
            ]);
        }
    }

    /**
     * create new template
     *
     * @return Response
     * @throws LockedResponseException
     * @throws ResponseAlreadySentException
     * @throws TypeError
     * @throws Throwable
     */
    public function create(): Response
    {
        // try to create the template
        try {
            // accept only JSON
            if (!$this->isJsonRequest()) {
                throw new Exception('Method not allowed', 405);
            }

             $json = $this->request->body();

             $this->validateJSON($json);

             $uid = $this->getUser()->uid ?? throw new TypeError('User not authenticated');
             $model = $this->getQaModelTemplateDao()->createFromJSON($json ?? throw new RuntimeException('Missing request body'), $uid);

            $this->response->code(201);

            return $this->response->json($model);
        } catch (JSONValidatorException|JsonValidatorGenericException|InvalidValue $exception) {
            $this->response->code(400);

            if ($exception instanceof JSONValidatorException) {
                return $this->response->json(['error' => $exception->getFormattedError("qa_model_template")]);
            }

            return $this->response->json(['error' => $exception->getMessage()]);
        } catch (Exception $exception) {
            $errorCode = $exception->getCode() >= 400 ? $exception->getCode() : 500;
            $this->response->code($errorCode);

            return $this->response->json([
                'error' => $exception->getMessage()
            ]);
        }
    }

    /**
     * @return Response
     * @throws LockedResponseException
     * @throws ResponseAlreadySentException
     * @throws Throwable the delete runs inside a transaction scope, which aborts the transaction on
     *                   any throw and re-throws the original, whatever its type
     * @throws TypeError
     */
    public function delete(): Response
    {
        try {
            $id = (int)$this->request->param('id');
            $uid = $this->getUser()->uid ?? throw new TypeError('User not authenticated');

            $deleted = $this->getQaModelTemplateDao()->remove($id, $uid);

            if (empty($deleted)) {
                throw new Exception('Model not found', 404);
            }

            return $this->response->json([
                'id' => $id
            ]);
        } catch (Exception $exception) {
            $errorCode = $exception->getCode() >= 400 ? $exception->getCode() : 500;
            $this->response->code($errorCode);

            return $this->response->json([
                'error' => $exception->getMessage()
            ]);
        }
    }

    /**
     * edit model
     *
     * @return Response
     * @throws LockedResponseException
     * @throws ResponseAlreadySentException
     * @throws TypeError
     * @throws Throwable
     */
    public function edit(): Response
    {
        try {
            $id = (int)$this->request->param('id');
            $uid = $this->getUser()->uid ?? throw new TypeError('User not authenticated');

            $model = $this->getQaModelTemplateDao()->get([
                'id' => $id,
                'uid' => $uid
            ]);

            if (empty($model)) {
                throw new Exception('Model not found', 404);
            }

             $json = $this->request->body();

             $this->validateJSON($json);

             $model = $this->getQaModelTemplateDao()->editFromJSON($model, $json ?? throw new RuntimeException('Missing request body'));

            $this->response->code(200);

            return $this->response->json($model);
        } catch (JSONValidatorException|JsonValidatorGenericException|InvalidValue  $exception) {
            $errorCode = max($exception->getCode(), 400);
            $this->response->code($errorCode);

            if ($exception instanceof JSONValidatorException) {
                return $this->response->json(['error' => $exception->getFormattedError("qa_model_template")]);
            }

            return $this->response->json(['error' => $exception->getMessage()]);
        } catch (Exception $exception) {
            $errorCode = $exception->getCode() >= 400 ? $exception->getCode() : 500;
            $this->response->code($errorCode);

            return $this->response->json([
                'error' => $exception->getMessage()
            ]);
        }
    }

    /**
     * fetch single
     *
     * @return Response
     * @throws Exception
     * @throws TypeError
     */
    public function view(): Response
    {
        try {
            $id = (int)$this->request->param('id');
            $uid = $this->getUser()->uid ?? throw new TypeError('User not authenticated');

            $model = $this->getQaModelTemplateDao()->get([
                'id' => $id,
                'uid' => $uid
            ]);

            if (empty($model)) {
                throw new Exception('Model not found', 404);
            }

            $this->response->code(200);

            return $this->response->json($model);
        } catch (Exception $exception) {
            $errorCode = $exception->getCode() >= 400 ? $exception->getCode() : 500;
            $this->response->code($errorCode);

            return $this->response->json([
                'error' => $exception->getMessage()
            ]);
        }
    }

    /**
     * This is the QA Model JSON schema
     *
     * @return Response
     * @throws RuntimeException
     * @throws InvalidArgumentException
     */
    public function schema(): Response
    {
        return $this->response->json(json_decode($this->getQaModelSchema()));
    }

    /**
     * Validate a QA Model template
     *
     * @return Response
     * @throws LockedResponseException
     * @throws ResponseAlreadySentException
     * @throws InvalidArgumentException
     */
    public function validate(): Response
    {
        try {
            $json = $this->request->body();

            $validatorObject = new JSONValidatorObject($json);
            $validator = new JSONValidator($this->getQaModelSchema());
            $validator->validate($validatorObject);

            $errors = $validator->getExceptions();
            $code = ($validator->isValid()) ? 200 : 500;

            $this->response->code($code);

            $formattedErrors = [];

            foreach ($errors as $error) {
                $formattedErrors[] = ($error instanceof JSONValidatorException)
                    ? $error->getFormattedError("qa_model_template")
                    : $error->getMessage();
            }

            return $this->response->json([
                'errors' => $formattedErrors
            ]);
        } catch (Exception $exception) {
            $this->response->code(500);

            return $this->response->json([
                'error' => $exception->getMessage()
            ]);
        }
    }

    /**
     * @return string
     * @throws RuntimeException
     */
    private function getQaModelSchema(): string
    {
        $schema = file_get_contents(AppConfig::$ROOT . '/inc/validation/schema/qa_model.json');
        if ($schema === false) {
            throw new RuntimeException('Unable to read the QA model JSON schema');
        }

        return $schema;
    }

    /**
     * @throws Exception
     * @throws TypeError
     */
    public function default(): Response
    {
        $uid = $this->getUser()->uid ?? throw new TypeError('User not authenticated');

        $this->response->status()->setCode(200);

        return $this->response->json(
            $this->getQaModelTemplateDao()->getDefaultTemplate($uid)
        );
    }

}
