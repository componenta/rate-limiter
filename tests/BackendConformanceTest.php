<?php

declare(strict_types=1);

use Componenta\RateLimiter\Tests\BackendConformance;

it('honors the reusable atomic backend contract across all supported policies', fn () => BackendConformance::memory());

it('honors the reusable multi-bucket backend contract', fn () => BackendConformance::memoryAtomic());
