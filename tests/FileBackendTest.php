<?php

declare(strict_types=1);

use Componenta\RateLimiter\Backend\FileBackend;
use Componenta\RateLimiter\BucketKey;
use Componenta\RateLimiter\Exception\{BackendFailureException, ClockRegressionException, InvalidStoredStateException, UnsupportedPolicyException};
use Componenta\RateLimiter\Policy\TokenBucketPolicy;
use Componenta\RateLimiter\Tests\BackendConformance;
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

it('honors the reusable fixed-window backend contract', function (): void {
    withFileBackendDirectory(function (string $directory): void {
        BackendConformance::runFixedWindow(static function () use ($directory): array {
            $clock = new TestClock();
            return [new FileBackend($directory, $clock), static function (int $milliseconds) use ($clock): void {
                $clock->ms += $milliseconds;
            }];
        });
    });
});

it('rejects invalid directories and unsupported policies without consuming existing quota', function (): void {
    withFileBackendDirectory(function (string $directory): void {
        $clock = new TestClock();
        $clock->ms = 100_000;
        expect(fn () => new FileBackend($directory . '/missing', $clock))->toThrow(InvalidArgumentException::class);
        $plain = $directory . '/plain-file';
        file_put_contents($plain, 'x');
        expect(fn () => new FileBackend($plain, $clock))->toThrow(InvalidArgumentException::class);
        $backend = new FileBackend($directory, $clock);
        $key = BucketKey::from('http', 'client');
        $fixed = new FixedWindowPolicy(2, 1000);
        $unsupported = new TokenBucketPolicy(2, 1, 1000);
        expect($backend->consume($key, $fixed, 1)->accepted)->toBeTrue();
        expect(fn () => $backend->consume($key, $unsupported, 1))->toThrow(UnsupportedPolicyException::class);
        expect(fn () => $backend->inspect($key, $unsupported))->toThrow(UnsupportedPolicyException::class);
        expect(fn () => $backend->reset($key, $unsupported))->toThrow(UnsupportedPolicyException::class);
        expect(fn () => $backend->pruneExpired(0))->toThrow(InvalidArgumentException::class);
        expect($backend->inspect($key, $fixed)->remaining)->toBe(1);
    });
});

it('rejects backward clock observations including observations in a reopened backend', function (): void {
    withFileBackendDirectory(function (string $directory): void {
        $clock = new TestClock();
        $clock->ms = 100_000;
        $backend = new FileBackend($directory, $clock);
        $key = BucketKey::from('http', 'client');
        $policy = new FixedWindowPolicy(2, 1000);
        expect($backend->consume($key, $policy, 1)->accepted)->toBeTrue();
        $clock->ms = 99_999;
        expect(fn () => $backend->inspect($key, $policy))->toThrow(ClockRegressionException::class);
        expect(fn () => (new FileBackend($directory, $clock))->consume($key, $policy, 1))->toThrow(ClockRegressionException::class);
        $clock->ms = 100_000;
        expect((new FileBackend($directory, $clock))->inspect($key, $policy)->remaining)->toBe(1);
    });
});

/** Filesystem fixture: locate the single persisted bucket to simulate external storage faults. */
function onlyFileBackendBucket(string $directory): string
{
    $files = glob($directory . '/rl-fixed-v1-*/*.bucket');
    if ($files === false || count($files) !== 1) {
        throw new RuntimeException('Expected one persisted quota file.');
    }
    return $files[0];
}

it('does not silently reset malformed records during consumption or maintenance', function (): void {
    withFileBackendDirectory(function (string $directory): void {
        $clock = new TestClock();
        $clock->ms = 100_000;
        $backend = new FileBackend($directory, $clock);
        $key = BucketKey::from('http', 'client');
        $policy = new FixedWindowPolicy(1, 1000);
        expect($backend->consume($key, $policy, 1)->accepted)->toBeTrue();
        $file = onlyFileBackendBucket($directory);
        file_put_contents($file, 'invalid');
        $clock->ms = 101_000;
        expect($backend->pruneExpired(1))->toBe(0);
        expect(fn () => $backend->consume($key, $policy, 1))->toThrow(InvalidStoredStateException::class);
        expect(file_get_contents($file))->toBe('invalid');
    });
});

