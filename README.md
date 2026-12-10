# Componenta Rate Limiter

Framework-independent weighted rate limiting for PHP 8.4+ (64-bit). The core depends only on PSR-20. It includes a bounded process-local backend, a shared local-filesystem fixed-window backend, and five policies. Redis, SQL and HTTP adapters are separate packages or scopes.

## Installation

```sh
composer require componenta/rate-limiter
```

## Usage

```php
use Componenta\RateLimiter\Backend\InMemoryBackend;
use Componenta\RateLimiter\Policy\TokenBucketPolicy;
use Componenta\RateLimiter\RateLimiter;
use Psr\Clock\ClockInterface;

// $clock is an application-provided PSR-20 ClockInterface.
$backend = new InMemoryBackend($clock, maxKeys: 10_000, maxLogEntries: 1000, maxTotalLogEntries: 50_000);
$limiter = new RateLimiter(
    namespace: 'api:v1',
    policy: new TokenBucketPolicy(capacity: 20, refillTokens: 10, refillPeriodMilliseconds: 1000),
    backend: $backend,
);

$result = $limiter->consume('user:42', cost: 3);
if (!$result->accepted) {
    // Retry no earlier than $result->retryAfterMilliseconds if traffic permits.
    return;
}
// Perform the accepted operation.
```

Reuse the backend and limiter. The in-memory backend cannot be cloned: a shallow copy would share its mutable state and expiry index. Native PHP serialization and deserialization of the live memory backend are unsupported and throw `LogicException` (including when reached through a containing object). Reconstruct the backend explicitly; serialized objects are not a quota persistence mechanism. The backend is **not shared across processes, PHP-FPM requests or workers**; use an externally shared atomic backend for distributed enforcement. A process restart discards memory state. Do not interrupt a backend operation with asynchronous PHP signal handlers that throw or invoke the backend, or reuse its state after an uncontrolled interruption such as out-of-memory termination. The in-memory backend is not an interruption-safe or durable transaction engine. The clock must return authoritative UTC-compatible instants and must not go backwards at millisecond resolution. No sleeps, reservations or automatic retries are performed.

## Local filesystem backend

```php
use Componenta\RateLimiter\Backend\FileBackend;
use Componenta\RateLimiter\Policy\FixedWindowPolicy;
use Componenta\RateLimiter\RateLimiter;

$backend = new FileBackend($directory, $clock);
$limiter = new RateLimiter('http:v1', new FixedWindowPolicy(60, 60_000), $backend);
```

The directory must already exist, be private to cooperating application processes, and be readable and writable. The backend supports weighted fixed windows; other policies throw `UnsupportedPolicyException`. Quota persists across backend instances and cooperating processes that use the same local directory and clock. Use Redis or another supported shared backend across hosts. Stable shard locks and same-directory atomic file replacement require reliable local filesystem locking and rename semantics. Atomic visibility is not a power-loss durability guarantee. Do not fork or reenter a backend during an active operation.

All workers must use a common nondecreasing authoritative clock. The backend rejects backward observations within an instance and observations earlier than a stored bucket's last accepted debit. It does not persist a global clock high-water mark across processes or restarts. An active policy mismatch is an error, not a reset. Malformed records fail closed. There is no implicit fallback or retry. Reuse the core namespace and key contracts; storage written by the old HTTP limiter is not read or migrated.

Run `$backend->pruneExpired(128)` periodically outside request handling. It removes at most the specified number of expired records, skips busy shards and malformed records, preserves stable locks, and removes abandoned staging files under the corresponding lock. The removal bound is not a bound on directory entries examined, total staging files removed or execution time. Ordinary consume/inspect/reset do not scan directories. Monitor available disk space and cardinality; the backend does not impose a global bucket-count limit.

## Atomic composite limits

Use an optional atomic backend capability to charge several independent quotas in a single decision:

