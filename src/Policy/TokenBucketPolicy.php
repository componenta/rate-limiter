<?php

declare(strict_types=1);

namespace Componenta\RateLimiter\Policy;

use Componenta\RateLimiter\Internal\Limits;
use InvalidArgumentException;

final readonly class TokenBucketPolicy
{
    /** Canonical SHA-256 identity of the algorithm version and parameters. */
    public string $fingerprint;

    public function __construct(
        public int $capacity,
        public int $refillTokens,
        public int $refillPeriodMilliseconds,
    ) {
        Limits::positive($capacity, 'capacity');
        Limits::positive($refillTokens, 'refillTokens');
        Limits::positive($refillPeriodMilliseconds, 'refillPeriodMilliseconds');
        if ($capacity > intdiv(Limits::MAX, $refillPeriodMilliseconds)) {
            throw new InvalidArgumentException('Scaled token capacity exceeds the supported range.');
        }
        $this->fingerprint = hash('sha256', "v1|token-bucket|{$capacity}|{$refillTokens}|{$refillPeriodMilliseconds}");
    }

    /** @return array{capacity: int, refillTokens: int, refillPeriodMilliseconds: int} */
    public function __serialize(): array
    {
        return [
            'capacity' => $this->capacity,
            'refillTokens' => $this->refillTokens,
            'refillPeriodMilliseconds' => $this->refillPeriodMilliseconds,
        ];
    }

    /** @param array<array-key, mixed> $data */
    public function __unserialize(array $data): void
    {
        if (count($data) !== 3
            || !is_int($data['capacity'] ?? null)
            || !is_int($data['refillTokens'] ?? null)
            || !is_int($data['refillPeriodMilliseconds'] ?? null)) {
            throw new InvalidArgumentException('Invalid serialized policy parameters.');
        }
        $this->__construct($data['capacity'], $data['refillTokens'], $data['refillPeriodMilliseconds']);
    }
}