it('skips locked shards and removes abandoned staging files only after release', function (): void {
    withFileBackendDirectory(function (string $directory): void {
        $clock = new TestClock();
        $clock->ms = 100_000;
        $backend = new FileBackend($directory, $clock);
        $key = BucketKey::from('http', 'client');
        $policy = new FixedWindowPolicy(1, 1000);
        expect($backend->consume($key, $policy, 1)->accepted)->toBeTrue();
        $file = onlyFileBackendBucket($directory);
        $shard = dirname($file);
        $stage = $shard . '/.rl-orphan';
        file_put_contents($stage, 'abandoned');
        $nativeStage = tempnam($shard, '.rl-');
        if ($nativeStage === false) {
            throw new RuntimeException('Cannot create staging fixture.');
        }
        $other = $shard . '/.rlstate.tmp';
        file_put_contents($other, 'keep');
        $lockPath = $shard . '/.lock';
        $lock = fopen($lockPath, 'c+b');
        if ($lock === false) {
            throw new RuntimeException('Cannot open fixture lock.');
        }
        try {
            expect(flock($lock, LOCK_EX))->toBeTrue();
            $clock->ms = 101_000;
            expect($backend->pruneExpired(2))->toBe(0);
            expect(is_file($file))->toBeTrue();
            expect(is_file($stage))->toBeTrue();
            expect(is_file($nativeStage))->toBeTrue();
        } finally {
            fclose($lock);
        }
        expect($backend->pruneExpired(2))->toBe(1);
        expect(is_file($stage))->toBeFalse();
        expect(is_file($nativeStage))->toBeFalse();
        expect(file_get_contents($other))->toBe('keep');
        expect(is_file($lockPath))->toBeTrue();
        expect($backend->consume($key, $policy, 1)->accepted)->toBeTrue();
    });
});

it('does not over-admit requests from independent processes using the same file backend', function (): void {
    withFileBackendDirectory(function (string $directory): void {
        $program = <<<'PHP'
require $argv[1];
$clock = new \Componenta\RateLimiter\Tests\TestClock();
$clock->ms = 100_000;
$backend = new \Componenta\RateLimiter\Backend\FileBackend($argv[2], $clock);
$key = \Componenta\RateLimiter\BucketKey::from('concurrency', 'client');
$policy = new \Componenta\RateLimiter\Policy\FixedWindowPolicy(31, 60_000);
$deadline = hrtime(true) + 10_000_000_000;
while (!is_file($argv[2] . '/start')) {
    if (hrtime(true) >= $deadline) { exit(3); }
    usleep(1000);
}
$allowed = 0;
for ($i = 0; $i < 20; ++$i) {
    $allowed += (int) $backend->consume($key, $policy, 1)->accepted;
}
echo $allowed;
PHP;
        $processes = [];
        $allowed = 0;
        try {
            for ($i = 0; $i < 6; ++$i) {
                $process = proc_open([PHP_BINARY, '-r', $program, dirname(__DIR__) . '/vendor/autoload.php', $directory], [
                    0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'],
                ], $pipes);
                if (!is_resource($process)) {
                    throw new RuntimeException('Cannot start a quota worker.');
                }
                fclose($pipes[0]);
                $processes[] = [$process, $pipes[1], $pipes[2]];
            }
            if (!touch($directory . '/start')) {
                throw new RuntimeException('Cannot release quota workers.');
            }
            $deadline = hrtime(true) + 15_000_000_000;
            while ($processes !== []) {
                foreach ($processes as $index => [$process, $out, $err]) {
                    $status = proc_get_status($process);
                    if ($status['running']) {
                        continue;
                    }
                    $output = stream_get_contents($out);
                    $errors = stream_get_contents($err);
                    fclose($out);
                    fclose($err);
                    proc_close($process);
                    unset($processes[$index]);
                    \PHPUnit\Framework\Assert::assertSame(0, $status['exitcode'], (string) $errors);
                    expect($output)->toMatch('/\A[0-9]+\z/');
                    $allowed += (int) $output;
                }
                if ($processes !== []) {
                    if (hrtime(true) >= $deadline) {
                        throw new RuntimeException('Quota workers exceeded the test deadline.');
                    }
                    usleep(1000);
                }
            }
            expect($allowed)->toBe(31);
            $clock = new TestClock();
            $clock->ms = 100_000;
            $backend = new FileBackend($directory, $clock);
            expect($backend->inspect(BucketKey::from('concurrency', 'client'), new FixedWindowPolicy(31, 60_000))->remaining)->toBe(0);
        } finally {
            foreach ($processes as [$process, $out, $err]) {
                proc_terminate($process);
                fclose($out);
                fclose($err);
                proc_close($process);
            }
        }
    });
});

