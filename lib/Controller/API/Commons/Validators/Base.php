<?php

namespace Controller\API\Commons\Validators;

use Closure;
use Controller\Abstracts\JaguaController;
use Exception;
use Matecat\Jagua\Request;
use Throwable;

abstract class Base
{

    /**
     * @var Request
     */
    protected Request $request;

    protected JaguaController $controller;

    /**
     * @var Closure[]
     */
    protected array $_validationCallbacks = [];

    /**
     * @var Closure|null
     */
    private ?Closure $_failureCallback = null;

    /**
     * @var mixed[]
     */
    protected array $args = [];

    public function __construct(JaguaController $jaguaController, mixed ...$args)
    {
        $this->request = $jaguaController->getRequest();
        $this->controller = $jaguaController;
        $this->args = $args;
    }

    /**
     * @return void
     * @throws Exception
     */
    protected abstract function _validate(): void;

    /**
     * @throws Throwable
     */
    public function validate(): void
    {
        try {
            $this->_validate();
            $this->_executeCallbacks();
        } catch (Throwable $exception) {
            if (!empty($this->_failureCallback)) {
                ($this->_failureCallback)($exception); // PHP7 closure call syntax: support operations on arbitrary (...) expressions
            } else {
                throw $exception;
            }
        }
    }

    /**
     * @param callable|null $callable
     */
    public function onSuccess(callable $callable = null): Base
    {
        if (is_callable($callable)) {
            $this->_validationCallbacks[] = $callable(...);
        } else {
            trigger_error("Invalid callback provided", E_USER_WARNING);
        }

        return $this;
    }

    public function onFailure(callable $callable = null): Base
    {
        if (is_callable($callable)) {
            $this->_failureCallback = Closure::fromCallable($callable);
        } else {
            trigger_error("Invalid callback provided", E_USER_WARNING);
        }

        return $this;
    }

    /**
     * Execute Callbacks in pipeline
     * @throws Exception
     */
    protected function _executeCallbacks(): void
    {
        foreach ($this->_validationCallbacks as $callable) {
            $callable();
        }
    }

    /**
     * @return Request
     */
    public
    function getRequest(): Request
    {
        return $this->request;
    }

}