```php
use Componenta\RateLimiter\CompositeRateLimiter;
use Componenta\RateLimiter\RateLimitCharge;
use Componenta\RateLimiter\Policy\FixedWindowPolicy;
use Componenta\RateLimiter\Policy\SlidingWindowLogPolicy;

$composite = new CompositeRateLimiter($backend); // one atomic consistency domain
$result = $composite->consume(
    RateLimitCharge::from('login-ip', 'client-identifier', new FixedWindowPolicy(100, 60_000)),
    RateLimitCharge::from('login-account', 'account-identifier', new SlidingWindowLogPolicy(5, 900_000)),
    RateLimitCharge::from('login-global', 'all', new FixedWindowPolicy(1000, 60_000)),
);

if (!$result->accepted) {
    // All quotas are unchanged. Retry no earlier than $result->retryAfterMilliseconds.
}
```

All charges have distinct bucket keys; a duplicate digest is invalid even with a different policy. A charge may use a different policy and positive cost. The result contains snapshots in input order: after all debits on success, or unchanged effective quotas on denial. Its retry delay is the maximum of individual denial delays. A shared backend must implement the optional AtomicMultiBucketBackendInterface; no sequential fallback is provided. It must sample time once, preserve all per-key invariants and commit all charges atomically or none. It may reject unsupported atomic domains. The memory backend avoids speculative debit records once a batch has denied and reconstructs earlier eligible snapshots from the exact integer debit and the stored recovery deadline. Validate all charges even if one denies; policy errors are exceptions, not quota denials. The memory backend checks its configurable `maxBatchSize` (default 128), all policy identities and total required key/log-entry capacity before committing any debit. This bound limits backend processing, not construction of a caller-supplied batch; bound untrusted input at the application boundary. Expired state can be physically reclaimed during a denied or failed batch. It does not share state across workers.

An atomic composite counts **accepted** operations, not all attempts. In the login example, an account-level denial leaves the IP and global quotas untouched. If every attempt (including rejected ones) must be charged for abuse protection, enforce a separate ingress/attempt limiter before expensive processing. Do not retry an indeterminate batch automatically.

## Policies

| Policy | Constructor | Guarantee | State |
|---|---|---|---|
| `FixedWindowPolicy` | `capacity, windowMilliseconds` | Quota per window anchored at first acceptance | O(1) |
| `SlidingWindowLogPolicy` | `capacity, windowMilliseconds` | Exact quota in `(now - window, now]` | O(min(capacity, windowMilliseconds)) |
| `SlidingWindowCounterPolicy` | `capacity, windowMilliseconds` | Approximate rolling quota using two Unix-aligned counters | O(1) |
| `GcraPolicy` | `capacity, refillTokens, refillPeriodMilliseconds` | Continuous GCRA, equivalent to the corresponding token bucket | O(1) |
| `TokenBucketPolicy` | `capacity, refillTokens, refillPeriodMilliseconds` | Continuous refill, bounded burst | O(1) |

Fixed windows can allow bursts across boundaries. The sliding-window counter estimates previous-window weight by the fraction of that window still overlapping the rolling interval; it may overestimate or underestimate actual rolling usage. Its admission, remaining quota and retry time use exact scaled integer arithmetic, with no floating-point rounding; a live current counter can take up to two windows to fully recover. GCRA represents virtual-arrival-time debt relative to the last committed observation, avoiding a product of an absolute timestamp and refill rate. It accepts the same weighted requests as the corresponding continuous token bucket, but has a distinct canonical fingerprint. Token buckets do not enforce a strict rolling-window quota. The rolling log coalesces same-millisecond acceptances in O(1) and prunes expired entries; weighted denial finds the earliest retry by binary search in O(log n) over active entries, with O(1) fast paths for a one-unit deficit and recovery of all used quota. The journal stores timestamps and modular prefix weights in parallel integer arrays, avoiding a separate PHP array allocation per entry. Short expired prefixes are scanned; larger batches use a binary search and a single exact modular-prefix debit, with native array slicing when compaction is due. Expiration and compaction remain amortized linear in removed entries; releasing a large journal is not constant time. All costs and policy parameters are positive integers. One operation must fit capacity. A token bucket uses scaled integer credits, not floating-point tokens.

