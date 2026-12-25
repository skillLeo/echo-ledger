<?php

declare(strict_types=1);

use App\Http\Controllers\Api\Madad\PeopleController;
use App\Http\Middleware\EnsureCanRecord;
use App\Http\Middleware\EnsureMadadOpen;
use Illuminate\Support\Facades\Route;

Route::middleware(EnsureMadadOpen::class.':md_people')->controller(PeopleController::class)->group(function (): void {
    Route::get('/projects', 'index')->middleware('abilities:library:read')->name('projects.index');
    Route::get('/projects/{project}', 'show')->middleware('abilities:library:read')->name('projects.show');
    Route::patch('/projects/{project}', 'save')->middleware(['abilities:sessions:write', EnsureCanRecord::class.':ownContent'])->name('projects.save');
});
