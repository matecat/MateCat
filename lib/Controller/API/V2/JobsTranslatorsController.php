<?php
/**
 * Created by PhpStorm.
 * @author domenico domenico@translated.net / ostico@gmail.com
 * Date: 12/04/17
 * Time: 19.29
 *
 */

namespace Controller\API\V2;


use Controller\Abstracts\JaguaController;
use Controller\API\Commons\Exceptions\ConflictError;
use Controller\API\Commons\JobRestructureLock;
use Controller\API\Commons\Exceptions\NotFoundException;
use Controller\API\Commons\Validators\JobPasswordValidator;
use Controller\API\Commons\Validators\LoginValidator;
use Exception;
use InvalidArgumentException;
use Model\Exceptions\NotFoundException as ModelNotFoundException;
use Model\Jobs\JobStruct;
use Model\Users\UserDao;
use Model\Outsource\ConfirmationDao;
use Model\Translators\JobsTranslatorsDao;
use Model\Translators\JobsTranslatorsStruct;
use Model\Translators\TranslatorsModel;
use ReflectionException;
use TypeError;
use View\API\V2\Json\JobTranslator;

class JobsTranslatorsController extends JaguaController
{

    /**
     * @var JobStruct
     * @see JobsTranslatorsController::registerValidators method
     */
    protected JobStruct $jStruct;

    /**
     * @throws NotFoundException
     * @throws ConflictError when a split, a merge or a password change holds the job
     * @throws Exception
     * @throws TypeError
     */
    public function add(): void
    {
        $this->params = filter_var_array($this->params, [
            'email' => ['filter' => FILTER_SANITIZE_EMAIL],
            'delivery_date' => ['filter' => FILTER_SANITIZE_NUMBER_INT],
            'timezone' => ['filter' => FILTER_SANITIZE_NUMBER_FLOAT, 'flags' => FILTER_FLAG_ALLOW_FRACTION],
            'id_job' => ['filter' => FILTER_SANITIZE_NUMBER_INT],
            'password' => [
                'filter' => FILTER_SANITIZE_SPECIAL_CHARS,
                'flags' => FILTER_FLAG_STRIP_LOW | FILTER_FLAG_STRIP_HIGH | FILTER_FLAG_STRIP_BACKTICK
            ]
        ]);

        if (empty($this->params['email'])) {
            throw new InvalidArgumentException("Wrong parameter :email ", 400);
        }

        if ($this->jStruct->isDeleted()) {
            throw new NotFoundException('No job found.');
        }

        $TranslatorsModel = $this->makeTranslatorsModel($this->jStruct);
        $TranslatorsModel
            ->setUserInvite($this->user)
            ->setDeliveryDate((string)($this->params['delivery_date'] ?? ''))
            ->setJobOwnerTimezone((float)$this->params['timezone'])
            ->setEmail($this->params['email']);

        // update() rotates the chunk password when the translator changes, so it runs serialized
        // with the split, merge and password change of the same job.
        $tStruct = $this->restructureLock()->run(
            (int)$this->jStruct->id,
            fn(): JobsTranslatorsStruct => $TranslatorsModel->update()
        );
        $this->response->json(
            [
                'job' => [
                    'id' => $this->jStruct->id,
                    'password' => $this->jStruct->password,
                    'translator' => (new JobTranslator($tStruct, new UserDao($this->getDatabase())))->renderItem()
                ]
            ]
        );
    }

    /**
     * Seam: build the TranslatorsModel used by add(). Overridable in tests to
     * avoid the real invite email dispatched by TranslatorsModel::update().
     *
     * @throws Exception
     * @throws TypeError
     */
    protected function makeTranslatorsModel(JobStruct $chunk): TranslatorsModel
    {
        return new TranslatorsModel($chunk, $this->getDatabase());
    }

    /**
     * Seam: the per-job lock add() takes. Overridable in tests to keep them off Redis.
     *
     * @throws Exception when the Redis connection cannot be configured
     */
    protected function restructureLock(): JobRestructureLock
    {
        return JobRestructureLock::forDefaultConnection();
    }

    /**
     * @throws ReflectionException
     * @throws ModelNotFoundException
     * @throws NotFoundException
     * @throws Exception
     * @throws TypeError
     */
    public function get(): void
    {
        $this->params = filter_var_array($this->params, [
            'id_job' => ['filter' => FILTER_SANITIZE_NUMBER_INT],
            'password' => [
                'filter' => FILTER_SANITIZE_SPECIAL_CHARS,
                'flags' => FILTER_FLAG_STRIP_LOW | FILTER_FLAG_STRIP_HIGH | FILTER_FLAG_STRIP_BACKTICK
            ]
        ]);

        $confDao = new ConfirmationDao($this->getDatabase());
        $confirmationStruct = $confDao->setCacheTTL(60 * 60)->getConfirmation($this->jStruct);

        if (!empty($confirmationStruct)) {
            throw new InvalidArgumentException("The job is outsourced.", 400);
        }

        if ($this->jStruct->isDeleted()) {
            throw new NotFoundException('No job found.');
        }

        //do not show outsourced translators
        $outsourceInfo = $this->jStruct->getOutsource(new ConfirmationDao($this->getDatabase()));
        $tStruct = $this->jStruct->getTranslator(new JobsTranslatorsDao($this->getDatabase()));
        $translator = null;
        if (empty($outsourceInfo)) {
            $translator = (!empty($tStruct) ? (new JobTranslator($tStruct, new UserDao($this->getDatabase())))->renderItem() : null);
        }
        $this->response->json(
            [
                'job' => [
                    'id' => $this->jStruct->id,
                    'password' => $this->jStruct->password,
                    'translator' => $translator
                ]
            ]
        );
    }

    protected function registerValidators(): void
    {
        $this->appendValidator(new LoginValidator($this));
        $validator = new JobPasswordValidator($this);
        $validator->onSuccess(function () use ($validator): void {
            $this->jStruct = $validator->getJob();
        });

        $this->appendValidator($validator);
    }

}