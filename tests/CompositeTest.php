<?php

declare(strict_types=1);

use Componenta\RateLimiter\Tests\CompositeScenarios;

it('preserves every quota on atomic denial and validates mixed failures', fn () => CompositeScenarios::atomicDecisions());
it('enforces combined key and log-entry admission budgets', fn () => CompositeScenarios::capacity());
it('honors batch size and exact authoritative time boundaries', fn () => CompositeScenarios::batchBoundaries());
it('drains and refills all policy indexes under atomic load', fn () => CompositeScenarios::drainAndRefill());
it('rejects overlapping atomic operations', fn () => CompositeScenarios::reentrancy());
it('matches the deterministic atomic operation model', fn () => CompositeScenarios::model());
it('validates and delegates atomic batch values and exceptions', fn () => CompositeScenarios::valuesAndDelegation());
it('rejects invalid serialized batch and composite result objects', fn () => CompositeScenarios::serialization());

it('evaluates every policy after early, middle and late atomic denials without spending quota', fn () => CompositeScenarios::denialPositions());

it('preserves planned entry counts and unchanged or extended expiry deadlines on commit', fn () => CompositeScenarios::committedDeadlines());

it('rejects constructor-bypassed invalid charges before observing time or spending any quota', fn () => CompositeScenarios::defensiveAdmission());
