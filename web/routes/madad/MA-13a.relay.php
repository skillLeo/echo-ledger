<?php

declare(strict_types=1);

use App\Http\Controllers\Api\Madad\CallNumbersController;
use Illuminate\Support\Facades\Route;

Route::post('/calls/numbers', CallNumbersController::class)->name('calls.numbers');
