<?php

declare(strict_types=1);

use App\Http\Controllers\Api\Madad\NamesController;
use App\Http\Middleware\EnsureCanRecord;
use App\Http\Middleware\EnsureMadadOpen;
use Illuminate\Support\Facades\Route;

// "Add this name" on a word of the captions: the name goes among the words of the project the call is with.
Route::post('/projects/{project}/names', NamesController::class)
    ->middleware(['abilities:sessions:write', EnsureCanRecord::class.':ownContent', EnsureMadadOpen::class.':md_window', 'throttle:30,1,madad-names'])
    ->name('projects.names.add');
