<?php

declare(strict_types=1);

namespace Componenta\RateLimiter\Internal;

use Componenta\RateLimiter\Exception\InvalidStoredStateException;

/** @internal */
final readonly class Record
{
    public function __construct(
        public string $fingerprint,
        public int $observedAt,
        public int $expiresAt,
        public int|WindowLog|WindowCounters $value,
    ) {
    }

    /** Validate stored time before any expiry decision or arithmetic. */
    public function assertTemporalBounds(int $now): void
    {
        if ($this->observedAt < 0 || $this->observedAt > $now
            || $this->expiresAt <= $this->observedAt || $this->expiresAt > Limits::MAX) {
            throw new InvalidStoredStateException('Invalid stored observation or expiry timestamp.');
        }
    }
}
