<?php

declare(strict_types=1);

namespace Componenta\RateLimiter;

use Componenta\RateLimiter\Internal\Limits;
use InvalidArgumentException;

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
}
