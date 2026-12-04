<?php

namespace Utils\ActiveMQ;

/**
 * Who started a write that a queue worker finishes: the tab and the user, carried in the queue
 * message so the worker's live notification names them as a synchronous write would.
 */
final readonly class NotificationContext
{
    public function __construct(
        public ?string $clientId = null,
        public ?SocketActor $actor = null,
    ) {
    }

    /**
     * @return array{client_id: string|null, actor: array{uid: int, full_name: string}|null}
     */
    public function toArray(): array
    {
        return ['client_id' => $this->clientId, 'actor' => $this->actor?->toArray()];
    }

    /**
     * Reads what toArray() wrote, after a trip through the queue. A message enqueued before the
     * context existed has none, and is read as "unknown tab, unknown user".
     */
    public static function fromArray(mixed $data): self
    {
        $data = is_array($data) ? $data : [];

        $clientId = isset($data['client_id']) && is_string($data['client_id']) && $data['client_id'] !== '' ? $data['client_id'] : null;

        $actor = null;
        if (isset($data['actor']['uid']) && is_array($data['actor'])) {
            // ToArray() wrote an int and a string; the casts only narrow mixed.
            // @infection-ignore CastInt,CastString
            $actor = new SocketActor((int)$data['actor']['uid'], (string)($data['actor']['full_name'] ?? ''));
        }

        return new self($clientId, $actor);
    }
}