## Contracts

- `RateLimiterInterface::consume(string $key, int $cost = 1): RateLimitResult` atomically checks and debits quota. Acceptance is charged once; denial is not charged.
- `InspectableRateLimiterInterface::inspect(string $key): RateLimitSnapshot` does not consume, reserve, create a bucket or extend expiry. It is advisory and does not guarantee a subsequent acceptance.
- `ResettableRateLimiterInterface::reset(string $key): void` deliberately restores quota. Reset is a privileged operation and is idempotent on an absent bucket.
- `RateLimitBackendInterface` owns authoritative time, state, expiry and atomicity. It is the extension boundary for shared backends. Direct calls must validate cost and support limits too.

The immutable `RateLimitResult` contains `accepted`, `snapshot`, and `retryAfterMilliseconds`. `RateLimitSnapshot` contains `limit`, `remaining` (whole units available under the bucket policy) and `resetAfterMilliseconds` (time until full quota without new consumption). These values describe logical quota, not backend admission capacity: for example, an absent key can have full quota even when `maxKeys` is exhausted, and a rolling log can have positive quota even when a new timestamp cannot fit `maxTotalLogEntries`. In those cases, consumption can throw `BackendCapacityException`, rather than return a normal denial. Retry delay is zero on acceptance; on quota denial it is the earliest time that the policy would allow the requested cost, with upward rounding. Neither duration nor a positive `remaining` value is a reservation or a guarantee of later acceptance. Native PHP round-trips of `RateLimitSnapshot` and `RateLimitResult` validate the exact field set, types and constructor invariants. `BucketKey` round-trips validate the canonical 64-character lowercase hexadecimal digest format; this does not authenticate the digest or prove its origin.

Namespaces and subject keys are case-sensitive byte strings of 1–1024 bytes. `BucketKey::from()` hashes a versioned prefix and length-prefixed components using SHA-256. Do not pass credentials or raw sensitive identifiers; derive an HMAC at the application boundary when confidentiality is needed. Every policy exposes an immutable `fingerprint` property containing the canonical lowercase SHA-256 digest of its algorithm version and parameters. It is calculated once at construction and reused by the backend to distinguish active configurations. Native PHP serialization of policies stores only their constructor parameters; deserialization validates those parameters and recomputes the fingerprint. Missing, extra or invalid fields (including an explicitly supplied fingerprint) are rejected. The earlier, unreleased serialized layout containing a fingerprint is not supported. This is not a storage wire format; never pass untrusted input to PHP `unserialize()`. A changed policy for the same active key throws `PolicyMismatchException`; use a deliberate namespace revision when a reset is intended. Expired records are absent.

## Failure semantics and bounds

Invalid input throws `InvalidArgumentException`. Normal quota denial is a result, not an exception. Runtime failures implement `Exception\RateLimiterExceptionInterface`: `UnsupportedPolicyException`, `PolicyMismatchException`, `ClockRegressionException`, `BackendCapacityException`, `InvalidStoredStateException`, `BackendFailureException` (known no-commit) and `IndeterminateOperationException` (consume/reset or the entire atomic batch may have committed; do not retry blindly). The core does not silently fail open or fall back to another backend. Accepted quota and the subsequent business operation are not a transaction.

The memory backend enforces three positive integer bounds: `maxKeys` (retained buckets), `maxLogEntries` (maximum entries per rolling-log policy), and `maxTotalLogEntries` (all physically retained rolling-log timestamp entries; default 100,000). It rejects unsupported per-policy configurations before consuming. A normal quota denial, inspection, or an accepted operation at an already recorded millisecond requires no new log entry. An accepted operation requiring a new timestamp first prunes the addressed log and, under global entry pressure, reclaims one fully expired log if available. Otherwise it prunes the expired prefix of one still-active log whose oldest retained timestamp expires earliest. If no expired log entries exist, it throws `BackendCapacityException` without debiting quota. Foreign-log reclamation uses that log's own window and never changes its full-recovery deadline. Fixed windows and token buckets do not consume the rolling-log entry budget.

