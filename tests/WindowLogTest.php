<?php

declare(strict_types=1);

use Componenta\RateLimiter\Tests\WindowLogScenarios;

it('expires short and large weighted prefixes exactly across wraparound and compaction', fn () => WindowLogScenarios::bulkExpiry());
it('reclaims exactly the expired entries from the global log budget', fn () => WindowLogScenarios::budgetAfterBulkExpiry());
it('expires exact live queue lengths at scan and compaction boundaries without invalid offsets', fn () => WindowLogScenarios::expiryBoundaries());

it('preserves weighted prefix deadlines through mixed expiry, coalescing and wraparound', fn () => WindowLogScenarios::weightedPrefixOracle());

it('keeps bounded physical journal storage and exact prefix indexes through repeated expiry', fn () => WindowLogScenarios::storageInvariants());
