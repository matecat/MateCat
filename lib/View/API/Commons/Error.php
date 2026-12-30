<?php
/**
 * Created by PhpStorm.
 * @author domenico domenico@translated.net / ostico@gmail.com
 * Date: 06/02/17
 * Time: 16.39
 *
 */

namespace View\API\Commons;


use JsonSerializable;
use Throwable;
use Utils\Registry\AppConfig;

class Error implements JsonSerializable
{

    private Throwable $data;

    /**
     * Error constructor.
     *
     * @param Throwable $exceptions
     */
    public function __construct(Throwable $exceptions)
    {
        $this->data = $exceptions;
    }

    /**
     * @return array<string, mixed>
     */
    public function render(bool $force_print_errors = false): array
    {
        $row = [
            "errors" => [],
            "data" => []
        ];

        $code = $this->data->getCode();
        $output = $this->data->getMessage();

        if (AppConfig::$PRINT_ERRORS || $force_print_errors) {
            $row['errors'][0]['file'] = $this->data->getFile();
            $row['errors'][0]['line'] = $this->data->getLine();
            $row['errors'][0]['trace'] = self::traceWithoutArgs($this->data);
            if ($this->data->getPrevious()) {
                $row['errors'][0]['caused_by']['message'] = $this->data->getPrevious()->getMessage();
                $row['errors'][0]['caused_by']['code'] = $this->data->getPrevious()->getCode();
                $row['errors'][0]['caused_by']['file'] = $this->data->getPrevious()->getFile();
                $row['errors'][0]['caused_by']['line'] = $this->data->getPrevious()->getLine();
                $row['errors'][0]['caused_by']['trace'] = self::traceWithoutArgs($this->data->getPrevious());
            }
        }

        $row['errors'][0]['code'] = $code;
        $row['errors'][0]['message'] = $output;

        return $row;
    }

    /**
     * The stack trace without the arguments of each call.
     *
     * With zend.exception_ignore_args off (php.ini-development), every frame carries the values passed to the
     * call, and those can be a password or an API key read from the route. The trace goes to the log and, with
     * PRINT_ERRORS on, to the client. Example: a frame
     * ['function' => 'validate', 'args' => ['s3cr3tpw']] becomes ['function' => 'validate'].
     *
     * @return list<array<string, mixed>>
     */
    private static function traceWithoutArgs(Throwable $exception): array
    {
        return array_map(
            static fn(array $frame): array => array_diff_key($frame, ['args' => true]),
            $exception->getTrace()
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->render();
    }


}