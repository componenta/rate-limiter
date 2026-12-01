<?php

declare(strict_types=1);

namespace Componenta\RateLimiter\Benchmarks;

use Componenta\RateLimiter\Backend\InMemoryBackend;
use Componenta\RateLimiter\Policy\{FixedWindowPolicy, SlidingWindowLogPolicy, TokenBucketPolicy};
use Componenta\RateLimiter\RateLimiter;
use Componenta\RateLimiter\Tests\TestClock;
use PhpBench\Attributes as Bench;

#[Bench\BeforeMethods('setUp')]
#[Bench\Revs(1000)]
#[Bench\Iterations(5)]
#[Bench\Warmup(100)]
final class RateLimiterBench
{
    private TestClock $clock;
    private RateLimiter $fixed;
    private RateLimiter $sliding;
    private RateLimiter $token;

    public function setUp(): void
    {
        $this->clock = new TestClock();
        $backend = new InMemoryBackend($this->clock, 10, 1000);
        $this->fixed = new RateLimiter('fixed', new FixedWindowPolicy(1000, 1000), $backend);
        $this->sliding = new RateLimiter('sliding', new SlidingWindowLogPolicy(1000, 1000), $backend);
        $this->token = new RateLimiter('token', new TokenBucketPolicy(1000, 1000, 1000), $backend);
    }

    public function benchFixed(): void
    {
        ++$this->clock->ms;
        $this->fixed->consume('subject');
    }

    public function benchSliding(): void
    {
        ++$this->clock->ms;
        $this->sliding->consume('subject');
    }

    public function benchToken(): void
    {
        ++$this->clock->ms;
        $this->token->consume('subject');
    }
}
