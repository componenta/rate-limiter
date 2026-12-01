<?php

declare(strict_types=1);

namespace Componenta\RateLimiter\Internal;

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
}
