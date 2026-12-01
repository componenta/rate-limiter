<?php

declare(strict_types=1);

use Componenta\RateLimiter\Internal\WindowLog;

// Isolate queue maintenance from clock, key hashing and backend overhead.
// Pass a checkout path as the first argument to compare revisions.
$root = $argv[1] ?? dirname(__DIR__);
require $root . '/tests/bootstrap.php';

/** @param list<float> $samples */
function median(array $samples): float
{
    sort($samples, SORT_NUMERIC);
    return $samples[intdiv(count($samples), 2)];
}

foreach ([10_000, 100_000] as $size) {
    $steps = 3 * $size;
    $average = $maximum = $peak = $retained = [];
    for ($run = 0; $run < 5; ++$run) {
        $baseline = memory_get_usage();
        $log = new WindowLog();
        for ($i = 0; $i < $size; ++$i) {
            $log->append($i, 1);
        }
        memory_reset_peak_usage();
        $start = hrtime(true);
        $slowest = 0;
        for ($i = 0; $i < $steps; ++$i) {
            $before = hrtime(true);
            $log->expire($i);
            $log->append($size + $i, 1);
            $slowest = max($slowest, hrtime(true) - $before);
        }
        $average[] = (hrtime(true) - $start) / $steps / 1e3;
        $maximum[] = $slowest / 1e6;
        $peak[] = (memory_get_peak_usage() - $baseline) / 1048576;
        $retained[] = (memory_get_usage() - $baseline) / 1048576;
        if ($log->entryCount() !== $size || $log->used() !== $size
            || $log->firstTimestamp() !== $steps
            || $log->retryAfter($size, $size + $steps - 1, $size) !== $size) {
            throw new RuntimeException('Unexpected quota after steady-state log churn.');
        }
        unset($log);
    }
    printf(
        "%d active entries, %d expire/append pairs: mean latency %.3f us, slowest pair %.3f ms, peak %.2f MiB, retained %.2f MiB (median of 5 runs)\n",
        $size, $steps, median($average), median($maximum), median($peak), median($retained),
    );
}
