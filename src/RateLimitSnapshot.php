<?php

declare(strict_types=1);

namespace Componenta\RateLimiter;

use Componenta\RateLimiter\Internal\Limits;
use InvalidArgumentException;

/**
 * Logical quota at the evaluation instant, independent of backend admission capacity.
 *
 * Remaining counts whole units allowed by the policy, not free storage slots.
 * Reset delay is time until full quota without further consumption.
 */
final readonly class RateLimitSnapshot
{
    public function __construct(
        public int $limit,
        public int $remaining,
        public int $resetAfterMilliseconds,
    ) {
        Limits::positive($limit, 'limit');
        if ($remaining < 0 || $remaining > $limit || $resetAfterMilliseconds < 0 || $resetAfterMilliseconds > Limits::MAX
            || (($remaining === $limit) !== ($resetAfterMilliseconds === 0))) {
            throw new InvalidArgumentException('Invalid quota snapshot.');
        }
    }

    /** @return array{limit: int, remaining: int, resetAfterMilliseconds: int} */
    public function __serialize(): array
    {
        return [
            'limit' => $this->limit,
            'remaining' => $this->remaining,
            'resetAfterMilliseconds' => $this->resetAfterMilliseconds,
        ];
    }

    /** @param array<array-key, mixed> $data */
    public function __unserialize(array $data): void
    {
        if (count($data) !== 3
            || !is_int($data['limit'] ?? null)
            || !is_int($data['remaining'] ?? null)
            || !is_int($data['resetAfterMilliseconds'] ?? null)) {
            throw new InvalidArgumentException('Invalid serialized quota snapshot.');
        }
        $this->__construct($data['limit'], $data['remaining'], $data['resetAfterMilliseconds']);
    }
}
