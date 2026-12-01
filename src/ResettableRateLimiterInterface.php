<?php

declare(strict_types=1);

namespace Componenta\RateLimiter;

interface ResettableRateLimiterInterface
{
    public function reset(string $key): void;
}
