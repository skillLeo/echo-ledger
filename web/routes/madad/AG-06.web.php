<?php

declare(strict_types=1);

use App\Http\Controllers\Madad\SendPageController;
use App\Http\Middleware\AccountLanguage;
use App\Http\Middleware\EnsureConsoleAccess;
use App\Http\Middleware\EnsureMadadOpen;
use Illuminate\Support\Facades\Route;

// "Send" of a page after a call. Opening it changes nothing; whoever may only look at a workspace sends nothing.
Route::middleware([EnsureMadadOpen::class.':md_page', AccountLanguage::class])->group(function (): void {
    Route::get('/pages/{page}/send', [SendPageController::class, 'show'])->name('pages.send');
    Route::get('/pages/{page}/file/{type}', [SendPageController::class, 'file'])->whereIn('type', ['pdf', 'word'])->name('pages.file');
    Route::middleware(EnsureConsoleAccess::class.':full')->group(function (): void {
        Route::post('/pages/{page}/send', [SendPageController::class, 'send'])->name('pages.send.press');
        Route::post('/pages/{page}/pressed', [SendPageController::class, 'pressed'])->name('pages.pressed');
    });
});
