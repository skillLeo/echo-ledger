<?php

declare(strict_types=1);

use App\Http\Controllers\Madad\CheckPageController;
use App\Http\Middleware\AccountLanguage;
use App\Http\Middleware\EnsureMadadOpen;
use Illuminate\Support\Facades\Route;

// "What now?" and "Check" of a page after a call. Opening them changes nothing; whoever may only look at a workspace presses nothing.
Route::middleware([EnsureMadadOpen::class.':md_page', AccountLanguage::class])->group(function (): void {
    Route::get('/calls/{session}/page', [CheckPageController::class, 'now'])->name('calls.page');
    Route::get('/calls/{session}/page/check', [CheckPageController::class, 'check'])->name('calls.page.check');
    Route::post('/calls/{session}/page/want', [CheckPageController::class, 'want'])->name('calls.page.want');
    Route::post('/calls/{session}/page/change', [CheckPageController::class, 'change'])->name('calls.page.change');
    Route::post('/calls/{session}/page/next', [CheckPageController::class, 'next'])->name('calls.page.next');
});
