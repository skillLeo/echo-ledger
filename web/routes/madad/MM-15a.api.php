<?php

declare(strict_types=1);

use App\Http\Controllers\Api\Madad\RulesController;
use App\Http\Middleware\EnsureCanRecord;
use App\Http\Middleware\EnsureMadadOpen;
use Illuminate\Support\Facades\Route;

/*
| "Your rules" of a file (docs/MADAD_API.md, MM-15a). Reading asks for the right to read the library; what changes a rule
| asks for the right to write and a role that may change its own content, as a project's other parts do.
*/
Route::prefix('projects/{project}/rules')->name('projects.rules.')->middleware(EnsureMadadOpen::class.':md_window')->group(function (): void {
    Route::get('/', [RulesController::class, 'index'])->middleware('abilities:library:read')->name('index');
    Route::middleware(['abilities:sessions:write', EnsureCanRecord::class.':ownContent', 'throttle:'.config('madad.MM-15a.a_minute').',1,madad-rules'])->group(function (): void {
        Route::post('/read-back', [RulesController::class, 'readBack'])->name('read-back');
        Route::post('/', [RulesController::class, 'store'])->name('store');
        Route::put('/{rule}', [RulesController::class, 'update'])->name('update');
        Route::delete('/{rule}', [RulesController::class, 'destroy'])->name('destroy');
    });
});
