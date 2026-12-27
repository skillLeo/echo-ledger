<?php

declare(strict_types=1);

use App\Http\Controllers\Madad\SignPageController;
use App\Http\Middleware\AccountLanguage;
use App\Http\Middleware\EnsureMadadOpen;
use Illuminate\Support\Facades\Route;

// An agreement to sign needs both switches: that of the pages, and its own. Opening it saves nothing.
Route::middleware([EnsureMadadOpen::class.':md_page', EnsureMadadOpen::class.':md_sign', AccountLanguage::class])->group(function (): void {
    Route::get('/pages/{page}/sign', [SignPageController::class, 'show'])->name('pages.sign');
    Route::post('/pages/{page}/sign', [SignPageController::class, 'press'])->name('pages.sign.press');
});
