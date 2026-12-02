<?php

declare(strict_types=1);

use Componenta\RateLimiter\Backend\InMemoryBackend;
use Componenta\RateLimiter\Policy\{FixedWindowPolicy, GcraPolicy, SlidingWindowCounterPolicy, SlidingWindowLogPolicy, TokenBucketPolicy};
use Componenta\RateLimiter\{CompositeRateLimiter, RateLimitCharge};
use Componenta\RateLimiter\Tests\TestClock;

/**
 * Each worker loads one checkout in a fresh PHP process. The controller
 * alternates revisions on the same host, then compares per-case medians.
 * Fixture construction and final quota verification are outside timing.
 */
if (($argv[1] ?? null) === '--worker') {
    $root = $argv[2] ?? throw new InvalidArgumentException('Missing checkout path.');
    require $root . '/tests/bootstrap.php';
    require $root . '/tests/TestClock.php';

    $times = [];
    foreach ([8, 32, 128] as $size) {
        foreach (['accepted' => -1, 'first' => 0, 'middle' => intdiv($size, 2), 'last' => $size - 1] as $mode => $denyAt) {
            $clock = new TestClock();
            $backend = new InMemoryBackend($clock, $size, 1000, 100_000, $size);
            $limiter = new CompositeRateLimiter($backend);
            $policies = [
                new FixedWindowPolicy(20_000, 1_000_000),
                new SlidingWindowLogPolicy(1000, 1000),
                new SlidingWindowCounterPolicy(20_000, 1_000_000),
                new TokenBucketPolicy(20_000, 1, 1000),
                new GcraPolicy(20_000, 1, 1000),
            ];
            $charges = [];
            for ($i = 0; $i < $size; ++$i) {
                $policy = $i === $denyAt ? new FixedWindowPolicy(1, 1_000_000) : $policies[$i % 5];
                $charge = RateLimitCharge::from('batch-bench', (string) $i, $policy);
                $charges[] = $charge;
                if ($i === $denyAt && !$backend->consume($charge->key, $policy, 1)->accepted) {
                    throw new RuntimeException('Unexpected seed denial.');
                }
            }

            // Keep the same millisecond so all eligible journals coalesce
            // and continuous policies do not refill during the measurement.
            $iterations = 800;
            $warmup = 100;
            for ($i = -$warmup; $i < $iterations; ++$i) {
                if ($i === 0) {
                    $start = hrtime(true);
                }
                $result = $limiter->consume(...$charges);
                if ($result->accepted !== ($denyAt < 0) || count($result->snapshots) !== $size
                    || $result->retryAfterMilliseconds !== ($denyAt < 0 ? 0 : 1_000_000)) {
                    throw new RuntimeException('Benchmark left its expected decision path.');
                }
            }
            $times[$size . '-' . $mode] = (hrtime(true) - $start) / $iterations / 1000;

            foreach ($charges as $i => $charge) {
                $expected = $i === $denyAt ? 0 : $charge->policy->capacity - ($denyAt < 0 ? $iterations + $warmup : 0);
                if ($backend->inspect($charge->key, $charge->policy)->remaining !== $expected
                    || $result->snapshots[$i]->remaining !== $expected) {
                    throw new RuntimeException('Unexpected final quota or snapshot.');
                }
            }
        }
    }
    echo json_encode($times, JSON_THROW_ON_ERROR), PHP_EOL;
    exit(0);
}

$baseline = $argv[1] ?? throw new InvalidArgumentException('Pass the baseline checkout path.');
$current = $argv[2] ?? dirname(__DIR__);
$times = ['baseline' => [], 'current' => []];
$roots = ['baseline' => $baseline, 'current' => $current];
for ($round = 0; $round < 5; ++$round) {
    $order = $round % 2 === 0 ? ['baseline', 'current'] : ['current', 'baseline'];
    foreach ($order as $revision) {
        $command = [PHP_BINARY, __FILE__, '--worker', $roots[$revision]];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => STDERR], $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('Cannot start benchmark worker.');
        }
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        if (proc_close($process) !== 0 || $output === false) {
            throw new RuntimeException('Benchmark worker failed.');
        }
        $samples = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        foreach ($samples as $case => $sample) {
            $times[$revision][$case][] = $sample;
        }
    }
}

echo "Paired composite comparison (median of 5 fresh workers; microseconds/operation)\n";
foreach ($times['baseline'] as $case => $before) {
    $after = $times['current'][$case];
    sort($before, SORT_NUMERIC);
    sort($after, SORT_NUMERIC);
    printf("%-13s baseline %9.3f us  current %9.3f us  speedup %.3fx\n", $case, $before[2], $after[2], $before[2] / $after[2]);
}
