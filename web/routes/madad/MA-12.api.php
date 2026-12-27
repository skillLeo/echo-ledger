<?php

declare(strict_types=1);

use App\Http\Controllers\Api\Madad\ToConfirmController;
use App\Http\Middleware\EnsureCanRecord;
use App\Http\Middleware\EnsureMadadOpen;
use Illuminate\Support\Facades\Route;

Route::get('/calls/{session}/to-confirm', [ToConfirmController::class, 'index'])
    ->middleware(['abilities:library:read', EnsureMadadOpen::class.':md_window'])->name('calls.to-confirm');
Route::put('/calls/{session}/to-confirm/{point}', [ToConfirmController::class, 'update'])
    ->middleware(['abilities:sessions:write', EnsureMadadOpen::class.':md_window', EnsureCanRecord::class.':ownContent'])->name('calls.to-confirm.answer');
