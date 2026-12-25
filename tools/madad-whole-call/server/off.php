<?php

declare(strict_types=1);

// Somebody in the office switches the captioned calls off for everybody, while one is running.

use App\Services\InterfaceFlags;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;

/** @var Application $app */
$app = require __DIR__.'/start.php';
$app->make(Kernel::class)->bootstrap();
$app->make(InterfaceFlags::class)->set('md_window', false, 0, [], [], 'off');
echo json_encode(['off' => 'md_window'], JSON_THROW_ON_ERROR), "\n";
