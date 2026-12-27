<?php

declare(strict_types=1);

use App\Http\Controllers\Api\Madad\OldPapersController;
use App\Http\Controllers\Api\Madad\PagePictureController;
use App\Http\Middleware\EnsureCanRecord;
use App\Http\Middleware\EnsureMadadOpen;
use Illuminate\Support\Facades\Route;

Route::get('/projects/{project}/files/{file}/pages/{page}', PagePictureController::class)->where('page', '[1-9][0-9]{0,3}')
    ->middleware(['abilities:library:read', EnsureMadadOpen::class.':md_people'])->name('projects.files.page');

// Papers that wait for a yes to their price: long ones, old ones and those of a stranger. Looking costs nothing; the yes asks
// for the right to write and a role that may change its own content.
Route::prefix('projects/{project}/old-papers')->name('projects.old-papers.')->middleware(EnsureMadadOpen::class.':md_people')->group(function (): void {
    Route::get('/', [OldPapersController::class, 'index'])->middleware('abilities:library:read')->name('index');
    Route::post('/read', [OldPapersController::class, 'read'])
        ->middleware(['abilities:sessions:write', EnsureCanRecord::class.':ownContent', 'throttle:'.config('madad.MM-03d.a_minute').',1,madad-old-papers'])->name('read');
});
