<?php

declare(strict_types=1);

use Componenta\RateLimiter\Internal\ExpiryIndex;

$root = $argv[1] ?? dirname(__DIR__);
require $root . '/tests/bootstrap.php';

$size = 20_000;
$keys = [];
for ($i = 0; $i < $size; ++$i) {
    $keys[] = 'key-' . $i;
}

foreach (['descending', 'ascending', 'refresh', 'remove', 'unchanged'] as $mode) {
    $samples = [];
    for ($run = 0; $run < 5; ++$run) {
        $heap = new ExpiryIndex();
        if (!in_array($mode, ['descending', 'ascending'], true)) {
            foreach ($keys as $i => $key) {
                $heap->set($key, $i);
            }
        }

        $start = hrtime(true);
        switch ($mode) {
            case 'descending':
                foreach ($keys as $i => $key) {
                    $heap->set($key, $size - $i);
                }
                break;
            case 'ascending':
                foreach ($keys as $i => $key) {
                    $heap->set($key, $i);
                }
                break;
            case 'refresh':
            case 'unchanged':
                for ($round = 0; $round < 5; ++$round) {
                    $offset = $mode === 'refresh' ? ($round + 1) * $size : 0;
                    foreach ($keys as $i => $key) {
                        $heap->set($key, $offset + $i);
                    }
                }
                break;
            case 'remove':
                foreach ($keys as $key) {
                    if ($heap->expiredKey(PHP_INT_MAX) !== $key) {
                        throw new RuntimeException('Unexpected expiry order.');
                    }
                    $heap->remove($key);
                }
                break;
        }
        $samples[] = (hrtime(true) - $start) / 1e6;

        // Verify exact ordering after the timed insert/update workload.
        if ($mode !== 'remove') {
            $ordered = $mode === 'descending' ? array_reverse($keys) : $keys;
            foreach ($ordered as $key) {
                if ($heap->expiredKey(PHP_INT_MAX) !== $key) {
                    throw new RuntimeException('Unexpected expiry order.');
                }
                $heap->remove($key);
            }
        }
        if ($heap->expiredKey(PHP_INT_MAX) !== null) {
            throw new RuntimeException('Heap was not drained.');
        }
    }
    sort($samples);
    printf("%-12s median %.3f ms (min %.3f, max %.3f; n=%d)\n", $mode, $samples[2], $samples[0], $samples[4], count($samples));
}
