<?php

declare(strict_types=1);

use App\Http\Controllers\Madad\CheckPageController;
use App\Http\Controllers\Madad\PageWindowController;
use App\Http\Controllers\Madad\SendPageController;
use App\Http\Middleware\AccountLanguage;
use App\Http\Middleware\EnsureMadadOpen;
use Illuminate\Support\Facades\Route;

// Check and Send of the one call of this window, and nothing else. The same as AG-05.web.php and AG-06.web.php, and its sound.
Route::middleware([EnsureMadadOpen::class.':md_page', AccountLanguage::class])->group(function (): void {
    Route::get('/calls/{session}/page', [CheckPageController::class, 'now'])->name('calls.page');
    Route::get('/calls/{session}/page/check', [CheckPageController::class, 'check'])->name('calls.page.check');
    Route::get('/calls/{session}/page/sound', [PageWindowController::class, 'sound'])->name('calls.page.sound');
    Route::post('/calls/{session}/page/want', [CheckPageController::class, 'want'])->name('calls.page.want');
    Route::post('/calls/{session}/page/change', [CheckPageController::class, 'change'])->name('calls.page.change');
    Route::post('/calls/{session}/page/next', [CheckPageController::class, 'next'])->name('calls.page.next');
    Route::get('/pages/{page}/send', [SendPageController::class, 'show'])->name('pages.send');
    Route::get('/pages/{page}/file/{type}', [SendPageController::class, 'file'])->whereIn('type', ['pdf', 'word'])->name('pages.file');
    Route::post('/pages/{page}/send', [SendPageController::class, 'send'])->name('pages.send.press');
    Route::post('/pages/{page}/pressed', [SendPageController::class, 'pressed'])->name('pages.pressed');
});
