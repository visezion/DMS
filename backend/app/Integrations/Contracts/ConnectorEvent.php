<?php

namespace App\Integrations\Contracts;

/**
 * A domain event as handed to a connector. Built from the outbox row; contains no secrets by construction.
 */
final class ConnectorEvent
{
    /**
     * @param  array<string,mixed>  $data
     */
    public function __construct(
        public readonly string $id,
        public readonly string $type,
        public readonly string $severity,
        public readonly string $title,
        public readonly string $body,
        public readonly array $data = [],
        public readonly ?string $occurredAt = null,
    ) {
    }

    /**
     * @return array<string,mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type,
            'severity' => $this->severity,
            'title' => $this->title,
            'body' => $this->body,
            'data' => $this->data,
            'occurred_at' => $this->occurredAt,
        ];
    }
}
