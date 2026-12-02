<?php

declare(strict_types=1);

use Componenta\RateLimiter\Backend\InMemoryBackend;
use Componenta\RateLimiter\BucketKey;
use Componenta\RateLimiter\Internal\ExpiryIndex;
use Componenta\RateLimiter\Policy\{FixedWindowPolicy, GcraPolicy, SlidingWindowCounterPolicy, SlidingWindowLogPolicy, TokenBucketPolicy};
use Componenta\RateLimiter\Tests\TestClock;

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

$size = 16_384;
$survivors = 128;

/** Check live PHP allocations, not allocator-reserved pages or RSS. */
function verifySparseMemory(string $name, int $full, int $sparse, int $compacted): void
{
    $limit = max(256 * 1024, intdiv($full, 8));
    if ($full <= 0 || $compacted > $limit) {
        throw new RuntimeException(sprintf('%s: retained %d of %d bytes (limit %d).', $name, $compacted, $full, $limit));
    }
    printf("%s: full %d bytes, before maintenance %d bytes, compacted %d bytes (limit %d)\n",
        $name, $full, $sparse, $compacted, $limit);
}

// Warm the exact class before measuring its storage.
$index = new ExpiryIndex();
$index->set('warmup', 0);
$index->remove('warmup');
$index->compactIfSparse();
unset($index);
$index = new ExpiryIndex();
$baseline = memory_get_usage(false);
for ($i = 0; $i < $size; ++$i) {
    $index->set('key-' . $i, $i);
}
$full = memory_get_usage(false) - $baseline;
for ($i = 0; $i < $size - $survivors; ++$i) {
    $index->remove('key-' . $i);
}
$sparse = memory_get_usage(false) - $baseline;
$index->compactIfSparse();
$compacted = memory_get_usage(false) - $baseline;
verifySparseMemory('expiry index', $full, $sparse, $compacted);
for ($i = $size - $survivors; $i < $size; ++$i) {
    if ($index->expiredKey($i) !== 'key-' . $i) {
        throw new RuntimeException('Compaction changed expiry order.');
    }
    $index->remove('key-' . $i);
}
if ($index->expiredKey(PHP_INT_MAX) !== null) {
    throw new RuntimeException('Index did not drain.');
}
unset($index);

$short = [
    new FixedWindowPolicy(1, 10), new SlidingWindowLogPolicy(1, 10),
    new SlidingWindowCounterPolicy(1, 5), new TokenBucketPolicy(1, 1, 10),
    new GcraPolicy(1, 1, 10),
];
$long = [
    new FixedWindowPolicy(1, 100), new SlidingWindowLogPolicy(1, 100),
    new SlidingWindowCounterPolicy(1, 50), new TokenBucketPolicy(1, 1, 100),
    new GcraPolicy(1, 1, 100),
];

