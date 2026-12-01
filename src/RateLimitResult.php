<?php

declare(strict_types=1);

namespace Componenta\RateLimiter;

use InvalidArgumentException;

/**
 * Committed consumption decision or normal quota denial.
 *
 * Retry delay describes policy availability, not a reservation or a promise
 * of backend capacity. Operational failures are reported through exceptions.
 */
final readonly class RateLimitResult
{
    public function __construct(
        public bool $accepted,
        public RateLimitSnapshot $snapshot,
        public int $retryAfterMilliseconds,
    ) {
        if ($accepted ? ($retryAfterMilliseconds !== 0 || $snapshot->remaining === $snapshot->limit) : ($retryAfterMilliseconds < 1 || $retryAfterMilliseconds > $snapshot->resetAfterMilliseconds)) {
            throw new InvalidArgumentException('Invalid retry delay for the decision.');
        }
    }

    /** @return array{accepted: bool, snapshot: RateLimitSnapshot, retryAfterMilliseconds: int} */
    public function __serialize(): array
    {
        return [
            'accepted' => $this->accepted,
            'snapshot' => $this->snapshot,
            'retryAfterMilliseconds' => $this->retryAfterMilliseconds,
        ];
    }

    /** @param array<array-key, mixed> $data */
    public function __unserialize(array $data): void
    {
        if (count($data) !== 3
            || !is_bool($data['accepted'] ?? null)
            || !(($data['snapshot'] ?? null) instanceof RateLimitSnapshot)
            || !is_int($data['retryAfterMilliseconds'] ?? null)) {
            throw new InvalidArgumentException('Invalid serialized quota decision.');
        }
        $this->__construct($data['accepted'], $data['snapshot'], $data['retryAfterMilliseconds']);
    }
}
