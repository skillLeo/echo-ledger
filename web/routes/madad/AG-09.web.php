<?php

declare(strict_types=1);

use App\Http\Controllers\Madad\AnswerPageController;
use App\Http\Middleware\AccountLanguage;
use App\Http\Middleware\EnsureConsoleAccess;
use App\Http\Middleware\EnsureMadadOpen;
use Illuminate\Support\Facades\Route;

// The answer to a page after a call. Opening it changes nothing; whoever may only look at a workspace answers nothing.
Route::middleware([EnsureMadadOpen::class.':md_page', AccountLanguage::class])->group(function (): void {
    Route::get('/pages/{page}/answer', [AnswerPageController::class, 'show'])->name('pages.answer');
    Route::get('/pages/{page}/answer/files/{file}', [AnswerPageController::class, 'file'])->name('pages.answer.file');
    Route::post('/pages/{page}/answer', [AnswerPageController::class, 'press'])->middleware(EnsureConsoleAccess::class.':full')->name('pages.answer.press');
});