it('binds relative storage paths at construction', function (): void {
    withFileBackendDirectory(function (string $directory): void {
        $cwd = getcwd();
        if ($cwd === false || !chdir(dirname($directory))) {
            throw new RuntimeException('Cannot establish working directory fixture.');
        }
        try {
            $clock = new TestClock();
            $clock->ms = 100_000;
            $backend = new FileBackend(basename($directory), $clock);
            $key = BucketKey::from('http', 'client');
            $policy = new FixedWindowPolicy(1, 1000);
            expect($backend->consume($key, $policy, 1)->accepted)->toBeTrue();
            if (!chdir($directory)) {
                throw new RuntimeException('Cannot change fixture working directory.');
            }
            expect($backend->consume($key, $policy, 1)->accepted)->toBeFalse();
        } finally {
            chdir($cwd);
        }
    });
});

it('rejects reentrant clock callbacks and releases the operation guard on failure', function (): void {
    withFileBackendDirectory(function (string $directory): void {
        $clock = new class implements \Psr\Clock\ClockInterface {
            public ?Closure $callback = null;
            public function now(): DateTimeImmutable
            {
                if ($this->callback !== null) {
                    ($this->callback)();
                }
                return new DateTimeImmutable('@100');
            }
        };
        $backend = new FileBackend($directory, $clock);
        $key = BucketKey::from('http', 'client');
        $policy = new FixedWindowPolicy(1, 1000);
        $clock->callback = static fn () => $backend->inspect($key, $policy);
        expect(fn () => $backend->consume($key, $policy, 1))->toThrow(BackendFailureException::class);
        $clock->callback = null;
        expect($backend->inspect($key, $policy)->remaining)->toBe(1);
        expect($backend->consume($key, $policy, 1)->accepted)->toBeTrue();
    });
});

it('rejects invalid lock paths without changing the existing quota', function (): void {
    withFileBackendDirectory(function (string $directory): void {
        $clock = new TestClock();
        $clock->ms = 100_000;
        $backend = new FileBackend($directory, $clock);
        $key = BucketKey::from('http', 'client');
        $policy = new FixedWindowPolicy(2, 1000);
        expect($backend->consume($key, $policy, 1)->accepted)->toBeTrue();
        $lockPath = dirname(onlyFileBackendBucket($directory)) . '/.lock';
        unlink($lockPath);
        mkdir($lockPath);
        expect(fn () => $backend->consume($key, $policy, 1))->toThrow(BackendFailureException::class);
        rmdir($lockPath);
        expect($backend->inspect($key, $policy)->remaining)->toBe(1);
    });
});

it('rejects unexpected non-file bucket entries and does not erase them during pruning', function (): void {
    withFileBackendDirectory(function (string $directory): void {
        $clock = new TestClock();
        $clock->ms = 100_000;
        $backend = new FileBackend($directory, $clock);
        $key = BucketKey::from('http', 'client');
        $policy = new FixedWindowPolicy(1, 1000);
        expect($backend->consume($key, $policy, 1)->accepted)->toBeTrue();
        $file = onlyFileBackendBucket($directory);
        unlink($file);
        mkdir($file);
        $clock->ms = 101_000;
        expect($backend->pruneExpired(1))->toBe(0);
        expect(is_dir($file))->toBeTrue();
        expect(fn () => $backend->consume($key, $policy, 1))->toThrow(InvalidStoredStateException::class);
    });
});

