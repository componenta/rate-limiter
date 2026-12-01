<?php

declare(strict_types=1);

use Componenta\RateLimiter\Tests\CompositeScenarios;

it('commits weighted multi-bucket decisions atomically under mixed policies and capacity pressure', fn () => CompositeScenarios::run());
