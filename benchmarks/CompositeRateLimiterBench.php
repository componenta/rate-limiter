<?php

declare(strict_types=1);

namespace Componenta\RateLimiter\Benchmarks;

use Componenta\RateLimiter\Backend\InMemoryBackend;
use Componenta\RateLimiter\Policy\{FixedWindowPolicy, GcraPolicy, SlidingWindowCounterPolicy, SlidingWindowLogPolicy, TokenBucketPolicy};
use Componenta\RateLimiter\{CompositeRateLimiter, RateLimitCharge};
use Componenta\RateLimiter\Tests\TestClock;
use PhpBench\Attributes as Bench;

#[Bench\BeforeMethods('setUp')]
#[Bench\Revs(1000)]
#[Bench\Iterations(5)]
#[Bench\Warmup(100)]
final class CompositeRateLimiterBench
{
    private TestClock $clock;
    private CompositeRateLimiter $limiter;
    /** @var non-empty-list<RateLimitCharge> */
    private array $charges;

    /** @return iterable<string, array{size: int, denied: bool, denyAt: int}> */
    public function provideBatches(): iterable
    {
        foreach ([1, 8, 32, 128] as $size) {
            yield 'accepted-' . $size => ['size' => $size, 'denied' => false, 'denyAt' => -1];
            yield 'denied-' . $size => ['size' => $size, 'denied' => true, 'denyAt' => $size - 1];
            if ($size > 1) {
                yield 'denied-first-' . $size => ['size' => $size, 'denied' => true, 'denyAt' => 0];
                yield 'denied-middle-' . $size => ['size' => $size, 'denied' => true, 'denyAt' => intdiv($size, 2)];
            }
        }
    }

    /** @param array{size: int, denied: bool, denyAt: int} $params */
    public function setUp(array $params): void
    {
        $this->clock = new TestClock();
        $backend = new InMemoryBackend($this->clock, 128, 2000, 100_000, 128);
        $this->limiter = new CompositeRateLimiter($backend);
        $this->charges = [];
        // Enough quota for the warmup and measured iterations even when all
        // operations are at successive milliseconds. Prebuild identities.
        $policies = [
            new FixedWindowPolicy(20_000, 1000),
            new SlidingWindowLogPolicy(20_000, 1000),
            new SlidingWindowCounterPolicy(20_000, 1000),
            new TokenBucketPolicy(20_000, 1000, 1000),
            new GcraPolicy(20_000, 1000, 1000),
        ];
        for ($i = 0; $i < $params['size']; ++$i) {
            $policy = $params['denied'] && $i === $params['denyAt']
                ? new FixedWindowPolicy(1, 1_000_000_000)
                : $policies[$i % 5];
            $charge = RateLimitCharge::from('composite-bench', (string) $i, $policy);
            $this->charges[] = $charge;
            if ($params['denied'] && $i === $params['denyAt']) {
                $backend->consume($charge->key, $policy, 1);
            }
        }
    }

    /** @param array{size: int, denied: bool, denyAt: int} $params */
    #[Bench\ParamProviders('provideBatches')]
    public function benchConsume(array $params): void
    {
        ++$this->clock->ms;
        $result = $this->limiter->consume(...$this->charges);
        if ($result->accepted === $params['denied']) {
            throw new \LogicException('Benchmark left its intended admission path.');
        }
    }
}
