<?php

declare(strict_types=1);

use Componenta\RateLimiter\Backend\InMemoryBackend;
use Componenta\RateLimiter\Policy\SlidingWindowLogPolicy;
use Componenta\RateLimiter\RateLimiter;
use Componenta\RateLimiter\Tests\TestClock;

$root = $argv[1] ?? dirname(__DIR__);
require $root . '/tests/bootstrap.php';
require $root . '/tests/TestClock.php';

$size = 30_000;
$iterations = 1_000;
$samples = [];
for ($run = 0; $run < 5; ++$run) {
    $clock = new TestClock();
    $limiter = new RateLimiter('log', new SlidingWindowLogPolicy($size, 100_000), new InMemoryBackend($clock, 1, $size));
    for ($i = 0; $i < $size; ++$i) {
        $clock->ms = $i;
        if (!$limiter->consume('key')->accepted) {
            throw new RuntimeException('Setup unexpectedly denied.');
        }
    }
    $start = hrtime(true);
    for ($i = 0; $i < $iterations; ++$i) {
        $cost = $size - $i;
        $r = $limiter->consume('key', $cost);
        if ($r->accepted || $r->retryAfterMilliseconds !== 100_000 - $i || $r->snapshot->remaining !== 0) {
            throw new RuntimeException('Unexpected weighted denial.');
        }
    }
    $samples[] = (hrtime(true) - $start) / 1e6;
}
sort($samples);
printf("Weighted log denials: median %.3f ms for %d operations (min %.3f, max %.3f; n=%d)\n", $samples[2], $iterations, $samples[0], $samples[4], count($samples));
