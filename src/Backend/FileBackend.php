<?php

declare(strict_types=1);

namespace Componenta\RateLimiter\Backend;

use Closure;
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
    private readonly string $directory;
    private int $highWater = 0;
    private bool $busy = false;

    public function __construct(string $directory, private readonly ClockInterface $clock)
    {
        $resolved = realpath($directory);
        if ($resolved === false || !is_dir($resolved) || !is_readable($resolved) || !is_writable($resolved)) {
            throw new InvalidArgumentException('Rate limit directory must exist and be readable and writable.');
        }
        $this->directory = $resolved;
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
        $fixed = $this->fixedPolicy($policy);
        $this->withLock($key, function (string $file) use ($fixed): void {
            $now = $this->time($fixed->windowMilliseconds);
            $record = $this->activeRecord($file, $fixed, $now);
            if ($record !== null) {
                Transitions::evaluate($fixed, $record, $fixed->fingerprint, $now, 0);
                if (!@unlink($file)) {
                    throw new BackendFailureException('Could not reset rate limit bucket.');
                }
            }
        });
    }

    private function fixedPolicy(FixedWindowPolicy|SlidingWindowCounterPolicy|SlidingWindowLogPolicy|TokenBucketPolicy|GcraPolicy $policy): FixedWindowPolicy
    {
        if (!$policy instanceof FixedWindowPolicy) {
            throw new UnsupportedPolicyException('FileBackend currently supports fixed-window policies only.');
        }
        return $policy;
    }

    /** @return array{RateLimitSnapshot, int} */
    private function evaluate(BucketKey $key, FixedWindowPolicy $policy, int $cost): array
    {
        return $this->withLock($key, function (string $file) use ($policy, $cost): array {
            $now = $this->time($policy->windowMilliseconds);
            $record = $this->activeRecord($file, $policy, $now);
            [$snapshot, $retry, $next] = Transitions::evaluate($policy, $record, $policy->fingerprint, $now, $cost);
            if ($next !== null) {
                $this->write($file, $next);
            }
            return [$snapshot, $retry];
        });
    }

    private function time(int $horizon): int
    {
        return $this->highWater = ClockTime::observe($this->clock, $horizon, $this->highWater);
    }

    /**
     * @template T
     * @param Closure(string): T $operation
     * @return T
     */
    private function withLock(BucketKey $key, Closure $operation): mixed
    {
        if ($this->busy) {
            throw new BackendFailureException('Reentrant or overlapping file backend operation.');
        }
        $this->busy = true;
        try {
            $shard = $this->shard(substr($key->digest, 0, 2));
            $handle = $this->lock($shard);
            try {
                return $operation($shard . DIRECTORY_SEPARATOR . $key->digest . '.bucket');
            } finally {
                fclose($handle);
            }
        } finally {
            $this->busy = false;
        }
    }

    private function shard(string $id): string
    {
        $path = rtrim($this->directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'rl-fixed-v1-' . $id;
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
        $path = $shard . DIRECTORY_SEPARATOR . '.lock';
        clearstatcache(true, $path);
        if (is_link($path) || (file_exists($path) && !is_file($path))) {
            throw new BackendFailureException('Invalid rate limit lock file.');
        }
        $handle = @fopen($path, 'c+b');
        if ($handle === false) {
            throw new BackendFailureException('Could not open rate limit lock.');
        }
        if (!@flock($handle, LOCK_EX)) {
            fclose($handle);
            throw new BackendFailureException('Could not acquire rate limit lock.');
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
        if (!file_exists($file)) {
            return null;
        }
        if (!is_file($file)) {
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