foreach (['reset', 'expiry'] as $mode) {
    $clock = new TestClock();
    $warmup = new InMemoryBackend($clock, 8, 1, 8);
    foreach ($short as $i => $p) {
        $warmup->consume(BucketKey::from('warmup', (string) $i), $p, 1);
    }
    $clock->ms = 10;
    if ($warmup->pruneExpired(8) !== 5) {
        throw new RuntimeException('Unexpected warmup cleanup.');
    }
    unset($warmup);
    $backend = new InMemoryBackend($clock, $size, 1, $size);
    $clock->ms = 100;
    gc_collect_cycles();
    $baseline = memory_get_usage(false);
    for ($i = 0; $i < $size; ++$i) {
        $policy = ($i < $size - $survivors ? $short : $long)[$i % 5];
        if (!$backend->consume(BucketKey::from('sparse', (string) $i), $policy, 1)->accepted) {
            throw new RuntimeException('Unexpected fill denial.');
        }
    }
    $full = memory_get_usage(false) - $baseline;
    if ($mode === 'reset') {
        for ($i = 0; $i < $size - $survivors; ++$i) {
            $backend->reset(BucketKey::from('sparse', (string) $i), $short[$i % 5]);
        }
        $sparse = memory_get_usage(false) - $baseline;
        if ($backend->pruneExpired(1) !== 0) {
            throw new RuntimeException('Maintenance must not remove active survivors.');
        }
    } else {
        $clock->ms += 10;
        // First remove just enough to cross the sparsity threshold; use
        // small explicit batches to check the bounded removal contract.
        $removed = 0;
        while (($batch = $backend->pruneExpired(128)) > 0) {
            if ($batch > 128) {
                throw new RuntimeException('Maintenance exceeded the removal bound.');
            }
            $removed += $batch;
        }
        if ($removed !== $size - $survivors) {
            throw new RuntimeException('Maintenance removed the wrong number of buckets.');
        }
        $sparse = memory_get_usage(false) - $baseline;
    }
    gc_collect_cycles();
    $compacted = memory_get_usage(false) - $baseline;
    verifySparseMemory('mixed backend ' . $mode, $full, $sparse, $compacted);

    // Every survivor retains its original debit and recovery deadline.
    $reset = $mode === 'reset' ? 100 : 90;
    for ($i = $size - $survivors; $i < $size; ++$i) {
        $key = BucketKey::from('sparse', (string) $i);
        $policy = $long[$i % 5];
        $snapshot = $backend->inspect($key, $policy);
        if ($snapshot->remaining !== 0 || $snapshot->resetAfterMilliseconds !== $reset) {
            throw new RuntimeException('Compaction changed live quota.');
        }
    }
    $clock->ms = 200;
    if ($backend->pruneExpired($size) !== $survivors || $backend->pruneExpired(1) !== 0) {
        throw new RuntimeException('Compacted backend did not drain.');
    }
    // A fresh admission after complete drainage must work normally.
    if (!$backend->consume(BucketKey::from('sparse', 'refill'), $short[1], 1)->accepted) {
        throw new RuntimeException('Cannot refill compacted backend.');
    }
    unset($backend, $clock, $key, $snapshot, $policy);
}


// Sustained turnover is different from a large fill followed by deletion:
// live occupancy stays constant while PHP's backing hash tables encounter
// many deleted slots and fresh keys. The maintenance path must not rebuild
// a full table at every call, nor allow allocations to grow with rotations.
$size = 8192;
$rotations = 8 * $size;
$index = new ExpiryIndex();
$baseline = memory_get_usage(false);
for ($i = 0; $i < $size; ++$i) {
    $index->set('churn-' . $i, $i);
}
$full = memory_get_usage(false) - $baseline;
$peak = $full;
for ($i = 0; $i < $rotations; ++$i) {
    $key = $index->expiredKey($i);
    if ($key !== 'churn-' . $i) {
        throw new RuntimeException('Unexpected expiry order during steady turnover.');
    }
    $index->remove($key);
    $index->set('churn-' . ($size + $i), $size + $i);
    if (($i + 1) % 256 === 0) {
        $index->compactIfSparse();
        $peak = max($peak, memory_get_usage(false) - $baseline);
    }
}
// Allow allocator/hash-table growth, but not growth proportional to churn.
// This measures sampled live allocations, not transient peak RSS.
if ($peak > 2 * $full + 256 * 1024) {
    throw new RuntimeException('Expiry index allocations grow excessively at fixed occupancy.');
}
printf("steady expiry index: %d live, %d rotations, full %d bytes, sampled peak %d bytes\n", $size, $rotations, $full, $peak);

for ($i = $rotations; $i < $rotations + $size - $survivors; ++$i) {
    $key = $index->expiredKey($i);
    if ($key !== 'churn-' . $i) {
        throw new RuntimeException('Unexpected expiry order after turnover.');
    }
    $index->remove($key);
}
$sparse = memory_get_usage(false) - $baseline;
$index->compactIfSparse();
$compacted = memory_get_usage(false) - $baseline;
verifySparseMemory('expiry index after turnover', $full, $sparse, $compacted);
for ($i = $rotations + $size - $survivors; $i < $rotations + $size; ++$i) {
    $key = $index->expiredKey($i);
    if ($key !== 'churn-' . $i) {
        throw new RuntimeException('Compaction after turnover changed heap ordering.');
    }
    $index->remove($key);
}
if ($index->expiredKey(PHP_INT_MAX) !== null) {
    throw new RuntimeException('Turnover index did not drain.');
}
unset($index, $key);