The backend never evicts active quota. If stored observation/expiry timestamps are outside the supported range or contradict the current observation, a due expiry index references a missing, wrong-kind or still-active bucket, or reclamation does not free capacity, the backend fails with `InvalidStoredStateException` instead of silently restoring quota or looping. Timestamp bounds are checked before expiry decisions and arithmetic, including foreign-log reclamation. Active scalar records also validate stored quota bounds and policy-specific deadline consistency before planning. Continuous and aligned-counter transitions then reuse the validated deadline, avoiding redundant recovery calculations when no debit is planned. Active rolling journals validate their count, aggregate usage and endpoint timestamps in one internal constant-time metadata check, and compare the saved window with the requested policy before pruning. The unchanged-journal fast path needs no separate entry-count read or expiration call. Foreign reclamation verifies that the oldest entry is due without performing a full journal scan. These local integrity checks are not a full reconstruction of every possible internal history or a complete arbitrary-memory-corruption detector. Such an exception indicates an internal invariant violation; discard the affected backend and investigate rather than treating it as a quota denial. Under key pressure it reclaims one earliest expired bucket if available, and otherwise refuses insertion. Two disjoint indexed minimum heaps (rolling logs and other policies) together hold exactly one full-expiry deadline per retained key. A third heap holds one oldest-entry deadline per retained rolling log, with no stale copies. Under entry pressure, selecting a log to prune requires no scan of the keys. Checking for an expired record is O(1); insertion, deadline changes and removal are O(log n) worst case, with O(1) updates when the deadline is unchanged. Heap repairs move displaced entries once and fill the final slot instead of swapping at each level. Accepted commits reuse the journal-entry admission decision and avoid index updates for unchanged deadlines. Expiry is lazy; simultaneous expiry does not require a bulk sweep. The indexes use additional O(maxKeys) memory. When an index or the record table becomes empty, its PHP array storage is released. Explicit maintenance also compacts a nonempty table whose peak occupancy since its last rebuild was at least 1024 entries and whose current occupancy has fallen to at most one quarter of that peak. The rebuild preserves all live records and heap positions; it is not performed in ordinary consume/inspect/reset paths. The PHP allocator may retain released pages for reuse rather than immediately returning them to the operating system. For long-lived workers call `$backend->pruneExpired(128)` periodically to reclaim at most 128 fully expired buckets, using a single clock observation; it returns the number removed and never clears active quota. This is a concrete backend maintenance method, not a required distributed adapter operation. A bucket may contain many entries, and sparse-table compaction can scan/copy previously allocated tables even when no expired bucket is removed. Thus a bucket count is not a strict CPU-time budget. Compaction can also temporarily allocate a replacement table; reserve memory headroom and schedule maintenance off latency-sensitive request paths. Entry limits are not byte limits: configure all three bounds for the actual PHP memory limit, allocator and other application allocations. It rejects reentrant/overlapping operations and retains a backend-wide time high-water mark, including inspection. Accepted consumption alone extends logical expiry; expired data may be physically pruned later. Time is sampled once per operation, truncated to Unix milliseconds. For a `DateTimeImmutable` subclass, the backend uses its native instant rather than custom formatting or timestamp accessor overrides. Time and policy values are bounded by 2^52−1; `capacity * refillPeriodMilliseconds` (token bucket/GCRA), `capacity * windowMilliseconds` and `2 * windowMilliseconds` (sliding counter), and `now + maximum recovery horizon` must fit that range. Negative instants and invalid clock results are rejected.

## Adapter requirements

