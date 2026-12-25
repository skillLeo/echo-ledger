<?php

declare(strict_types=1);

use App\Http\Controllers\Api\Madad\EngineKeysController;
use Illuminate\Support\Facades\Route;

Route::get('/engine-keys', EngineKeysController::class)->name('engine-keys');
