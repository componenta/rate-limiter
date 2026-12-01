<?php

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/TestClock.php';
require __DIR__ . '/Scenarios.php';

$count = \Componenta\RateLimiter\Tests\Scenarios::run();
echo "OK: {$count} assertions\n";
