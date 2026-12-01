<?php

declare(strict_types=1);

use Componenta\RateLimiter\Backend\InMemoryBackend;
use Componenta\RateLimiter\Exception\BackendCapacityException;
use Componenta\RateLimiter\Policy\{FixedWindowPolicy, SlidingWindowLogPolicy};
use Componenta\RateLimiter\RateLimiter;
use Componenta\RateLimiter\Tests\TestClock;

// Standalone comparison; pass a checkout path to benchmark another revision.
$root = $argv[1] ?? dirname(__DIR__);
require $root . '/tests/bootstrap.php';
require $root . '/tests/TestClock.php';

$size = 30_000;
$iterations = 1_000;
$pressure = [];
$merge = [];
for ($run = 0; $run < 5; ++$run) {
    $clock = new TestClock();
    $backend = new InMemoryBackend($clock, $size, 1);
    $limiter = new RateLimiter('fixed', new FixedWindowPolicy(1, 100_000), $backend);
    for ($i = 0; $i < $size; ++$i) {
        $limiter->consume((string) $i);
    }
    $denied = 0;
    $start = hrtime(true);
    for ($i = 0; $i < $iterations; ++$i) {
        try {
            $limiter->consume('missing' . $i);
        } catch (BackendCapacityException) {
            ++$denied;
        }
    }
    $pressure[] = (hrtime(true) - $start) / 1e6;
    if ($denied !== $iterations) {
        throw new RuntimeException('Unexpected acceptance under capacity pressure.');
    }

    $clock = new TestClock();
    $backend = new InMemoryBackend($clock, 1, 100_000);
    $limiter = new RateLimiter('log', new SlidingWindowLogPolicy(100_000, 100_000), $backend);
    for ($i = 0; $i < $size; ++$i) {
        ++$clock->ms;
        $limiter->consume('subject');
    }
    $start = hrtime(true);
    for ($i = 0; $i < $iterations; ++$i) {
        if (!$limiter->consume('subject')->accepted) {
            throw new RuntimeException('Unexpected denial during coalescing.');
        }
    }
    $merge[] = (hrtime(true) - $start) / 1e6;
    if ($limiter->inspect('subject')->remaining !== 100_000 - $size - $iterations) {
        throw new RuntimeException('Unexpected rolling-window balance.');
    }
}

foreach (['Full-store denials' => $pressure, 'Same-millisecond log appends' => $merge] as $label => $samples) {
    sort($samples);
    printf("%s: median %.3f ms for %d operations (min %.3f, max %.3f; n=%d)\n", $label, $samples[2], $iterations, $samples[0], $samples[4], count($samples));
}
