<?php

declare(strict_types=1);

use App\Http\Controllers\Api\Madad\WhoIsOnTheCallController;
use App\Http\Middleware\EnsureCanRecord;
use App\Http\Middleware\EnsureMadadOpen;
use Illuminate\Support\Facades\Route;

// It changes nothing, and still asks for the right to record: only who can start a call needs it.
Route::post('/calls/who', WhoIsOnTheCallController::class)
    ->middleware([EnsureMadadOpen::class.':md_window', 'abilities:sessions:write', EnsureCanRecord::class.':ownContent'])->name('calls.who');
