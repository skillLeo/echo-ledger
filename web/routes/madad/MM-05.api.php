<?php

declare(strict_types=1);

use App\Http\Controllers\Api\Madad\BeforeCallController;
use App\Http\Controllers\Api\Madad\SpeakController;
use App\Http\Controllers\Api\Madad\WhereController;
use App\Http\Middleware\EnsureCanRecord;
use App\Http\Middleware\EnsureMadadOpen;
use Illuminate\Support\Facades\Route;

Route::get('/projects/{project}/before', BeforeCallController::class)->middleware(['abilities:library:read', EnsureMadadOpen::class.':md_window'])->name('projects.before');

// The page before a call and the person's page both ask where the person is.
Route::middleware(EnsureMadadOpen::class.':md_window,md_people')->controller(WhereController::class)->group(function (): void {
    Route::get('/projects/{project}/where', 'show')->middleware('abilities:library:read')->name('projects.where');
    Route::put('/projects/{project}/where', 'save')->middleware(['abilities:sessions:write', EnsureCanRecord::class.':ownContent'])->name('projects.where.save');
});

// How the person is spoken to in Arabic and Urdu. The apps ask when a call has its person.
Route::middleware(EnsureMadadOpen::class.':md_window,md_people')->controller(SpeakController::class)->group(function (): void {
    Route::get('/projects/{project}/speak', 'show')->middleware('abilities:library:read')->name('projects.speak');
    Route::put('/projects/{project}/speak', 'save')->middleware(['abilities:sessions:write', EnsureCanRecord::class.':ownContent'])->name('projects.speak.save');
});
