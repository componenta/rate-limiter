<?php

declare(strict_types=1);

namespace Componenta\RateLimiter;

use InvalidArgumentException;

/** Ordered, non-empty batch of distinct bucket charges. */
final readonly class RateLimitBatch
{
    /** @var non-empty-list<RateLimitCharge> */
    public array $charges;

    public function __construct(RateLimitCharge $first, RateLimitCharge ...$rest)
    {
        $charges = [$first, ...array_values($rest)];
        $seen = [];
        foreach ($charges as $charge) {
            $digest = $charge->key->digest;
            if (isset($seen[$digest])) {
                throw new InvalidArgumentException('A batch must not charge the same bucket more than once.');
            }
            $seen[$digest] = true;
        }
        $this->charges = $charges;
    }

    /** @return array{charges: non-empty-list<RateLimitCharge>} */
    public function __serialize(): array
    {
        return ['charges' => $this->charges];
    }

    /** @param array<array-key, mixed> $data */
    public function __unserialize(array $data): void
    {
        $charges = $data['charges'] ?? null;
        if (count($data) !== 1 || !is_array($charges) || !array_is_list($charges)) {
            throw new InvalidArgumentException('Invalid serialized rate limit batch.');
        }
        $validated = [];
        foreach ($charges as $charge) {
            if (!$charge instanceof RateLimitCharge) {
                throw new InvalidArgumentException('Invalid serialized rate limit charge.');
            }
            $validated[] = $charge;
        }
        if ($validated === []) {
            throw new InvalidArgumentException('A rate limit batch cannot be empty.');
        }
        $first = array_shift($validated);
        $this->__construct($first, ...$validated);
    }
}
