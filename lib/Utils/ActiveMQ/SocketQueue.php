<?php

namespace Utils\ActiveMQ;

use JsonException;
use Stomp\Exception\ConnectionException;
use Stomp\Transport\Message;
use Utils\Registry\AppConfig;

/**
 * Puts a message on the queue the node socket server reads. Notifications are live updates, not
 * records, so they are never persisted by the broker.
 */
final class SocketQueue
{
    /**
     * @param array<string, mixed> $message
     *
     * @throws ConnectionException
     * @throws JsonException
     */
    public static function publish(AMQHandler $handler, array $message): void
    {
        $handler->publishToNodeJsClients(
            AppConfig::$SOCKET_NOTIFICATIONS_QUEUE_NAME,
            new Message(json_encode($message, JSON_THROW_ON_ERROR), ['persistent' => 'false'])
        );
    }
}
