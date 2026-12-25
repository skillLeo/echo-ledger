<?php

declare(strict_types=1);

use App\Http\Controllers\Api\Madad\BeforeCallController;
use App\Http\Controllers\Api\Madad\WhereController;
use App\Http\Middleware\EnsureCanRecord;
use App\Http\Middleware\EnsureMadadOpen;
use Illuminate\Support\Facades\Route;

Route::get('/files/{file}/before', BeforeCallController::class)->middleware(['abilities:library:read', EnsureMadadOpen::class.':md_window'])->name('files.before');

// The page before a call and the person's page both ask where the person is.
Route::middleware(EnsureMadadOpen::class.':md_window,md_people')->controller(WhereController::class)->group(function (): void {
    Route::get('/files/{file}/where', 'show')->middleware('abilities:library:read')->name('files.where');
    Route::put('/files/{file}/where', 'save')->middleware(['abilities:sessions:write', EnsureCanRecord::class.':ownContent'])->name('files.where.save');
});
