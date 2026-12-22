<?php

declare(strict_types=1);

// The tests' bootstrap (phpunit.xml): only on the locked packages (tests/vendor-lock.php), then the autoloader.
require __DIR__.'/vendor-lock.php';
require __DIR__.'/../vendor/autoload.php';
