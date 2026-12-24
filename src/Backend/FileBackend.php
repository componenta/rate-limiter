<?php

declare(strict_types=1);

namespace Componenta\RateLimiter\Backend;

use Componenta\RateLimiter\BucketKey;
use Componenta\RateLimiter\Exception\{BackendFailureException, ClockRegressionException, InvalidStoredStateException, PolicyMismatchException, UnsupportedPolicyException};
use Componenta\RateLimiter\Internal\{ClockTime, Limits, Record, Transitions};
use Componenta\RateLimiter\Policy\{FixedWindowPolicy, GcraPolicy, SlidingWindowCounterPolicy, SlidingWindowLogPolicy, TokenBucketPolicy};
use Componenta\RateLimiter\{RateLimitBackendInterface, RateLimitResult, RateLimitSnapshot};
use InvalidArgumentException;
use Psr\Clock\ClockInterface;

/**
 * Fixed-window backend for cooperating processes on a private local filesystem.
 * Stable shard locks serialize observation and publication; atomic replacement
 * is not a power-loss durability guarantee. All processes need a common,
 * nondecreasing authoritative clock. Unsupported policies are rejected.
 */
final class FileBackend implements RateLimitBackendInterface
{
    private readonly string $shardPrefix;
    private int $highWater = 0;
    private bool $busy = false;

