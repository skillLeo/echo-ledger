<?php

declare(strict_types=1);

use App\Http\Controllers\Api\Madad\CallLinesController;
use App\Http\Middleware\EnsureCanRecord;
use App\Http\Middleware\EnsureMadadOpen;
use Illuminate\Support\Facades\Route;

Route::put('/calls/{session}/lines', CallLinesController::class)
    ->middleware(['abilities:sessions:write', EnsureMadadOpen::class.':md_window', EnsureCanRecord::class.':ownContent'])->name('calls.lines');
