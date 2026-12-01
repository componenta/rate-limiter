<?php

declare(strict_types=1);

use Componenta\RateLimiter\Backend\InMemoryBackend;
use Componenta\RateLimiter\Policy\{FixedWindowPolicy, SlidingWindowLogPolicy, TokenBucketPolicy};
use Componenta\RateLimiter\RateLimiter;
use Psr\Clock\ClockInterface;

require __DIR__ . '/../tests/bootstrap.php';

// A frozen instant isolates the repeat-call path; policy setup is outside the measurement.
$clock = new class implements ClockInterface {
    private DateTimeImmutable $instant;

    public function __construct()
    {
        $this->instant = new DateTimeImmutable('2026-01-01T00:00:00Z');
    }

    public function now(): DateTimeImmutable
    {
        return $this->instant;
    }
};

$operations = 100_000;
$measurements = [];
foreach ([
    'fixed' => new FixedWindowPolicy($operations + 1000, 1),
    'sliding' => new SlidingWindowLogPolicy($operations + 1000, 1),
    'token' => new TokenBucketPolicy($operations + 1000, 1, 1),
] as $name => $policy) {
    $limiter = new RateLimiter('bench', $policy, new InMemoryBackend($clock, 2, 1));
    for ($i = 0; $i < 1000; ++$i) {
        $limiter->consume('accepted');
    }
    $start = hrtime(true);
    for ($i = 0; $i < $operations; ++$i) {
        if (!$limiter->consume('accepted')->accepted) {
            throw new RuntimeException('Unexpected acceptance-path denial.');
        }
    }
    $measurements[$name . '-consume'] = (hrtime(true) - $start) / 1e6;
    $start = hrtime(true);
    for ($i = 0; $i < $operations; ++$i) {
        if ($limiter->inspect('accepted')->remaining !== 0) {
            throw new RuntimeException('Unexpected inspection result.');
        }
    }
    $measurements[$name . '-inspect'] = (hrtime(true) - $start) / 1e6;
    $start = hrtime(true);
    for ($i = 0; $i < $operations; ++$i) {
        if ($limiter->consume('accepted')->accepted) {
            throw new RuntimeException('Unexpected denial-path acceptance.');
        }
    }
    $measurements[$name . '-deny'] = (hrtime(true) - $start) / 1e6;
}
echo json_encode($measurements, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . PHP_EOL;
