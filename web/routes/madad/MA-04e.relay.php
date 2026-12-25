<?php

declare(strict_types=1);

use App\Http\Controllers\Api\Madad\CallsThatMustStopController;
use Illuminate\Support\Facades\Route;

Route::post('/calls/must-stop', CallsThatMustStopController::class)->name('calls.must-stop');
