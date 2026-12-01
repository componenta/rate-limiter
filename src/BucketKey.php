<?php

declare(strict_types=1);

namespace Componenta\RateLimiter;

use Componenta\RateLimiter\Internal\Limits;

final readonly class BucketKey
{
    private function __construct(public string $digest)
    {
    }

    public static function from(string $namespace, string $key): self
    {
        Limits::identifier($namespace, 'Namespace');
        Limits::identifier($key, 'Key');
        return new self(hash('sha256', "componenta/rl-key/v1\0" . pack('N', strlen($namespace)) . $namespace . pack('N', strlen($key)) . $key));
    }
}
