<?php

declare(strict_types=1);

use App\Http\Controllers\Api\Madad\FirstEarController;
use App\Http\Middleware\EnsureCanRecord;
use App\Http\Middleware\EnsureMadadOpen;
use App\Http\Middleware\LogLiveTokenAnswer;
use App\Services\Usage\SttGrants;
use Illuminate\Support\Facades\Route;

// The flag, then the locks of today's `stt/token` in its order: its count of what was given and refused stands before the
// others, so that their refusals count too. Before the flag nothing counts: for that person the address is not there.
Route::post('/calls/{session}/ear1', FirstEarController::class)
    ->middleware([EnsureMadadOpen::class.':gt_captions,md_window', LogLiveTokenAnswer::class.':'.SttGrants::KIND_CAPTIONS, 'abilities:stt:token', 'throttle:stt-token', EnsureCanRecord::class])
    ->name('calls.ear1');
