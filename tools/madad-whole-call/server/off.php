<?php

declare(strict_types=1);

// Somebody in the office switches Madad in calls off for everybody, while one is running (MM-14d).

use App\Models\User;
use App\Services\Madad\CallSwitch;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;

/** @var Application $app */
$app = require __DIR__.'/start.php';
$app->make(Kernel::class)->bootstrap();
$app->make(CallSwitch::class)->set(false, User::query()->value('id'));
echo json_encode(['on' => $app->make(CallSwitch::class)->on()], JSON_THROW_ON_ERROR), "\n";
