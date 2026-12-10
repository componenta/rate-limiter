# Componenta Rate Limiter — design specification

**Status:** original design specification, amended with the extended-policy semantics below. The core implementation follows these contracts; README and executable tests describe current capabilities. Redis, Cycle and HTTP integration are separate scopes. The local-file fixed-window backend is being consolidated into the core on the unification branch; release approval remains separate.

## Objective and scope

Provide a framework-independent, non-blocking, weighted rate-limiting library for API calls, authentication attempts, background jobs and other resource consumption. A successful consume must debit quota exactly once at the backend's atomic operation boundary; a normal denial must not debit quota. The core supports fixed windows, exact sliding-window logs, continuously replenished token buckets, approximate sliding-window counters and GCRA, with a bounded in-process reference backend, read-only inspection, explicit per-key reset and optional atomic multi-bucket consumption. The caller owns identity selection, the work performed after acceptance, and the reaction to infrastructure failures.

Non-goals for v1: asynchronous or blocking waiting, future reservations, refunds, exact-once business execution, concurrency/semaphore limits, persistent cache integration, automatic fallback and calendar windows. These are independent capabilities, not promised by the base API.

## Evidence and proposed constraints

- The GitHub repository `componenta/rate-limiter` was discovered with size 0 and default branch `main`; its README was not available. No existing public API needs to be preserved on that evidence.
- `componenta/clock` and `componenta/idempotency` currently declare PHP `^8.4` and PSR-20. Adopt PHP `^8.4`, 64-bit runtime, `psr/clock:^1.0`, PSR-4 `Componenta\\RateLimiter\\`, and MIT (proposed). No mandatory Componenta implementation, DI, Redis, cache, lock, HTTP or ORM dependency in the core. Declare and test supported PHP 8.4 and 8.5 releases.
- Adopt integer milliseconds, byte-exact identifiers, positive integer costs, immutable value/config objects, strict types and explicit constructor dependencies. All policy arithmetic is portable to a conservative exact binary64 integer range for a future Redis Lua adapter.
- Repository and external sources: [clock manifest](https://github.com/componenta/clock/blob/main/composer.json), [idempotency manifest](https://github.com/componenta/idempotency/blob/main/composer.json), [PSR-20](https://www.php-fig.org/psr/psr-20/), [Symfony](https://symfony.com/doc/current/rate_limiter.html), [Laravel](https://laravel.com/framework/docs/rate-limiting), [Go rate](https://pkg.go.dev/golang.org/x/time/rate), [Bucket4j](https://bucket4j.com/8.16.0/toc.html), [Redis algorithm comparison](https://redis.io/learn/howtos/ratelimiting/), [Redis scripting](https://redis.io/docs/latest/interact/programmability/eval-intro/), [Redis Cluster](https://redis.io/docs/latest/operate/oss_and_stack/reference/cluster-spec/), [PHP integer behavior](https://www.php.net/manual/en/language.types.integer.php).
- Design guidance: [Design Software Interfaces v1.1.1](https://github.com/Shelamkoff/design-software-interfaces/blob/master/skills/design-software-interfaces/SKILL.md), [PHP Best Practices](https://github.com/AsyrafHussin/agent-skills/blob/main/skills/php-best-practices/SKILL.md), [TDD](https://github.com/mattpocock/skills/blob/main/skills/engineering/tdd/SKILL.md), [Pest datasets](https://pestphp.com/docs/datasets), [Pest mutation testing](https://pestphp.com/docs/mutation-testing). The particular private/local testing skill was not available; public Pest documentation supplies testing guidance instead. No production code or tests were written during the design phase.

## Architecture and ownership

The consumer-facing limiter is configured with exactly one immutable policy and namespace and does not retain a per-request subject. Its atomic backend is replaceable. The backend owns authoritative state, time, expiry and the entire check/debit operation. The core's in-memory backend uses pure internal algorithms with no I/O. A remote backend may implement equivalent transitions locally to its storage, rather than executing PHP callbacks remotely. No generic get/save storage interface is part of the rate-limiting API. A closed union of built-in policy values is intentional: it avoids claiming arbitrary PHP strategies can execute on every remote backend. Custom algorithms can implement the consumer-facing limiter interface; future standardized policies require conformance across supporting backends.

## Public contracts (proposed signatures, not production code)

```php
interface RateLimiterInterface
{
    public function consume(string $key, int $cost = 1): RateLimitResult;
}

interface InspectableRateLimiterInterface
{
    public function inspect(string $key): RateLimitSnapshot;
}

interface ResettableRateLimiterInterface
{
    public function reset(string $key): void;
}

final readonly class RateLimiter implements
    RateLimiterInterface, InspectableRateLimiterInterface, ResettableRateLimiterInterface
{
    public function __construct(
        string $namespace,
        FixedWindowPolicy|SlidingWindowCounterPolicy|SlidingWindowLogPolicy|TokenBucketPolicy|GcraPolicy $policy,
        RateLimitBackendInterface $backend,
    ) { /* signature only */ }
    // Implements all three interfaces.
}
```

The policies are final immutable concrete values with validated public readonly fields:

```text
FixedWindowPolicy(int capacity, int windowMilliseconds)
SlidingWindowLogPolicy(int capacity, int windowMilliseconds)
TokenBucketPolicy(int capacity, int refillTokens, int refillPeriodMilliseconds)
SlidingWindowCounterPolicy(int capacity, int windowMilliseconds)
GcraPolicy(int capacity, int refillTokens, int refillPeriodMilliseconds)
RateLimitSnapshot(int limit, int remaining, int resetAfterMilliseconds)
RateLimitResult(bool accepted, RateLimitSnapshot snapshot, int retryAfterMilliseconds)
BucketKey::from(string namespace, string key): BucketKey
```

All durations are nonnegative in results and strictly positive in policies. A result represents the state immediately after the atomic decision: `limit` is capacity; `remaining` is the maximum whole units permitted by the bucket policy at that same evaluation time, independent of backend resource-admission limits; `resetAfterMilliseconds` is the earliest delay until full quota in the absence of subsequent consumption; `retryAfterMilliseconds` is zero on success, otherwise the earliest delay at which that particular cost is permitted by the policy if no other operations intervene and time progresses normally. On denial it is strictly positive and no greater than the full-reset delay. A full snapshot has reset delay zero, and vice versa. A result is neither a reservation nor a promise about a later request. A positive remaining quota (including a full snapshot for an absent key) does not establish that the backend can allocate a bucket or log entry; capacity exhaustion is reported separately as a backend failure, not a normal quota denial. Construction validates representable result invariants and never exposes mutable storage state. Native PHP round-trips of snapshots and results preserve their public-field layout and revalidate the exact field set, types and constructor invariants. `inspect` returns a snapshot, not an authorization; `reset` is an explicit trusted operation, idempotent on an absent bucket.

Cost must be between 1 and the configured capacity inclusive; a cost that can never fit is invalid input, not a temporary denial. Validate before state changes or I/O when possible. Ordinary denial is a normal result. `consume` never waits for quota or executes caller work.

### Backend extension boundary

```php
interface RateLimitBackendInterface
{
    public function consume(
        BucketKey $key,
        FixedWindowPolicy|SlidingWindowCounterPolicy|SlidingWindowLogPolicy|TokenBucketPolicy|GcraPolicy $policy,
        int $cost,
    ): RateLimitResult;

    public function inspect(
        BucketKey $key,
        FixedWindowPolicy|SlidingWindowCounterPolicy|SlidingWindowLogPolicy|TokenBucketPolicy|GcraPolicy $policy,
    ): RateLimitSnapshot;

    public function reset(
        BucketKey $key,
        FixedWindowPolicy|SlidingWindowCounterPolicy|SlidingWindowLogPolicy|TokenBucketPolicy|GcraPolicy $policy,
    ): void;
}
```

A conforming backend provides linearizable per-bucket operations inside its documented consistency and lifetime domain. It validates direct calls too, returns only committed decisions, never silently substitutes an algorithm, and rejects configurations beyond explicitly documented operational capabilities. Inspection does not spend quota, reserve quota, create a bucket, or extend expiry. Reset removes the specific bucket only. An explicit reset racing with consumption is ordered like any other operation, and may deliberately erase preceding consumption. The required single-bucket contract does not promise multi-key atomicity; the optional atomic capability is specified separately. Durability across backend failures is not implicit.

`InMemoryBackend(ClockInterface $clock, int $maxKeys, int $maxLogEntries, int $maxTotalLogEntries = 100_000, int $maxBatchSize = 128)` is a concrete reference implementation. All bounds are positive integers. The backend owns the clock and its memory. Native PHP serialization and deserialization of this live backend are unsupported and throw `LogicException`; a containing object cannot serialize it transitively. A durable quota representation must be implemented by a storage backend, not by serializing live process state. It is not a shared PHP-FPM, multi-worker or multi-host rate limiter. No explicit suspension or user callback occurs within a transition after clock acquisition; use is single-process, non-reentrant. The consistency domain excludes asynchronous interruption of a state transition by throwing signal handlers, fatal errors or forced termination. Do not continue using interrupted live state. It rejects a sliding-log policy if `min(capacity, windowMilliseconds) > maxLogEntries`. On inserting a new active bucket at capacity, reclaim one expired entry if available; otherwise raise `BackendCapacityException`. Maintain two disjoint indexed minimum heaps (rolling logs and other policies) with exactly one full-expiry deadline per retained bucket in total. A third indexed minimum heap holds exactly one deadline for the oldest retained timestamp in each live rolling log. Check the global minimum in O(1), and insert, remove or update a deadline in O(log n) worst case (unchanged deadline O(1)). The indexes require O(maxKeys) additional memory and cannot accumulate stale entries. Release the PHP arrays backing each index when its last entry is removed, and release the record table when the last bucket is removed. Partially populated tables may retain allocated capacity; this does not change logical quota or the time high-water mark. Track the exact number of physically retained rolling-log timestamp entries, including entries not yet pruned. If an accepted operation would add a timestamp, first prune expired entries of the addressed log. Under global entry pressure reclaim one fully expired log, or, if none exists, the expired prefix of one still-active log selected by its earliest oldest-entry deadline. Derive the foreign log's window from its own committed last-acceptance and full-expiry timestamps. Update the oldest-entry deadline after prefix reclamation and remove it when forgetting the bucket. No global scan is necessary, and one selected log suffices to admit one timestamp. If there are no expired log entries, throw BackendCapacityException without debiting quota. Denials and same-millisecond coalescing require no new entry. Ordinary policies consume no log budget. Reclaiming only the space needed avoids bulk cleanup on simultaneous expiry. Never evict active quota or silently allow a request. Validate all due full-expiry heads for record existence, index ownership and actual expiration before selecting a bucket, validate foreign log candidates before pruning, and require reclamation loops to make progress. Inconsistent index/state combinations are internal invariant violations reported through InvalidStoredStateException; the backend must not silently restore quota or loop. Discard a backend reporting such corruption. No unbounded global key map. Cleanup may be lazy; `maxKeys` and `maxTotalLogEntries` bound retained buckets and rolling-log timestamp entries, respectively, and expiry checking for the addressed key occurs on each operation. Explicit `pruneExpired(int $maxBuckets): int` samples authoritative time once and reclaims at most that many fully expired buckets in earliest-deadline order. It returns the number removed; it cannot clear active quota. These are count bounds, not byte or latency guarantees. In a rolling log, short expired prefixes are scanned and larger prefixes located by binary search; release their total weight with one modular-prefix subtraction. Native array slicing compacts the surviving suffix when the discarded index prefix is at least as large as the suffix, preserving amortized cleanup complexity.

### Identity and policy changes

Namespace and subject key are nonempty byte strings, each at most 1024 bytes (proposed protective bound). No trimming, case normalization or implicit global/anonymous key. Use explicitly selected names such as `api:v1` and `global`. The canonical bucket identifier is lowercase SHA-256 of `"componenta/rl-key/v1\\0"` (actual NUL terminator), followed by each component as 4-byte unsigned big-endian byte length and exact bytes. Keep raw key and credentials out of backend state/logging. SHA-256 is pseudonymization, not protection from dictionary attacks; callers requiring confidentiality must derive subjects using an application-controlled keyed HMAC. `BucketKey` exposes only the digest as a readonly value. Native PHP restoration validates the exact single-field layout and canonical lowercase hexadecimal digest syntax; it does not authenticate the digest or prove its origin. The backend may add a deployment-specific key prefix, but equivalent configurations must share identity.

Each concrete policy exposes an immutable `fingerprint` property, calculated once at construction. PHP backends use this property directly to avoid divergent implementations of the identity protocol. Persist this versioned policy fingerprint from algorithm identifier and canonical decimal integers (e.g. `v1|fixed-window|5|60000`, `v1|sliding-window-log|5|60000`, `v1|token-bucket|10|3|1000`, hashed with SHA-256). On an active record with a different fingerprint, reject consume, inspect and reset with `PolicyMismatchException` without mutation. Determine logical expiry from stored metadata before comparing fingerprints; expired records are absent. Do not silently reset an active quota on a config change. A deliberate namespace revision creates a new independent quota; the application must plan this reset. Migration of live state between policies is outside v1. The digest is a stable storage-protocol value, not a bucket key; PHP object serialization is not a storage wire format. The built-in policies support native PHP round-trips of constructor parameters only. Deserialization requires the exact set of integer parameters, applies the constructor range and product checks, and recomputes the fingerprint. It rejects missing, additional or invalid parameters, including a stored fingerprint. The earlier unreleased layout containing the derived fingerprint is not supported. This is an invariant safeguard, not a safe decoder for untrusted input. Canonical digest vectors derived independently from the PHP implementation are included in the contract tests.

### Failure taxonomy

- `InvalidArgumentException`: invalid configuration, key or cost; no debit. Runtime type errors remain standard PHP errors.
- `UnsupportedPolicyException`: backend does not support requested policy/configuration; no debit.
- `PolicyMismatchException`: active state belongs to another configuration; no debit.
- `ClockRegressionException`: observed time is earlier than the applicable stored time/high-water mark; no debit.
- `BackendCapacityException`: backend's safe capacity exhausted; no debit.
- `InvalidStoredStateException`: corrupted or unsupported persisted representation; no silent reset/debit.
- `BackendFailureException`: known no-commit infrastructure failure.
- `IndeterminateOperationException`: a consume/reset may have committed but confirmation was lost; do not retry automatically. A repeated consume is a new charge, not idempotent.

All package runtime exceptions implement a common `RateLimiterExceptionInterface extends Throwable`; standard invalid-argument/type failures are separate. Backend errors are never mapped to normal quota denial. The caller may define fail-open/closed explicitly outside the core. No `catch (Throwable) { return allowed; }` behavior, hidden fallback or refund. No claim that debit and subsequent business work are atomic.

## State and temporal semantics

Time is one authoritative sample per atomic operation. Memory uses PSR-20 converted to integer Unix milliseconds by checked seconds multiplication plus truncated fractional milliseconds; a `DateTimeImmutable` subclass is normalized to its native instant before extracting time, without relying on overridden accessors; remote stores should use authoritative server time inside the transaction/script. Do not accept per-request client timestamps or mix application clocks across machines. The supported time and arithmetic range is `0..M`, `M = 2^52 - 1 = 4503599627370495`; require a 64-bit PHP runtime. Reject invalid times and a clock value for which adding the policy's maximum recovery horizon could exceed M. A memory backend retains a backend-wide time high-water mark, rejecting backward movement before applying any state changes, including cleanup. Distributed adapters must at least reject regression against the last committed timestamp on existing state; guarantees assume a stable authoritative clock, retained state, and no data-loss/failover event. Unbounded forward jumps are not an accurate elapsed-time measure; operational clock discipline is required.

All integer policy parameters lie in `1..M`. Token bucket and GCRA additionally require `capacity * refillPeriodMilliseconds <= M`, checked before multiplication via integer division. Sliding-window counter additionally requires `capacity * windowMilliseconds <= M` and `2 * windowMilliseconds <= M`. No floats, calendar intervals or arithmetic that first overflows and then casts back. Use `intdiv`, remainders, and guarded products. For nonnegative `a` and positive `b`, `ceilDiv(a,b) = intdiv(a,b) + (a % b !== 0 ? 1 : 0)`. Remote Lua implementation must verify exactness at range boundaries and may narrow configuration limits explicitly.

State has a version, policy fingerprint, last committed observation, logical expiry and policy-specific payload. Logical expiry is the earliest instant when state is equivalent to an unused, full bucket. Only accepted consumes must persist new quota state. Denials and inspection may calculate effective state without writing; cleanup of already expired state is permitted. Denials never prolong logical expiry. After expiry, the state is absent even if physical cleanup is delayed. No early removal/eviction of active state. A reset removes state and intentionally restores full quota. Time intervals have half-open boundaries.

### Fixed window

A window starts at the first accepted event after absence/expiry/reset; duration W milliseconds. For live state `(start, used)`, all requests with `start <= t < start+W` share quota C. At `t >= start+W`, the state is expired and starts a fresh window only on acceptance. Accept iff `cost <= C-used`; debit exactly cost on acceptance. Avoid overflow by comparing remaining first. `remaining=C-used` after the decision. For live non-full state, full-reset delay is `start+W-t`; for denial retry delay is the same. A fresh inspected bucket is full with delay zero. Worst-case burst at a window boundary can approach 2C units, intentionally not a strict rolling guarantee. Maximum recovery horizon W.

### Exact sliding-window log

At time t, accepted entries `(timestamp, cost)` with `t-W < timestamp <= t` are active. Expire entries at `timestamp+W <= t`. Maintain sorted timestamps and coalesce entries at the same millisecond by adding costs. Sum S of active costs is at most C. Accept iff `cost <= C-S`; append/merge accepted cost. For denial, compute `deficit=cost-(C-S)` and find the oldest prefix of active entries with cumulative cost at least deficit. Retry delay is the expiration of the last entry in that prefix minus t. Full-reset delay is the newest active timestamp plus W minus t, or zero when no entries remain. Only accepted entries are logged. Space is O(min(C,W)) entries, W measured in milliseconds. Use an indexed queue with running sum for local state, amortized efficient cleanup and constant-time same-millisecond tail coalescing. Store cumulative costs modulo 2^52 and the prefix immediately before the first active entry. Since total active cost is at most 2^52−1, modular distances from that base are exact and strictly increasing even across wraparound. Binary search the first distance at least the deficit in O(log n), after pruning expired entries. Compact indices when the removed prefix is at least as large as the live suffix, bounding index growth and retained array storage. No strict constant-time claim for an operation that expires entries. This is a local representation, not a required backend wire format. Maximum recovery horizon W.

### Continuous token bucket

Let C be capacity, R be refillTokens and P be refillPeriodMilliseconds. Initial balance is C tokens. Represent balance in integer credit units where one token costs P credits, maximum credit B=C*P, replenishment R credits per elapsed millisecond. A live state contains credit E and previous committed t0. Let d=t-t0. If `d >= ceilDiv(B-E,R)`, saturate to B without computing the possibly huge product. Otherwise update `E'=E+d*R`, which is strictly below B and exact. Accept iff `cost*P <= E'`; on acceptance subtract cost*P. On denial leave effective quota unchanged. The result uses effective post-decision credit F: `remaining=intdiv(F,P)`, `resetAfterMilliseconds=ceilDiv(B-F,R)`, and on denial `retryAfterMilliseconds=ceilDiv(cost*P-F,R)`. Never round away fractional credit across frequent requests, never accumulate surplus while full, and never permit negative credit. Maximum recovery horizon `ceilDiv(B,R)`. Fixed/token per-bucket state and algorithmic transitions are O(1); the in-memory expiry index has the separate maintenance costs described above. A bucket with burst C and refill rate R/P does not enforce C requests in every sliding P-length interval.

## Integration directions (not v1 production slices)

- Redis: a separate `componenta/rate-limiter-redis` package. Prefer one atomic script on the primary and server-side time. Use stable script source, cache recovery only for a proven `NOSCRIPT`, explicit key(s) and consistent TTL; never retry an ambiguous response. For initial design, a single encoded record with one final atomic write (`SET` with expiration, where available) avoids partial multi-command changes; exact logs require a documented cardinality/latency bound. Redis scripts do not provide general rollback for runtime errors. Avoid replica reads and early eviction; async replication/failover may lose acknowledged writes. Benchmark and verify Lua numeric conversion, TTL rounding, supported Redis/client versions and failure classification before claiming compatibility. No failover-proof global quota claim.
- Cycle: separate adapter; atomic database transaction, unique bucket identity, race-safe row creation, locking or proven CAS, database clock and transactional commit. Verify specific database/driver behavior before choosing SQL and migration. No claim that a generic ORM read-save sequence is atomic.
- File: only single shared local filesystem with a proven interprocess lock and crash-safe state replacement, if desired; consult Componenta's lock package before choosing a dependency. Do not remove/recreate lock files while a process may hold their inode. NFS/distributed semantics require independent proof.
- HTTP middleware: explicit key resolver, trusted proxy handling, HTTP 429 only for normal quota denial, `Retry-After` delay in integer seconds rounded up; no cache storage of 429. RFC 6585 §4 and RFC 9110 §10.2.3 govern these semantics. Current IETF RateLimit fields draft -12 is not a final RFC; version that optional feature separately. Backend failure normally maps to an appropriate service error, not 429. Application-level limiting is not a substitute for edge DDoS controls.
- Compound limits: the optional atomic multi-bucket backend capability is implemented in memory. Do not label a sequence of consume calls atomic, and do not simulate rollback with refund/reset. Implement the capability in another backend only when it can prove all-or-nothing behavior (SQL transaction, or Redis same-slot keys with appropriate failure semantics). Concurrency limiting, reservations, and wait/retry scheduling remain separate concerns.

## Verification and TDD slices

Test seams are the consumer interfaces, the backend conformance interface, and actual storage/clock boundaries. Use a deterministic PSR-20 clock, real reference backend, known literal vectors and independent mathematical oracles. No sleep in deterministic unit tests, no mocking internal algorithms, no assertions of private fields. Use Pest datasets, PHPStan maximum level, Composer validation, PHP 8.4/8.5 lint and a mutation score target of at least 90% on core code with justified equivalent mutants. Target at least 95% line coverage, with all correctness-critical branches exercised; numerical thresholds are proposed quality gates, not measured results. Benchmarks use phpbench with reproducible environment, warm-up, memory and latency distribution (not invented performance results).

| Slice | Test-first behavior and completion proof |
|---|---|
| 1 — fixed window | Start full; weighted acceptance and denial; exact W-1/W/W+1; retry/reset metadata, non-debit denial. Implement only first working public path, add cases incrementally. |
| 2 — identities and memory bound | Key and namespace isolation, binary identifiers and ambiguous concatenation, separate instances sharing backend, no early eviction, expiry/cleanup and full-store error. Validate no hidden reset on policy mismatch. |
| 3 — inspection and reset | Inspection non-mutating and non-allocating; full delay zero; explicit reset, absent reset, interleaved operations. Invalid input produces no state change. |
| 4 — token bucket | Full start, weighted debit, fractional accumulation, full saturation, exact retry, no drift under high-frequency traffic; compare deterministic random traces against an independent rational oracle. Verify maximum range and overflow guards. |
| 5 — exact rolling log | Window boundaries, equal timestamp aggregation, weighted expiration prefix, bounded log entries, long idle gaps; compare against an independent list-of-accepted-events oracle. |
| 6 — conformance and failure | Shared scenarios against all core algorithms, regression and timestamp bounds, injected clock failures, error taxonomy, corrupted-state behavior at persistence boundary where applicable. Verify no side effects on known failures and correct snapshots. |
| 7 — hardening | Run full suite, static analysis, coverage, mutation and phpbench; review public surface and ownership. Verify invariants against this specification and resolve missing, contradictory or unrequested behavior. |

Additional required tests: policy parameters zero/negative/oversized, cost zero/negative/above capacity, capacity one, exact equality at availability threshold, large gaps, same-timestamp contention, state expiry after denial, prefix collisions, and reset/inspect on mismatched policies. On each backend support boundary, verify invalid policy rejects before quota mutation. On future real shared adapters, run concurrent workers against the same key with no refill during the measured window: exactly C unit-cost successes from N>=C attempts; mixed weighted attempts must never exceed C accepted cost. Run concurrent distinct keys, reset/consume interleavings, timeout after commit and before commit, process restart, and TTL cleanup tests; validate persisted-state corruption, script cache loss and failover limits. Use bounded, synchronized integration scenarios, not tests that infer atomicity from a sequential mock.

Acceptance vectors (milliseconds, initially absent):

- Fixed C=3, W=1000: at t=100 cost=2 accepted remaining=1 reset=1000; at t=101 cost=2 denied remaining=1 retry=999; at t=1100 cost=3 accepted remaining=0 reset=1000.
- Exact log C=5, W=1000: at t=0 cost=2 accepted; t=300 cost=3 accepted; t=500 cost=4 denied, remaining=0, retry=800 and reset=800; t=1000 cost=2 accepted after expiration of the first entry, remaining=0, reset=1000; at t=1300 inspect returns remaining=3, reset=700.
- Token C=5,R=3,P=1000: t=0 cost=5 accepted remaining=0 reset=1667; t=333 cost=1 denied remaining=0 retry=1, reset=1334; t=334 cost=1 accepted remaining=0 (2 credits remain), reset=1666; t=667 cost=1 accepted remaining=0 (1 credit remains), reset=1667. Time to full is rounded upward, not truncated.

## Design verification already performed and limitations

Read available project manifests, design skill v1.1.1, implementation-specification guidance and public library/standard documentation. Executed a design-only numerical comparison: 100,000 token-bucket transitions against Python Fraction arithmetic, 100,000 random integer-division comparisons and 132,272 near-multiple division comparisons against binary64; all assertions passed. This is not a run of PHP production code, a Redis script or the package test suite. No repository commits, production implementation, adapter compatibility tests, measured benchmarks or release were performed during the design phase. The exact local testing skill was unavailable, so its specific instructions were not claimed. The proposed public API, bounds, version floor and deferred capabilities are design choices, not previously approved user requirements.


## Extended policies (implemented)

The closed policy union also accepts SlidingWindowCounterPolicy(C, W) and GcraPolicy(C, R, P). Their fingerprints are SHA-256 of canonical decimal parameters in v1|sliding-window-counter|C|W and v1|gcra|C|R|P respectively. Existing fingerprints are unchanged.

### Sliding-window counter

Use Unix-aligned windows of W milliseconds. At time t, let d = t mod W, b = W - d, p = previous accepted counter and c = current accepted counter. A one-window advance rotates c into p and clears c; advancing two or more windows clears both. Store counters at the last accepted observation. The estimated usage numerator is U = c*W + p*b, with denominator W. Accept cost k iff k*W <= C*W - U. Accepted costs increment c; inspection and denial do not. Remaining units are floor((C*W-U)/W) after the decision. For denied cost, deficit D = k*W-(C*W-U) > 0. If D <= p*b, retry after ceil(D/p) milliseconds; otherwise retry after b + ceil((D-p*b)/c). The relevant denominator is positive in each branch. Full recovery occurs after b+W if c is positive, b if only p is positive, otherwise zero. This is a conservative rounding of available *estimated* quota, not an exact rolling-window guarantee. Reject configurations with C*W or 2*W exceeding M, and observations with t+2*W exceeding M.

### GCRA

Let B=C*P, R=refillTokens. Represent theoretical arrival time as nonnegative scaled virtual-time lead L at last accepted observation, not an absolute scaled Unix timestamp. At elapsed d, recover to zero if d >= ceil(L/R), otherwise L becomes L-d*R. Cost k adds k*P to L if k*P <= B-L. Remaining units are floor((B-L)/P). Full recovery is ceil(L/R); denial retry is ceil((k*P-(B-L))/R). Store lead at acceptance and expire when it reaches zero. The same parameter and time horizon bounds as the token bucket apply. The identity differs even though the decisions are equivalent.


## Optional atomic batch capability (implemented)

RateLimitCharge holds a validated bucket identity, immutable policy and positive cost. RateLimitBatch is an ordered, nonempty list of distinct bucket charges. CompositeRateLimiterInterface::consume accepts a first charge and additional variadic charges; CompositeRateLimiter forwards one validated batch to AtomicMultiBucketBackendInterface::consumeMany. The latter is a separate capability, not a required method of RateLimitBackendInterface.

The backend performs a single linearizable operation with one authoritative time sample for all members. It validates policy support, all identities and batch size, then plans decisions without debit. Validation errors are not hidden by quota denials: every charge must be checked, even after an earlier denial. The batch-size bound applies to backend processing and does not limit the construction of application-supplied charge lists. On any quota denial the batch returns unchanged effective snapshots in input order and retry equal to the maximum individual denial delay. Without other operations, effective available quota is nondecreasing for each supported algorithm, so this is the earliest time at which every policy would allow its charge, independent of backend resource-admission limits. On unanimous acceptance, validate result and reserve aggregate key and entry capacity, then commit every charge exactly once. An infrastructure or capacity exception before commitment may physically prune expired entries but must not change live quota. An indeterminate operation concerns the entire batch, never an acknowledged partial success. Backend-specific guarantees remain scoped to the documented consistency domain; for example, Redis Cluster must reject unsupported cross-slot atomic operations.

The in-memory implementation plans sliding log changes without copying or appending live logs. Accepted log appends and index updates occur only after all quota decisions and resource checks. It limits batch length independently (maxBatchSize=128 by default) and reclaims only the expired keys/entries needed to fit the batch. It is still single-process, non-reentrant and not crash-durable.
