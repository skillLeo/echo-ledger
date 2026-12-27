<?php

declare(strict_types=1);

use App\Http\Controllers\Api\Madad\AfterCallController;
use App\Http\Controllers\Api\Madad\FactAnswerController;
use App\Http\Middleware\EnsureCanRecord;
use App\Http\Middleware\EnsureMadadOpen;
use Illuminate\Support\Facades\Route;

/*
| After a call (docs/MADAD_API.md, MM-04a): what it left, and what the person says about it. The pages of the call window
| and the person's own page both answer facts, so either flag opens the answers.
*/
Route::get('/calls/{recording}/after', AfterCallController::class)->middleware(['abilities:library:read', EnsureMadadOpen::class.':md_window'])->name('calls.after');

Route::middleware([EnsureMadadOpen::class.':md_window,md_people', 'abilities:sessions:write', EnsureCanRecord::class.':ownContent'])
    ->controller(FactAnswerController::class)->group(function (): void {
        Route::post('/facts/{fact}/answer', 'fact')->name('facts.answer');
        Route::post('/topics/{topic}/answer', 'topic')->name('topics.answer');
    });
