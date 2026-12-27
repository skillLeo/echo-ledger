<?php

declare(strict_types=1);

use App\Http\Controllers\Api\Madad\TeachController;
use App\Http\Middleware\EnsureCanRecord;
use App\Http\Middleware\EnsureMadadOpen;
use Illuminate\Support\Facades\Route;

/*
| "Teach Madad" (docs/MADAD_API.md, MM-15): what a file was taught from. Reading asks for the right to read the library;
| adding a source asks for the right to write and a role that may change its own content.
*/
Route::prefix('projects/{project}/sources')->name('projects.sources.')->middleware(EnsureMadadOpen::class.':md_window')->group(function (): void {
    Route::get('/', [TeachController::class, 'index'])->middleware('abilities:library:read')->name('index');
    Route::post('/text', [TeachController::class, 'text'])
        ->middleware(['abilities:sessions:write', EnsureCanRecord::class.':ownContent', 'throttle:'.config('madad.MM-15.a_minute').',1,madad-teach'])->name('text');
});
