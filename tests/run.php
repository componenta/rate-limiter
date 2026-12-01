<?php

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/TestClock.php';
require __DIR__ . '/Scenarios.php';
require __DIR__ . '/WeightedLogScenarios.php';

$count = \Componenta\RateLimiter\Tests\Scenarios::run() + \Componenta\RateLimiter\Tests\WeightedLogScenarios::run();
echo "OK: {$count} assertions\n";
