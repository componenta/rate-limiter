<?php

declare(strict_types=1);

namespace Componenta\RateLimiter;

use InvalidArgumentException;

/**
 * Snapshots are ordered like the requested charges. On denial all represent
 * unchanged effective quota; on acceptance all represent committed debits.
 */
final readonly class CompositeRateLimitResult
{
    /** @var non-empty-list<RateLimitSnapshot> */
    public array $snapshots;

    /** @param array<array-key, mixed> $snapshots */
    public function __construct(
        public bool $accepted,
        array $snapshots,
        public int $retryAfterMilliseconds,
    ) {
        if (!array_is_list($snapshots)) {
            throw new InvalidArgumentException('Composite snapshots must be an ordered list.');
        }
        $validated = [];
        $maximumReset = 0;
        foreach ($snapshots as $snapshot) {
            if (!$snapshot instanceof RateLimitSnapshot || ($accepted && $snapshot->remaining === $snapshot->limit)) {
                throw new InvalidArgumentException('Invalid composite snapshot.');
            }
            $maximumReset = max($maximumReset, $snapshot->resetAfterMilliseconds);
            $validated[] = $snapshot;
        }
        if ($validated === [] || ($accepted
            ? $retryAfterMilliseconds !== 0
            : ($retryAfterMilliseconds < 1 || $retryAfterMilliseconds > $maximumReset))) {
            throw new InvalidArgumentException('Invalid composite rate limit decision.');
        }
        $this->snapshots = $validated;
    }

    /** @return array{accepted: bool, snapshots: non-empty-list<RateLimitSnapshot>, retryAfterMilliseconds: int} */
    public function __serialize(): array
    {
        return ['accepted' => $this->accepted, 'snapshots' => $this->snapshots, 'retryAfterMilliseconds' => $this->retryAfterMilliseconds];
    }

    /** @param array<array-key, mixed> $data */
    public function __unserialize(array $data): void
    {
        if (count($data) !== 3 || !is_bool($data['accepted'] ?? null)
            || !is_array($data['snapshots'] ?? null) || !is_int($data['retryAfterMilliseconds'] ?? null)) {
            throw new InvalidArgumentException('Invalid serialized composite rate limit decision.');
        }
        $this->__construct($data['accepted'], $data['snapshots'], $data['retryAfterMilliseconds']);
    }
}
