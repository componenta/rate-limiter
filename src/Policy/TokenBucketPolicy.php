<?php

declare(strict_types=1);

namespace Componenta\RateLimiter\Policy;

use Componenta\RateLimiter\Internal\Limits;
use InvalidArgumentException;

final readonly class TokenBucketPolicy
{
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
    }
}
