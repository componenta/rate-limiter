<?php

declare(strict_types=1);

namespace Componenta\RateLimiter;

interface InspectableRateLimiterInterface
{
    public function inspect(string $key): RateLimitSnapshot;
}