// Four policies with the same exact recovery horizon, so each new bucket
// under full key pressure must release exactly the previous expired bucket.
$policies = [
    new FixedWindowPolicy(1, $size),
    new SlidingWindowLogPolicy(1, $size),
    new TokenBucketPolicy(1, 1, $size),
    new GcraPolicy(1, 1, $size),
];
$clock = new TestClock();
$backend = new InMemoryBackend($clock, $size, 1, $size);
$baseline = memory_get_usage(false);
for ($i = 0; $i < $size; ++$i) {
    $clock->ms = $i;
    $result = $backend->consume(BucketKey::from('steady', (string) $i), $policies[$i % 4], 1);
    if (!$result->accepted || $result->snapshot->resetAfterMilliseconds !== $size) {
        throw new RuntimeException('Unexpected steady-state seed decision.');
    }
}
unset($result);
$full = memory_get_usage(false) - $baseline;
$peak = $full;
$rotations = 4 * $size;
for ($i = $size; $i < $size + $rotations; ++$i) {
    $clock->ms = $i;
    $result = $backend->consume(BucketKey::from('steady', (string) $i), $policies[$i % 4], 1);
    if (!$result->accepted || $result->snapshot->remaining !== 0
        || $result->snapshot->resetAfterMilliseconds !== $size) {
        throw new RuntimeException('Unexpected admission during steady turnover.');
    }
    if (($i + 1) % 256 === 0) {
        $oldest = $i - $size + 1;
        $snapshot = $backend->inspect(BucketKey::from('steady', (string) $oldest), $policies[$oldest % 4]);
        if ($snapshot->remaining !== 0 || $snapshot->resetAfterMilliseconds !== 1 || $backend->pruneExpired(1) !== 0) {
            throw new RuntimeException('Steady turnover removed a live bucket or changed its deadline.');
        }
        $peak = max($peak, memory_get_usage(false) - $baseline);
    }
}
unset($result, $snapshot);
if ($peak > 2 * $full + 256 * 1024) {
    throw new RuntimeException('Backend allocations grow excessively at fixed occupancy.');
}
printf("steady mixed backend: %d live, %d rotations, full %d bytes, sampled peak %d bytes\n", $size, $rotations, $full, $peak);

// Shrink without advancing time, then trigger compaction explicitly.
// Keep the newest survivors and verify every deadline before full drainage.
$end = $size + $rotations;
for ($i = $rotations; $i < $end - $survivors; ++$i) {
    $backend->reset(BucketKey::from('steady', (string) $i), $policies[$i % 4]);
}
$sparse = memory_get_usage(false) - $baseline;
if ($backend->pruneExpired(1) !== 0) {
    throw new RuntimeException('Sparse maintenance removed a live survivor.');
}
$compacted = memory_get_usage(false) - $baseline;
verifySparseMemory('mixed backend after turnover', $full, $sparse, $compacted);
for ($i = $end - $survivors; $i < $end; ++$i) {
    $snapshot = $backend->inspect(BucketKey::from('steady', (string) $i), $policies[$i % 4]);
    if ($snapshot->remaining !== 0 || $snapshot->resetAfterMilliseconds !== $i + $size - $clock->ms) {
        throw new RuntimeException('Compaction after turnover changed a live quota.');
    }
}
$clock->ms = $end - 1 + $size;
if ($backend->pruneExpired($size) !== $survivors || $backend->pruneExpired(1) !== 0) {
    throw new RuntimeException('Turnover backend did not drain.');
}