it('does not follow a symbolic-link bucket or modify the target', function (): void {
    if (!function_exists('symlink')) {
        throw new RuntimeException('This filesystem conformance test requires native symbolic-link support.');
    }
    withFileBackendDirectory(function (string $directory): void {
        $clock = new TestClock();
        $clock->ms = 100_000;
        $backend = new FileBackend($directory, $clock);
        $key = BucketKey::from('http', 'client');
        $policy = new FixedWindowPolicy(1, 1000);
        expect($backend->consume($key, $policy, 1)->accepted)->toBeTrue();
        $file = onlyFileBackendBucket($directory);
        $target = $directory . '/unrelated-file';
        file_put_contents($target, 'untouched');
        unlink($file);
        // Windows grants file symlink creation separately from directory write access.
        $linked = PHP_OS_FAMILY === 'Windows' ? @symlink($target, $file) : symlink($target, $file);
        if (!$linked && PHP_OS_FAMILY === 'Windows'
            && str_contains(error_get_last()['message'] ?? '', 'Permission denied')) {
            test()->markTestSkipped('Windows did not grant permission to create a file symlink.');
        }
        expect($linked)->toBeTrue();
        $clock->ms = 101_000;
        expect($backend->pruneExpired(1))->toBe(0);
        expect(fn () => $backend->consume($key, $policy, 1))->toThrow(InvalidStoredStateException::class);
        expect(file_get_contents($target))->toBe('untouched');
    });
});

it('preserves persisted quota when clock observation fails and recovers after the clock is restored', function (): void {
    withFileBackendDirectory(function (string $directory): void {
        $clock = new TestClock();
        $clock->ms = 100_000;
        $backend = new FileBackend($directory, $clock);
        $key = BucketKey::from('http', 'client');
        $policy = new FixedWindowPolicy(2, 1000);

        expect($backend->consume($key, $policy, 1)->accepted)->toBeTrue();
        $clock->fail = true;
        expect(fn () => $backend->consume($key, $policy, 1))->toThrow(BackendFailureException::class);
        expect(fn () => $backend->inspect($key, $policy))->toThrow(BackendFailureException::class);
        expect(fn () => $backend->reset($key, $policy))->toThrow(BackendFailureException::class);
        expect(fn () => $backend->pruneExpired(1))->toThrow(BackendFailureException::class);

        $clock->fail = false;
        $reopened = new FileBackend($directory, $clock);
        expect($reopened->inspect($key, $policy)->remaining)->toBe(1);
        expect($backend->consume($key, $policy, 1)->accepted)->toBeTrue();
        expect($reopened->consume($key, $policy, 1)->accepted)->toBeFalse();
    });
});

it('rejects invalid stored quota without changing it or masking the failure during maintenance', function (string $fields): void {
    withFileBackendDirectory(function (string $directory) use ($fields): void {
        $clock = new TestClock();
        $clock->ms = 100_000;
        $backend = new FileBackend($directory, $clock);
        $key = BucketKey::from('http', 'client');
        $policy = new FixedWindowPolicy(2, 1000);
        expect($backend->consume($key, $policy, 1)->accepted)->toBeTrue();

        // Simulate external storage corruption in an isolated fixture.
        // The API contract is that corrupt state is not an absent bucket.
        $file = onlyFileBackendBucket($directory);
        $original = file_get_contents($file);
        if ($original === false) {
            throw new RuntimeException('Cannot read the fixture record.');
        }
        $corrupt = $policy->fingerprint . ':' . $fields;
        if (file_put_contents($file, $corrupt) !== strlen($corrupt)) {
            throw new RuntimeException('Cannot create the fixture record.');
        }

        expect(fn () => $backend->inspect($key, $policy))->toThrow(InvalidStoredStateException::class);
        expect(fn () => $backend->consume($key, $policy, 1))->toThrow(InvalidStoredStateException::class);
        expect(fn () => $backend->reset($key, $policy))->toThrow(InvalidStoredStateException::class);
        expect($backend->pruneExpired(1))->toBe(0);
        expect(file_get_contents($file))->toBe($corrupt);

        if (file_put_contents($file, $original) !== strlen($original)) {
            throw new RuntimeException('Cannot restore the fixture record.');
        }
        expect((new FileBackend($directory, $clock))->inspect($key, $policy)->remaining)->toBe(1);
    });
})->with([
    'zero debit' => ['100000:101000:0'],
    'noncanonical timestamp' => ['0100000:101000:1'],
    'expiry equals observation' => ['100000:100000:1'],
    'expiry outside exact integer range' => ['100000:4503599627370496:1'],
    'debit outside exact integer range' => ['100000:101000:4503599627370496'],
    'debit exceeds configured quota' => ['100000:101000:3'],
    'inconsistent fixed-window deadline' => ['100000:101001:1'],
    'unexpected trailing bytes' => ['100000:101000:1:extra'],
]);

