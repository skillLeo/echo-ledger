<?php

declare(strict_types=1);

use App\Http\Controllers\Api\Madad\CallPackController;
use Illuminate\Support\Facades\Route;

Route::post('/calls/pack', CallPackController::class)->name('calls.pack');
