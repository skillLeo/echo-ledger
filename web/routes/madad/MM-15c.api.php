<?php

declare(strict_types=1);

use App\Http\Controllers\Api\Madad\OldCallsController;
use App\Http\Middleware\EnsureCanRecord;
use App\Http\Middleware\EnsureMadadOpen;
use Illuminate\Support\Facades\Route;

/*
| Old calls of a file as a source (docs/MADAD_API.md, MM-15c): the price first, then the reading, then "Which one is you?".
| Looking asks for the right to read the library; what costs money or changes something asks for the right to write and a
| role that may change its own content.
*/
Route::prefix('projects/{project}/old-calls')->name('projects.old-calls.')->middleware(EnsureMadadOpen::class.':md_people')->group(function (): void {
    Route::get('/', [OldCallsController::class, 'index'])->middleware('abilities:library:read')->name('index');
    Route::middleware(['abilities:sessions:write', EnsureCanRecord::class.':ownContent', 'throttle:'.config('madad.MM-15c.a_minute').',1,madad-old-calls'])->group(function (): void {
        Route::post('/read', [OldCallsController::class, 'read'])->name('read');
        Route::post('/stop', [OldCallsController::class, 'stop'])->name('stop');
        Route::post('/voice', [OldCallsController::class, 'voice'])->name('voice');
    });
});