it('continues bounded maintenance across live and invalid quota entries in a single shard', function (): void {
    withFileBackendDirectory(function (string $directory): void {
        $clock = new TestClock();
        $clock->ms = 100_000;
        $backend = new FileBackend($directory, $clock);
        $short = new FixedWindowPolicy(1, 1000);
        $long = new FixedWindowPolicy(1, 10_000);

        // Deliberately put independent buckets in the same filesystem segment.
        // Discover the actual traversal order before setting up the storage faults.
        $keys = [];
        $shardId = substr(BucketKey::from('mixed-prune', 'anchor')->digest, 0, 2);
        for ($i = 0; count($keys) < 6 && $i < 20_000; ++$i) {
            $key = BucketKey::from('mixed-prune', (string) $i);
            if (substr($key->digest, 0, 2) === $shardId) {
                $keys[$key->digest] = $key;
                expect($backend->consume($key, $short, 1)->accepted)->toBeTrue();
            }
        }
        expect(count($keys))->toBe(6);
        $shard = $directory . '/rl-fixed-v1-' . $shardId;
        $files = [];
        foreach (new DirectoryIterator($shard) as $entry) {
            $name = $entry->getFilename();
            if (str_ends_with($name, '.bucket')) {
                $files[] = $entry->getPathname();
            }
        }
        expect(count($files))->toBe(6);
        [$active, $corrupt, $nonFile, $expiredA, $expiredB, $expiredC] = $files;

        // Model a separate live policy and external storage faults without
        // making any assertion about the backend's internal call order.
        $liveRecord = $long->fingerprint . ':100000:110000:1';
        if (file_put_contents($active, $liveRecord) !== strlen($liveRecord)
            || file_put_contents($corrupt, 'damaged') !== 7
            || !unlink($nonFile) || !mkdir($nonFile, 0700)) {
            throw new RuntimeException('Cannot initialize mixed storage fixture.');
        }
        $clock->ms = 101_000;
        expect($backend->pruneExpired(2))->toBe(2);
        expect($backend->pruneExpired(2))->toBe(1);
        expect($backend->pruneExpired(2))->toBe(0);
        expect(is_file($expiredA))->toBeFalse();
        expect(is_file($expiredB))->toBeFalse();
        expect(is_file($expiredC))->toBeFalse();

        $activeKey = $keys[basename($active, '.bucket')];
        $corruptKey = $keys[basename($corrupt, '.bucket')];
        $nonFileKey = $keys[basename($nonFile, '.bucket')];
        expect($backend->inspect($activeKey, $long)->remaining)->toBe(0);
        expect(fn () => $backend->consume($corruptKey, $short, 1))->toThrow(InvalidStoredStateException::class);
        expect(fn () => $backend->consume($nonFileKey, $short, 1))->toThrow(InvalidStoredStateException::class);
        expect(file_get_contents($corrupt))->toBe('damaged');
        expect(is_dir($nonFile))->toBeTrue();

        foreach ([$expiredA, $expiredB, $expiredC] as $file) {
            expect($backend->consume($keys[basename($file, '.bucket')], $short, 1)->accepted)->toBeTrue();
        }
    });
});

it('does not persist a quota record during inspection or reset of an absent bucket', function (): void {
    withFileBackendDirectory(function (string $directory): void {
        $clock = new TestClock();
        $backend = new FileBackend($directory, $clock);
        $key = BucketKey::from('http', 'absent');
        $policy = new FixedWindowPolicy(2, 1000);
        $snapshot = $backend->inspect($key, $policy);
        expect([$snapshot->limit, $snapshot->remaining, $snapshot->resetAfterMilliseconds])->toBe([2, 2, 0]);
        $backend->reset($key, $policy);
        expect(glob($directory . '/rl-fixed-v1-*/*.bucket'))->toBe([]);
        expect($backend->pruneExpired(10))->toBe(0);
        expect($backend->consume($key, $policy, 2)->accepted)->toBeTrue();
        $backend->reset($key, $policy);
        expect(glob($directory . '/rl-fixed-v1-*/*.bucket'))->toBe([]);
        expect((new FileBackend($directory, $clock))->consume($key, $policy, 2)->accepted)->toBeTrue();
    });
});
