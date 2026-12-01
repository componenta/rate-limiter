<?php

declare(strict_types=1);

namespace Componenta\RateLimiter\Policy;

use Componenta\RateLimiter\Internal\Limits;
use InvalidArgumentException;

final readonly class SlidingWindowCounterPolicy
{
    /** Canonical SHA-256 identity of the algorithm version and parameters. */
    public string $fingerprint;

    public function __construct(
        public int $capacity,
        public int $windowMilliseconds,
    ) {
        Limits::positive($capacity, 'capacity');
        Limits::positive($windowMilliseconds, 'windowMilliseconds');
        if ($windowMilliseconds > intdiv(Limits::MAX, 2)
            || $capacity > intdiv(Limits::MAX, $windowMilliseconds)) {
            throw new InvalidArgumentException('Scaled counter capacity or recovery horizon exceeds the supported range.');
        }
        $this->fingerprint = hash('sha256', "v1|sliding-window-counter|{$capacity}|{$windowMilliseconds}");
    }

    /** @return array{capacity: int, windowMilliseconds: int} */
    public function __serialize(): array
    {
        return [
            'capacity' => $this->capacity,
            'windowMilliseconds' => $this->windowMilliseconds,
        ];
    }

    /** @param array<array-key, mixed> $data */
    public function __unserialize(array $data): void
    {
        if (count($data) !== 2
            || !is_int($data['capacity'] ?? null)
            || !is_int($data['windowMilliseconds'] ?? null)) {
            throw new InvalidArgumentException('Invalid serialized policy parameters.');
        }
        $this->__construct($data['capacity'], $data['windowMilliseconds']);
    }
}
