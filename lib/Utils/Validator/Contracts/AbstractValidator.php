<?php

namespace Utils\Validator\Contracts;

use Exception;
use Throwable;

abstract class AbstractValidator
{

    /** @var Throwable[] */
    protected array $errors = [];

    /**
     * @throws Exception
     */
    abstract public function validate(ValidatorObjectInterface $object): ?ValidatorObjectInterface;

    /**
     * @return Throwable[]
     */
    public function getExceptions(): array
    {
        return $this->errors;
    }

    public function addException(Throwable $error): void
    {
        $this->errors[] = $error;
    }

    public function isValid(): bool
    {
        return empty($this->errors);
    }
}