<?php

declare(strict_types=1);

use App\Http\Controllers\Api\Madad\PageAddressController;
use App\Http\Middleware\EnsureCanRecord;
use App\Http\Middleware\EnsureMadadOpen;
use Illuminate\Support\Facades\Route;

// It opens a page where the person can send something, so it asks for the right to write.
Route::post('/calls/{session}/page-address', PageAddressController::class)
    ->middleware([EnsureMadadOpen::class.':md_page', 'abilities:sessions:write', EnsureCanRecord::class.':ownContent', 'throttle:20,1,madad-window'])->name('calls.page-address');
