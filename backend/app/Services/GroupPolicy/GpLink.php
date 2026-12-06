<?php

namespace App\Services\GroupPolicy;

/** One GPO link on a container. Order 1 is applied last on that container, so it wins over the other links there. */
final class GpLink
{
    public function __construct(
        public readonly string $gpoDn,
        public readonly ?string $guid,
        public readonly int $options,
        public readonly int $order,
    ) {
    }

    public function disabled(): bool
    {
        return ($this->options & GpoRules::LINK_DISABLED) !== 0;
    }

    public function enforced(): bool
    {
        return ($this->options & GpoRules::LINK_ENFORCED) !== 0;
    }

    public function withOptions(int $options): self
    {
        return new self($this->gpoDn, $this->guid, $options, $this->order);
    }
}
