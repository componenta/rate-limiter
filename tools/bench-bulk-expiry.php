<?php

declare(strict_types=1);

use Componenta\RateLimiter\Backend\InMemoryBackend;
use Componenta\RateLimiter\Policy\SlidingWindowLogPolicy;
use Componenta\RateLimiter\RateLimiter;
use Componenta\RateLimiter\Tests\TestClock;

// Pass a checkout path to benchmark another revision with the same workload.
$root = $argv[1] ?? dirname(__DIR__);
require $root . '/tests/bootstrap.php';
require $root . '/tests/TestClock.php';

foreach ([1_000, 10_000, 50_000, 100_000] as $size) {
    $samples = [];
    for ($run = 0; $run < 7; ++$run) {
        $clock = new TestClock();
        $limiter = new RateLimiter('bulk', new SlidingWindowLogPolicy($size, $size), new InMemoryBackend($clock, 1, $size));
        for ($i = 0; $i < $size; ++$i) {
            $clock->ms = $i;
            if (!$limiter->consume('x')->accepted) {
                throw new RuntimeException('Unexpected denial during fill.');
            }
        }
        $clock->ms = $size + intdiv($size, 2) - 1;
        $start = hrtime(true);
        $snapshot = $limiter->inspect('x');
        $samples[] = (hrtime(true) - $start) / 1e6;
        if ($snapshot->remaining !== intdiv($size, 2)) {
            throw new RuntimeException('Unexpected quota after partial expiry.');
        }
        unset($limiter, $clock);
    }
    sort($samples);
    printf("%d entries, half expired: median %.3f ms (min %.3f, max %.3f; n=%d)\n", $size, $samples[3], $samples[0], $samples[6], count($samples));
}
