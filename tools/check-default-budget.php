<?php

declare(strict_types=1);

use Componenta\RateLimiter\Backend\InMemoryBackend;
use Componenta\RateLimiter\BucketKey;
use Componenta\RateLimiter\Exception\BackendCapacityException;
use Componenta\RateLimiter\Policy\SlidingWindowLogPolicy;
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

// Exercise the documented default rather than an explicitly supplied budget.
$clock = new TestClock();
$backend = new InMemoryBackend($clock, 2, 100_003);
$policy = new SlidingWindowLogPolicy(100_003, 200_000);
$a = BucketKey::from('default-budget', 'a');
$b = BucketKey::from('default-budget', 'b');
for ($i = 0; $i < 100_000; ++$i) {
    $clock->ms = $i;
    if (!$backend->consume($a, $policy, 1)->accepted) {
        throw new RuntimeException('Unexpected quota denial before reaching the default log budget.');
    }
}
// Coalescing at the last accepted timestamp must not require another slot.
if ($backend->consume($a, $policy, 1)->snapshot->remaining !== 2) {
    throw new RuntimeException('Same-millisecond consumption at the default bound failed.');
}
$clock->ms = 100_000;
$refused = false;
try {
    $backend->consume($b, $policy, 1);
} catch (BackendCapacityException) {
    $refused = true;
}
if (!$refused || $backend->inspect($b, $policy)->remaining !== 100_003
    || $backend->inspect($a, $policy)->remaining !== 2) {
    throw new RuntimeException('Default budget did not reject a new entry without debiting quota.');
}
// The first entry expires while A remains active; B can now be admitted.
$clock->ms = 200_000;
if (!$backend->consume($b, $policy, 1)->accepted
    || $backend->inspect($a, $policy)->remaining !== 3) {
    throw new RuntimeException('Expired entry did not release a slot at the default bound.');
}
$backend->reset($a, $policy);
$backend->reset($b, $policy);
if ($backend->pruneExpired(2) !== 0 || !$backend->consume($a, $policy, 1)->accepted) {
    throw new RuntimeException('Default budget could not be reused after reset.');
}
printf("Default log budget: 100000 distinct timestamps, exact-bound rejection and recovery; peak %.2f MiB\n", memory_get_peak_usage(false) / 1048576);
