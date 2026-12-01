<?php

declare(strict_types=1);

namespace Componenta\RateLimiter;

interface RateLimiterInterface
{
    public function consume(string $key, int $cost = 1): RateLimitResult;
}
