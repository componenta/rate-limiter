<?php

declare(strict_types=1);

use Componenta\RateLimiter\Backend\InMemoryBackend;
use Componenta\RateLimiter\BucketKey;
use Componenta\RateLimiter\Internal\ExpiryIndex;
use Componenta\RateLimiter\Policy\{FixedWindowPolicy, GcraPolicy, SlidingWindowCounterPolicy, SlidingWindowLogPolicy, TokenBucketPolicy};
use Componenta\RateLimiter\{RateLimitBatch, RateLimitCharge};
use Componenta\RateLimiter\Tests\TestClock;

// Standalone, isolated memory regression check. An optional checkout path
// allows the same check to be run against another revision.
$root = $argv[1] ?? dirname(__DIR__);
require $root . '/tests/bootstrap.php';
require $root . '/tests/TestClock.php';

error_reporting(E_ALL);
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if ((error_reporting() & $severity) === 0) {
        return false;
    }
    throw new ErrorException($message, 0, $severity, $file, $line);
});

/**
 * Measure live PHP allocations, not allocator-reserved pages or process RSS.
 * Warm a separate instance first: warming the measured instance could hide
 * retained storage in the baseline. Use a relative tolerance, not exact bytes.
 * @param callable(): array{object, callable(): void, callable(): void} $fixture
 */
function checkRelease(string $name, callable $fixture): void
{
    [$owner, $fill, $drain] = $fixture();
    $fill();
    $drain();
    unset($owner, $fill, $drain);
    gc_collect_cycles();

    [$owner, $fill, $drain] = $fixture();
    $baseline = memory_get_usage(false);
    for ($cycle = 1; $cycle <= 2; ++$cycle) {
        $fill();
        $filled = memory_get_usage(false) - $baseline;
        $drain();
        gc_collect_cycles();
        $retained = memory_get_usage(false) - $baseline;
        // The fixed floor tolerates small runtime allocations; a more
        // memory-efficient representation must not fail merely for being small.
        if ($filled <= 0) {
            throw new RuntimeException($name . ': no measurable allocation during fill.');
        }
        $tolerance = max(128 * 1024, intdiv($filled, 12));
        if ($retained > $tolerance) {
            throw new RuntimeException(sprintf('%s cycle %d retained %d of %d bytes (limit %d).',
                $name, $cycle, $retained, $filled, $tolerance));
        }
        printf("%s cycle %d: allocated %d bytes, retained %d bytes (limit %d)\n",
            $name, $cycle, $filled, $retained, $tolerance);
    }
}

$size = 16_384;
checkRelease('expiry index', static function () use ($size): array {
    $index = new ExpiryIndex();
    return [$index, static function () use ($index, $size): void {
        for ($i = 0; $i < $size; ++$i) {
            $index->set('key-' . $i, $i);
        }
    }, static function () use ($index, $size): void {
        for ($i = 0; $i < $size; ++$i) {
            $key = $index->expiredKey($i);
            if ($key !== 'key-' . $i) {
                throw new RuntimeException('Unexpected expiry index order.');
            }
            $index->remove($key);
        }
        if ($index->expiredKey(PHP_INT_MAX) !== null) {
            throw new RuntimeException('Expiry index not empty.');
        }
    }];
});

foreach (['fixed', 'log', 'mixed', 'atomic'] as $mode) {
    checkRelease($mode . ' backend', static function () use ($size, $mode): array {
        $clock = new TestClock();
        $backend = new InMemoryBackend($clock, $size, 1, $size);
        // All policies fully recover after ten milliseconds at these aligned
        // timestamps, including the two-window counter.
        $policies = [
            new FixedWindowPolicy(1, 10),
            new SlidingWindowLogPolicy(1, 10),
            new TokenBucketPolicy(1, 1, 10),
            new SlidingWindowCounterPolicy(1, 5),
            new GcraPolicy(1, 1, 10),
        ];
        return [$backend, static function () use ($backend, $policies, $size, $mode): void {
            if ($mode === 'atomic') {
                for ($offset = 0; $offset < $size; $offset += 128) {
                    $charges = [];
                    for ($i = $offset; $i < min($size, $offset + 128); ++$i) {
                        $charges[] = new RateLimitCharge(BucketKey::from('memory-check', (string) $i), $policies[$i % count($policies)]);
                    }
                    $result = $backend->consumeMany(new RateLimitBatch(...$charges));
                    if (!$result->accepted || count($result->snapshots) !== count($charges)) {
                        throw new RuntimeException('Unexpected atomic fill decision.');
                    }
                    foreach ($result->snapshots as $snapshot) {
                        if ($snapshot->remaining !== 0 || $snapshot->resetAfterMilliseconds !== 10) {
                            throw new RuntimeException('Unexpected atomic fill quota.');
                        }
                    }
                }
                return;
            }
            for ($i = 0; $i < $size; ++$i) {
                $policy = match ($mode) {
                    'fixed' => $policies[0],
                    'log' => $policies[1],
                    default => $policies[$i % count($policies)],
                };
                if (!$backend->consume(BucketKey::from('memory-check', (string) $i), $policy, 1)->accepted) {
                    throw new RuntimeException('Unexpected fill denial.');
                }
            }
        }, static function () use ($backend, $clock, $size, $policies): void {
            $clock->ms += 10;
            $removed = 0;
            while (($batch = $backend->pruneExpired(128)) > 0) {
                $removed += $batch;
                if ($removed > $size) {
                    throw new RuntimeException('Cleanup reported more removals than retained buckets.');
                }
            }
            if ($removed !== $size || $backend->inspect(BucketKey::from('memory-check', '0'), $policies[0])->remaining !== 1) {
                throw new RuntimeException('Unexpected quota after full cleanup.');
            }
        }];
    });
}
