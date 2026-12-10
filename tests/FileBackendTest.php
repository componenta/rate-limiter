<?php

declare(strict_types=1);

use Componenta\RateLimiter\Backend\FileBackend;
use Componenta\RateLimiter\BucketKey;
use Componenta\RateLimiter\Policy\FixedWindowPolicy;
use Componenta\RateLimiter\Tests\TestClock;

function withFileBackendDirectory(Closure $test): void
{
    $directory = sys_get_temp_dir() . '/componenta-rate-limiter-' . bin2hex(random_bytes(16));
    if (!mkdir($directory, 0700)) {
        throw new RuntimeException('Cannot create isolated test directory.');
    }
    try {
        $test($directory);
    } finally {
        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($entries as $entry) {
            $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($directory);
    }
}

it('persists weighted fixed-window quota across backend instances and admits at exact expiry', function (): void {
    withFileBackendDirectory(function (string $directory): void {
        $clock = new TestClock();
        $clock->ms = 100_000;
        $policy = new FixedWindowPolicy(3, 1001);
        $key = BucketKey::from('http', 'client');
        $first = (new FileBackend($directory, $clock))->consume($key, $policy, 2);
        expect([$first->accepted, $first->snapshot->remaining, $first->snapshot->resetAfterMilliseconds, $first->retryAfterMilliseconds])
            ->toBe([true, 1, 1001, 0]);

        $other = new FileBackend($directory, $clock);
        $denied = $other->consume($key, $policy, 2);
        expect([$denied->accepted, $denied->snapshot->remaining, $denied->retryAfterMilliseconds])->toBe([false, 1, 1001]);
        $clock->ms = 101_000;
        expect($other->consume($key, $policy, 2)->retryAfterMilliseconds)->toBe(1);
        $clock->ms = 101_001;
        $accepted = $other->consume($key, $policy, 3);
        expect([$accepted->accepted, $accepted->snapshot->remaining, $accepted->snapshot->resetAfterMilliseconds])->toBe([true, 0, 1001]);
    });
});

it('prunes expired file quota within the requested removal bound while preserving live quota', function (): void {
    withFileBackendDirectory(function (string $directory): void {
        $clock = new TestClock();
        $clock->ms = 100_000;
        $backend = new FileBackend($directory, $clock);
        $short = new FixedWindowPolicy(1, 1000);
        $long = new FixedWindowPolicy(1, 10_000);
        $a = BucketKey::from('http', 'a');
        $b = BucketKey::from('http', 'b');
        $c = BucketKey::from('http', 'c');
        expect($backend->consume($a, $short, 1)->accepted)->toBeTrue();
        expect($backend->consume($b, $short, 1)->accepted)->toBeTrue();
        expect($backend->consume($c, $long, 1)->accepted)->toBeTrue();
        expect($backend->pruneExpired(1))->toBe(0);
        $clock->ms = 101_000;
        expect($backend->pruneExpired(1))->toBe(1);
        expect($backend->pruneExpired(1))->toBe(1);
        expect($backend->pruneExpired(1))->toBe(0);
        expect($backend->inspect($c, $long)->remaining)->toBe(0);
        expect($backend->consume($a, $short, 1)->accepted)->toBeTrue();
        expect($backend->consume($b, $short, 1)->accepted)->toBeTrue();
    });
});
