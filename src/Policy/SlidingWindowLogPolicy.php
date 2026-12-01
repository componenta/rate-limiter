<?php

declare(strict_types=1);

namespace Componenta\RateLimiter\Policy;

use Componenta\RateLimiter\Internal\Limits;

final readonly class SlidingWindowLogPolicy
{
    public function __construct(
        public int $capacity,
        public int $windowMilliseconds,
    ) {
        Limits::positive($capacity, 'capacity');
        Limits::positive($windowMilliseconds, 'windowMilliseconds');
    }
}