    public function __construct(string $directory, private readonly ClockInterface $clock)
    {
        $resolved = realpath($directory);
        if ($resolved === false || !is_dir($resolved) || !is_readable($resolved) || !is_writable($resolved)) {
            throw new InvalidArgumentException('Rate limit directory must exist and be readable and writable.');
        }
        $this->shardPrefix = rtrim($resolved, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'rl-fixed-v1-';
    }

    public function consume(BucketKey $key, FixedWindowPolicy|SlidingWindowCounterPolicy|SlidingWindowLogPolicy|TokenBucketPolicy|GcraPolicy $policy, int $cost): RateLimitResult
    {
        Limits::cost($cost, $policy->capacity);
        [$snapshot, $retry] = $this->evaluate($key, $this->fixedPolicy($policy), $cost);
        return new RateLimitResult($retry === 0, $snapshot, $retry);
    }

    public function inspect(BucketKey $key, FixedWindowPolicy|SlidingWindowCounterPolicy|SlidingWindowLogPolicy|TokenBucketPolicy|GcraPolicy $policy): RateLimitSnapshot
    {
        return $this->evaluate($key, $this->fixedPolicy($policy), 0)[0];
    }

    public function reset(BucketKey $key, FixedWindowPolicy|SlidingWindowCounterPolicy|SlidingWindowLogPolicy|TokenBucketPolicy|GcraPolicy $policy): void
    {
        $this->evaluate($key, $this->fixedPolicy($policy), 0, reset: true);
    }

    /**
     * Remove at most $maxBuckets expired records using a conservative clock
     * snapshot. Skip busy shards and malformed records; never delete stable
     * lock files. Abandoned staging files are removed under the same lock.
     * This is maintenance work: the removal bound is not a scan-time bound.
     */
    public function pruneExpired(int $maxBuckets): int
    {
        Limits::positive($maxBuckets, 'maxBuckets');
        $this->enter();
        try {
            $now = $this->time(0);
            $removed = 0;
            for ($i = 0; $i < 256; ++$i) {
                $shard = $this->shardPath(sprintf('%02x', $i));
                clearstatcache(true, $shard);
                if (!is_dir($shard) || is_link($shard)) {
                    continue;
                }
                $handle = $this->openLock($shard);
                try {
                    try {
                        $entries = new \DirectoryIterator($shard);
                    } catch (\UnexpectedValueException $e) {
                        throw new BackendFailureException('Could not enumerate rate limit shard.', 0, $e);
                    }
                    foreach ($entries as $entry) {
                        $name = $entry->getFilename();
                        // Windows tempnam() keeps three prefix characters and appends a hexadecimal ID and .tmp.
                        $temporary = str_starts_with($name, '.rl-')
                            || (PHP_OS_FAMILY === 'Windows' && preg_match('/\A\.rl[0-9a-fA-F]{1,4}\.tmp\z/', $name) === 1);
                        if (!$temporary && preg_match('/\A[0-9a-f]{64}\.bucket\z/', $name) !== 1) {
                            continue;
                        }
                        $wouldBlock = 0;
                        if (!@flock($handle, LOCK_EX | LOCK_NB, $wouldBlock)) {
                            if ($wouldBlock === 1) {
                                continue;
                            }
                            throw new BackendFailureException('Could not lock rate limit shard for maintenance.');
                        }
                        try {
                            $file = $entry->getPathname();
                            clearstatcache(true, $file);
                            if (is_link($file) || !is_file($file)) {
                                continue;
                            }
                            if ($temporary) {
                                if (!@unlink($file)) {
                                    throw new BackendFailureException('Could not remove abandoned rate limit file.');
                                }
                                continue;
                            }
                            try {
                                $record = $this->read($file);
                            } catch (InvalidStoredStateException) {
                                // Corrupt quota is not evidence that the bucket is expired.
                                continue;
                            }
                            if ($record === null || $record->expiresAt > $now) {
                                continue;
                            }
                            if (!@unlink($file)) {
                                throw new BackendFailureException('Could not remove expired rate limit record.');
                            }
                            if (++$removed === $maxBuckets) {
                                return $removed;
                            }
                        } finally {
                            if (!@flock($handle, LOCK_UN)) {
                                throw new BackendFailureException('Could not release rate limit maintenance lock.');
                            }
                        }
                    }
                } finally {
                    fclose($handle);
                }
            }
            return $removed;
        } finally {
            $this->busy = false;
        }
    }

    private function enter(): void
    {
        if ($this->busy) {
            throw new BackendFailureException('Reentrant or overlapping file backend operation.');
        }
        $this->busy = true;
    }

    private function fixedPolicy(FixedWindowPolicy|SlidingWindowCounterPolicy|SlidingWindowLogPolicy|TokenBucketPolicy|GcraPolicy $policy): FixedWindowPolicy
    {
        if (!$policy instanceof FixedWindowPolicy) {
            throw new UnsupportedPolicyException('FileBackend currently supports fixed-window policies only.');
        }
        return $policy;
    }

    /** @return array{RateLimitSnapshot, int} */
    private function evaluate(BucketKey $key, FixedWindowPolicy $policy, int $cost, bool $reset = false): array
    {
        $this->enter();
        try {
            $shard = $this->shard(substr($key->digest, 0, 2));
            $handle = $this->lock($shard);
            try {
                $file = $shard . DIRECTORY_SEPARATOR . $key->digest . '.bucket';
                $now = $this->time($policy->windowMilliseconds);
                $record = $this->activeRecord($file, $policy, $now);
                [$snapshot, $retry, $next] = Transitions::evaluate($policy, $record, $policy->fingerprint, $now, $cost);
                if ($reset) {
                    if ($record !== null && !@unlink($file)) {
                        throw new BackendFailureException('Could not reset rate limit bucket.');
                    }
                } elseif ($next !== null) {
                    $this->write($file, $next);
                }
                return [$snapshot, $retry];
            } finally {
                fclose($handle);
            }
        } finally {
            $this->busy = false;
        }
    }

    private function time(int $horizon): int
    {
        return $this->highWater = ClockTime::observe($this->clock, $horizon, $this->highWater);
    }

    private function shardPath(string $id): string
    {
        return $this->shardPrefix . $id;
    }

    private function shard(string $id): string
    {
        $path = $this->shardPath($id);
        clearstatcache(true, $path);
        if (!is_dir($path) && !@mkdir($path, 0700) && !is_dir($path)) {
            throw new BackendFailureException('Could not create rate limit shard.');
        }
        if (is_link($path) || !is_readable($path) || !is_writable($path)) {
            throw new BackendFailureException('Rate limit shard must be a readable and writable directory.');
        }
        return $path;
    }

    /** @return resource */
    private function lock(string $shard)
    {
        $handle = $this->openLock($shard);
        if (!@flock($handle, LOCK_EX)) {
            fclose($handle);
            throw new BackendFailureException('Could not acquire rate limit lock.');
        }
        return $handle;
    }

    /** @return resource */
    private function openLock(string $shard)
    {
        $path = $shard . DIRECTORY_SEPARATOR . '.lock';
        clearstatcache(true, $path);
        if (is_link($path) || (!is_file($path) && file_exists($path))) {
            throw new BackendFailureException('Invalid rate limit lock file.');
        }
        $handle = @fopen($path, 'c+b');
        if ($handle === false) {
            throw new BackendFailureException('Could not open rate limit lock.');
        }
        return $handle;
    }

    private function activeRecord(string $file, FixedWindowPolicy $policy, int $now): ?Record
    {
        $record = $this->read($file);
        if ($record === null) {
            return null;
        }
        if ($record->observedAt > $now) {
            throw new ClockRegressionException('Clock precedes the stored quota observation.');
        }
        if ($record->expiresAt <= $now) {
            return null;
        }
        if ($record->fingerprint !== $policy->fingerprint) {
            throw new PolicyMismatchException('Active bucket uses another policy.');
        }
        return $record;
    }

    private function read(string $file): ?Record
    {
        clearstatcache(true, $file);
        if (is_link($file)) {
            throw new InvalidStoredStateException('Rate limit bucket must not be a symbolic link.');
        }
        if (!is_file($file)) {
            if (!file_exists($file)) {
                return null;
            }
            throw new InvalidStoredStateException('Invalid rate limit bucket file.');
        }
        $data = @file_get_contents($file, false, null, 0, 128);
        if ($data === false) {
            throw new BackendFailureException('Could not read rate limit bucket.');
        }
        if (preg_match('/\A([0-9a-f]{64}):(0|[1-9][0-9]{0,15}):([1-9][0-9]{0,15}):([1-9][0-9]{0,15})\z/', $data, $parts) !== 1) {
            throw new InvalidStoredStateException('Invalid stored fixed-window record.');
        }
        $record = new Record($parts[1], (int) $parts[2], (int) $parts[3], (int) $parts[4]);
        $record->assertTemporalBounds(Limits::MAX);
        if ((int) $parts[4] > Limits::MAX) {
            throw new InvalidStoredStateException('Stored quota exceeds the supported range.');
        }
        return $record;
    }

    private function write(string $file, Record $record): void
    {
        if (!is_int($record->value)) {
            throw new InvalidStoredStateException('Expected an integer fixed-window record.');
        }
        $directory = dirname($file);
        $temporary = @tempnam($directory, '.rl-');
        if ($temporary === false) {
            throw new BackendFailureException('Could not create a temporary rate limit file.');
        }
        try {
            if (dirname($temporary) !== $directory) {
                throw new BackendFailureException('Temporary file must be in the bucket directory.');
            }
            $data = $record->fingerprint . ':' . $record->observedAt . ':' . $record->expiresAt . ':' . $record->value;
            if (@file_put_contents($temporary, $data) !== strlen($data)) {
                throw new BackendFailureException('Could not write the complete rate limit record.');
            }
            if (!@rename($temporary, $file)) {
                throw new BackendFailureException('Could not publish the rate limit record.');
            }
        } finally {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }
}