Implement linearizable per-key consume/inspect/reset within the backend's documented lifetime and consistency domain. The authoritative time sample and read/modify/write belong to that same operation boundary. A generic cache get/save pair is insufficient. Use `$policy->fingerprint` instead of reconstructing it in each PHP adapter. For non-PHP implementations or wire-format checks, its value is SHA-256 of `v1|fixed-window|C|W`, `v1|sliding-window-log|C|W`, `v1|sliding-window-counter|C|W`, `v1|token-bucket|C|R|P`, or `v1|gcra|C|R|P` with canonical decimal integers. The key digest is SHA-256 of `componenta/rl-key/v1` followed by NUL, then each component's 4-byte unsigned big-endian length and exact bytes. See the [design specification](docs/design.md) for formulas and conformance requirements. Backends may reject unsupported policies; never silently change algorithms or restore corrupt quota. Multi-key all-or-nothing consumption is an optional AtomicMultiBucketBackendInterface capability, separate from the mandatory single-key contract. The reusable `tests/BackendConformance.php` scenario suite exercises direct backend contracts without accessing implementation state. Adapter development can reuse it with a fixture supplying an isolated backend and a controllable authoritative clock. Call `BackendConformance::run()` for the required single-bucket contract and `BackendConformance::runAtomic()` for the optional multi-bucket capability (including mixed-policy retry boundaries, input order, policy mismatch and single/batch interoperability). The atomic fixture must place all test buckets in one supported consistency domain. It complements (not replaces) backend-specific concurrency, persistence, failure and integration tests.

## Development

```sh
composer install
composer test
composer analyse
composer test:standalone
composer test:memory     # isolated checks for storage release and the default log budget
composer test:coverage   # Xdebug/PCOV required
composer test:mutation   # Xdebug/PCOV required
composer bench                      # single policies and accepted/denied batches (1–128 charges)
php tools/bench-pressure.php  # standalone capacity/rolling-log hot paths
php tools/bench-log-retry.php # weighted denial with a long active log
php tools/bench-composite.php /path/to/baseline-checkout # paired accepted/denied batch comparison
php tools/bench-expiry-index.php # direct heap insertion, refresh and removal
php tools/bench-expiry-churn.php # staggered expiration at capacity
php tools/bench-bulk-expiry.php # partial expiration of a large active log
php tools/bench-log-churn.php   # steady-state queue maintenance, latency and memory
php tools/bench-store-drain.php # retained memory after full bucket cleanup and refill
php tools/bench-policy-identity.php # repeated operations with reused policies
```

The same deterministic contract scenarios and model comparisons run via Pest and an autonomous PHP runner. Pest fails on reported test issues, and the standalone runner treats unsuppressed PHP diagnostics as failures even if caught by code under test. Correct return values alone cannot hide warnings or notices. The autonomous runner uses the installed PSR-20 contract if available; otherwise a test-only equivalent interface permits execution without Composer. The isolated memory regression check warms a separate instance, fills and drains the same index/backend twice, and compares retained PHP allocations with the measured growth using a tolerant relative bound. It checks full drainage of individual and mixed-policy atomic workloads, not process RSS. A separate sparse-memory regression check retains a small live suffix after a large fill, verifies memory reclamation during explicit maintenance after resets or expiry, and confirms that every surviving quota and heap deadline is unchanged. It also checks sampled live PHP allocations during sustained fixed-occupancy index/backend turnover followed by compaction; the bound allows normal PHP hash-table growth and does not guarantee process RSS or transient allocation peaks. A second isolated check fills the default 100,000-entry log budget, verifies exact-bound rejection without quota debit for single and atomic operations, same-millisecond coalescing, aggregate admission after expiry and recovery after reset. These resource checks do not run inside each mutation test. PHPStan, coverage, mutation and phpbench are separate checks. CI is configured for PHP 8.4 and 8.5. Coverage and mutation thresholds are targets, not a claim that the current build has achieved them.

MIT.
