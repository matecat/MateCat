<?php

/**
 * Created by PhpStorm.
 * User: fregini
 * Date: 3/11/16
 * Time: 12:42 PM
 */

namespace Utils\ActiveMQ;

use DomainException;
use Exception;
use InvalidArgumentException;
use Stomp\Transport\Message;
use TypeError;
use Utils\Registry\AppConfig;
use Utils\TaskRunner\Commons\Context;
use Utils\TaskRunner\Commons\ContextList;
use Utils\TaskRunner\Commons\Params;
use Utils\TaskRunner\Commons\QueueElement;

class WorkerClient
{

    /**
     * How long a request the user is waiting for in the editor (matches, glossary reads) stays useful.
     * After that the user has moved to another segment, so the message is dropped instead of processed.
     * Keep it equal to CONTRIBUTION_PENDING_TIMEOUT_MS and GLOSSARY_PENDING_TIMEOUT_MS in the frontend,
     * which let the editor request a segment again. Only a request not started within the TTL is dropped:
     * one started just before can still answer after the editor has asked again.
     */
    public const int USER_REQUEST_TTL_SECONDS = 60;

    /** @var array<string, Context> */
    public static array $_QUEUES = [];
    /**
     * @var AMQHandler
     */
    public static AMQHandler $_HANDLER;


    /**
     * The handler is passed to have a more correct dependency injection
     *
     * @param AMQHandler|null $handler
     *
     * @throws Exception
     * @throws TypeError
     */
    public static function init(?AMQHandler $handler = null): void
    {
        if (AppConfig::$TASK_RUNNER_CONFIG) {
            $contextList = ContextList::get(AppConfig::$TASK_RUNNER_CONFIG['context_definitions']);
            self::$_QUEUES = $contextList->list;
            if (!is_null($handler)) {
                self::$_HANDLER = $handler;
            } else {
                self::$_HANDLER = new AMQHandler();
            }
        } else {
            throw new Exception('Missing task runner config');
        }
    }

    /**
     * WARNING this method should never be used in a daemon context
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $options
     * @throws DomainException
     * @throws InvalidArgumentException
     */
    public static function enqueue(string $queue, string $class_name, array $data, array $options = []): void
    {
        static::enqueueWithClient(self::$_HANDLER, $queue, $class_name, $data, $options);
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $options
     * @throws DomainException
     * @throws InvalidArgumentException
     */
    public static function enqueueWithClient(AMQHandler $handler, string $queue, string $class_name, array $data, array $options = []): void
    {
        if (!isset($options['persistent'])) {
            $options['persistent'] = $handler->persistent;
        }

        $element = new QueueElement();
        $element->params = new Params($data);
        $element->classLoad = $class_name;

        $queue_name = self::$_QUEUES[$queue]->queue_name;

        if (empty($queue_name)) {
            throw new InvalidArgumentException('Empty queue_name: ' . var_export(self::$_QUEUES, true) . "\n" . var_export($queue, true));
        }

        $handler->publishToQueues($queue_name, new Message(strval($element), $options));
        $handler->close();
    }

    /**
     * Enqueue a request that is useless after $ttlSeconds, such as one the user is waiting for in the editor.
     *
     * ActiveMQ discards the message once the time has passed, and the Executor drops one that
     * reaches a worker too late, so a stale request never reaches TM, MT or the database.
     * Example: a match request enqueued at 12:00:00 is dropped from 12:01:00 on.
     *
     * @param array<string, mixed> $data
     *
     * @throws DomainException
     * @throws InvalidArgumentException
     */
    public static function enqueueExpiring(string $queue, string $class_name, array $data, int $ttlSeconds = self::USER_REQUEST_TTL_SECONDS): void
    {
        // A message that expires when it is sent would be dropped without a trace
        if ($ttlSeconds <= 0) {
            throw new InvalidArgumentException("The TTL must be a positive number of seconds, $ttlSeconds given");
        }

        static::enqueue($queue, $class_name, $data, AMQHandler::expiringHeaders(AMQHandler::nowMs() + $ttlSeconds * 1000));
    }

}
