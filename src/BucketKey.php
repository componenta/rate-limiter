<?php

declare(strict_types=1);

namespace Componenta\RateLimiter;

use Componenta\RateLimiter\Internal\Limits;
use InvalidArgumentException;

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

    /** @return array{digest: string} */
    public function __serialize(): array
    {
        return [
            'digest' => $this->digest,
        ];
    }

    /** @param array<array-key, mixed> $data */
    public function __unserialize(array $data): void
    {
        if (count($data) !== 1
            || !is_string($data['digest'] ?? null)
            || preg_match('/\A[0-9a-f]{64}\z/', $data['digest']) !== 1) {
            throw new InvalidArgumentException('Invalid serialized bucket key.');
        }
        $this->__construct($data['digest']);
    }
}
