<?php

declare(strict_types=1);

namespace Componenta\RateLimiter\Internal;

/** @internal Counts for the observation's Unix-aligned window and its predecessor. */
final readonly class WindowCounters
{
    public function __construct(
        public int $previous,
        public int $current,
    ) {
    }
}
