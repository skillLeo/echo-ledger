<?php

declare(strict_types=1);

use App\Http\Controllers\Api\Madad\TrySentenceController;
use App\Http\Middleware\EnsureCanRecord;
use App\Http\Middleware\EnsureMadadOpen;
use Illuminate\Support\Facades\Route;

// It changes nothing, but it costs money: so it needs the right to write, as everything that does.
Route::post('/projects/{project}/try', TrySentenceController::class)
    ->middleware(['abilities:sessions:write', EnsureCanRecord::class.':ownContent', EnsureMadadOpen::class.':md_people'])->name('projects.try');
