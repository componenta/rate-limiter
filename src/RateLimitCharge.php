<?php

declare(strict_types=1);

namespace Componenta\RateLimiter;

use Componenta\RateLimiter\Internal\Limits;
use Componenta\RateLimiter\Policy\{FixedWindowPolicy, GcraPolicy, SlidingWindowCounterPolicy, SlidingWindowLogPolicy, TokenBucketPolicy};
use InvalidArgumentException;

/** One weighted charge against a specific bucket and policy. */
final readonly class RateLimitCharge
{
    public function __construct(
        public BucketKey $key,
        public FixedWindowPolicy|SlidingWindowCounterPolicy|SlidingWindowLogPolicy|TokenBucketPolicy|GcraPolicy $policy,
        public int $cost = 1,
    ) {
        Limits::cost($cost, $policy->capacity);
    }

    public static function from(string $namespace, string $subject, FixedWindowPolicy|SlidingWindowCounterPolicy|SlidingWindowLogPolicy|TokenBucketPolicy|GcraPolicy $policy, int $cost = 1): self
    {
        return new self(BucketKey::from($namespace, $subject), $policy, $cost);
    }

    /** @return array{key: BucketKey, policy: FixedWindowPolicy|SlidingWindowCounterPolicy|SlidingWindowLogPolicy|TokenBucketPolicy|GcraPolicy, cost: int} */
    public function __serialize(): array
    {
        return ['key' => $this->key, 'policy' => $this->policy, 'cost' => $this->cost];
    }

    /** @param array<array-key, mixed> $data */
    public function __unserialize(array $data): void
    {
        $policy = $data['policy'] ?? null;
        if (count($data) !== 3 || !(($data['key'] ?? null) instanceof BucketKey)
            || !is_int($data['cost'] ?? null)
            || !($policy instanceof FixedWindowPolicy || $policy instanceof SlidingWindowCounterPolicy
                || $policy instanceof SlidingWindowLogPolicy || $policy instanceof TokenBucketPolicy || $policy instanceof GcraPolicy)) {
            throw new InvalidArgumentException('Invalid serialized rate limit charge.');
        }
        $this->__construct($data['key'], $policy, $data['cost']);
    }
}
