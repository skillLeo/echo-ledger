<?php

declare(strict_types=1);

use App\Http\Controllers\Api\Madad\CallKeysController;
use Illuminate\Support\Facades\Route;

Route::get('/call-keys', CallKeysController::class)->name('call-keys');
