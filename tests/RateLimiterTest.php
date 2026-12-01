<?php

declare(strict_types=1);

use Componenta\RateLimiter\Tests\Scenarios;

it('enforces weighted fixed windows', static fn () => Scenarios::fixed());
it('refills fractional token buckets exactly', static fn () => Scenarios::token());
it('enforces exact weighted rolling windows', static fn () => Scenarios::sliding());
it('isolates identities, rejects invalid operations and bounds storage', static fn () => Scenarios::boundaries());
it('handles extreme arithmetic, overlap and invalid result states', static fn () => Scenarios::advanced());
it('matches independent deterministic models', static fn () => Scenarios::models());
it('preserves active quota under capacity pressure and reclaims earlier expirations', static fn () => Scenarios::pressure());
it('honors direct backend contracts and immutable result snapshots', static fn () => Scenarios::contractEdges());
it('matches mixed consume, inspect and reset traces across independent keys', static fn () => Scenarios::mixedModel());
it('matches an independent weighted-log oracle at extreme capacities and across prefix wraparound', static fn () => \Componenta\RateLimiter\Tests\WeightedLogScenarios::run());
it('reclaims only expired buckets under mixed policies and capacity pressure', static fn () => \Componenta\RateLimiter\Tests\ExpiryScenarios::run());
