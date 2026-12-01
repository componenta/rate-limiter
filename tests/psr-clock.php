<?php

declare(strict_types=1);

namespace Psr\Clock;

// Standalone test fallback only; production uses psr/clock via Composer.
interface ClockInterface
{
    public function now(): \DateTimeImmutable;
}
