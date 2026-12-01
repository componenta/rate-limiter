<?php

declare(strict_types=1);

use Componenta\RateLimiter\Tests\Scenarios;

it('enforces weighted fixed windows', fn () => Scenarios::fixed());
it('refills fractional token buckets exactly', fn () => Scenarios::token());
it('enforces exact weighted rolling windows', fn () => Scenarios::sliding());
it('isolates identities, rejects invalid operations and bounds storage', fn () => Scenarios::boundaries());
it('handles extreme arithmetic, overlap and invalid result states', fn () => Scenarios::advanced());
it('matches independent deterministic models', fn () => Scenarios::models());
it('preserves active quota under capacity pressure and reclaims earlier expirations', fn () => Scenarios::pressure());
it('honors direct backend contracts and immutable result snapshots', fn () => Scenarios::contractEdges());
it('matches mixed consume, inspect and reset traces across independent keys', fn () => Scenarios::mixedModel());
it('matches an independent weighted-log oracle at extreme capacities and across prefix wraparound', fn () => \Componenta\RateLimiter\Tests\WeightedLogScenarios::run());
it('reclaims only expired buckets under mixed policies and capacity pressure', fn () => \Componenta\RateLimiter\Tests\ExpiryScenarios::run());
