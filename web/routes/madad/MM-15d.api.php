<?php

declare(strict_types=1);

use App\Http\Controllers\Api\Madad\RateTryController;
use App\Http\Middleware\EnsureCanRecord;
use App\Http\Middleware\EnsureMadadOpen;
use Illuminate\Support\Facades\Route;

// Whether the answer to a tried sentence was good: who may try one may say it.
Route::post('/projects/{project}/try/rating', RateTryController::class)
    ->middleware(['abilities:sessions:write', EnsureCanRecord::class.':ownContent', EnsureMadadOpen::class.':md_people', 'throttle:'.config('madad.MM-15d.a_minute').',1,madad-try-rating'])
    ->name('projects.try.rating');
