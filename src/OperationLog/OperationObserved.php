<?php

namespace Brume\OperationLog;

/** A host notification, never a request, model snapshot, raw operation ID, or exception. */
final readonly class OperationObserved
{
    public function __construct(
        public string $operationId,
        public string $event,
        public string $status,
        public ?string $profile,
        public string|int|null $actorId,
        public ?string $resource,
        public ?string $target,
        public int $count,
    ) {}

    public function rolledBack(): self
    {
        return new self($this->operationId, $this->event, 'rolled_back', $this->profile, $this->actorId, $this->resource, $this->target, $this->count);
    }
}
