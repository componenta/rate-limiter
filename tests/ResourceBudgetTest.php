<?php

declare(strict_types=1);

use Componenta\RateLimiter\Tests\ResourceBudgetScenarios;

it('bounds all retained rolling-log entries without debiting failed admissions', fn () => ResourceBudgetScenarios::budget());
it('reclaims expired log entries under mixed key and entry pressure', fn () => ResourceBudgetScenarios::reclamation());
it('performs bounded cleanup with authoritative time and preserves active quota', fn () => ResourceBudgetScenarios::cleanup());

it('compacts sparse tables only during maintenance at exact independent occupancy thresholds', fn () => ResourceBudgetScenarios::sparseMaintenance());

it('respects the minimum maintenance peak at 1023, 1024 and 1025 buckets', fn () => ResourceBudgetScenarios::smallPeakBoundary());
it('reclaims the actual record table to near fresh-backend allocation while retaining live quotas', fn () => ResourceBudgetScenarios::physicalRecordCompaction());
