<?php

declare(strict_types=1);

namespace Componenta\RateLimiter\Policy;

use Componenta\RateLimiter\Internal\Limits;

final readonly class SlidingWindowLogPolicy
{
    /** Canonical SHA-256 identity of the algorithm version and parameters. */
    public string $fingerprint;

    public function __construct(
        public int $capacity,
        public int $windowMilliseconds,
    ) {
        Limits::positive($capacity, 'capacity');
        Limits::positive($windowMilliseconds, 'windowMilliseconds');
        $this->fingerprint = hash('sha256', "v1|sliding-window-log|{$capacity}|{$windowMilliseconds}");
    }
}
