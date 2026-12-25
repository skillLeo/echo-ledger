<?php

declare(strict_types=1);

use App\Http\Controllers\Api\Madad\EnginesController;
use Illuminate\Support\Facades\Route;

Route::get('/engines', EnginesController::class)->name('engines');
