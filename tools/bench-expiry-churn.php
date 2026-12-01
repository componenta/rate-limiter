<?php

declare(strict_types=1);

use Componenta\RateLimiter\Backend\InMemoryBackend;
use Componenta\RateLimiter\Policy\FixedWindowPolicy;
use Componenta\RateLimiter\RateLimiter;
use Componenta\RateLimiter\Tests\TestClock;

// Pass a checkout path to benchmark another revision with the same workload.
$root = $argv[1] ?? dirname(__DIR__);
require $root . '/tests/bootstrap.php';
require $root . '/tests/TestClock.php';

$size = 30_000;
$iterations = 1_000;
$fill = $churn = $memory = [];
for ($run = 0; $run < 5; ++$run) {
    $clock = new TestClock();
    $backend = new InMemoryBackend($clock, $size, 1);
    $limiter = new RateLimiter('churn', new FixedWindowPolicy(1, $size), $backend);
    $start = hrtime(true);
    for ($i = 0; $i < $size; ++$i) {
        $clock->ms = $i;
        if (!$limiter->consume((string) $i)->accepted) {
            throw new RuntimeException('Unexpected denial during fill.');
        }
    }
    $fill[] = (hrtime(true) - $start) / 1e6;
    $start = hrtime(true);
    for ($i = $size; $i < $size + $iterations; ++$i) {
        $clock->ms = $i;
        if (!$limiter->consume((string) $i)->accepted) {
            throw new RuntimeException('Unexpected denial during replacement.');
        }
    }
    $churn[] = (hrtime(true) - $start) / 1e6;
    $memory[] = memory_get_usage() / 1048576;
    if ($limiter->inspect((string) ($size + $iterations - 1))->remaining !== 0
        || $limiter->inspect((string) ($iterations - 1))->remaining !== 1) {
        throw new RuntimeException('Unexpected retained quota.');
    }
    unset($limiter, $backend, $clock);
}
foreach (['Fill (ms)' => $fill, 'Replacement (ms)' => $churn, 'Retained process memory (MiB)' => $memory] as $label => $samples) {
    sort($samples);
    printf("%s: median %.3f (min %.3f, max %.3f; n=%d)\n", $label, $samples[2], $samples[0], $samples[4], count($samples));
}
