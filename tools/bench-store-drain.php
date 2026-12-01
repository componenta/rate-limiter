<?php

declare(strict_types=1);

use Componenta\RateLimiter\Backend\InMemoryBackend;
use Componenta\RateLimiter\BucketKey;
use Componenta\RateLimiter\Policy\{FixedWindowPolicy, SlidingWindowLogPolicy, TokenBucketPolicy};
use Componenta\RateLimiter\Tests\TestClock;

// Pass a checkout path as the first argument to compare revisions.
$root = $argv[1] ?? dirname(__DIR__);
require $root . '/tests/bootstrap.php';
require $root . '/tests/TestClock.php';

$policies = [new FixedWindowPolicy(1, 10), new SlidingWindowLogPolicy(1, 10), new TokenBucketPolicy(1, 1, 10)];
foreach (['fixed', 'log', 'mixed'] as $mode) {
    $clock = new TestClock();
    $size = 100_000;
    $backend = new InMemoryBackend($clock, $size, 1, $size);
    // Load classes and warm the operation paths before measuring retained bytes.
    foreach ($policies as $i => $policy) {
        $backend->consume(BucketKey::from('warmup', (string) $i), $policy, 1);
    }
    $clock->ms = 10;
    if ($backend->pruneExpired(3) !== 3) {
        throw new RuntimeException('Unexpected warmup cleanup.');
    }
    $baseline = memory_get_usage();
    for ($cycle = 0; $cycle < 2; ++$cycle) {
        for ($i = 0; $i < $size; ++$i) {
            $policy = match ($mode) {
                'fixed' => $policies[0],
                'log' => $policies[1],
                default => $policies[$i % 3],
            };
            if (!$backend->consume(BucketKey::from('drain', (string) $i), $policy, 1)->accepted) {
                throw new RuntimeException('Unexpected fill denial.');
            }
        }
        $filled = memory_get_usage() - $baseline;
        $clock->ms += 10;
        $removed = 0;
        while (($batch = $backend->pruneExpired(128)) > 0) {
            $removed += $batch;
        }
        if ($removed !== $size) {
            throw new RuntimeException('Unexpected cleanup count.');
        }
        $drained = memory_get_usage() - $baseline;
        printf("%s cycle %d: filled %.3f MiB, drained %.3f MiB\n", $mode, $cycle + 1, $filled / 1048576, $drained / 1048576);
    }
    unset($backend, $clock);
}
