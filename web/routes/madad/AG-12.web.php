<?php

declare(strict_types=1);

use App\Http\Controllers\Madad\OnlyThisChangeController;
use App\Http\Middleware\AccountLanguage;
use App\Http\Middleware\EnsureMadadOpen;
use Illuminate\Support\Facades\Route;

// "Send a page with only this change": it makes a draft, and nothing goes out.
Route::middleware([EnsureMadadOpen::class.':md_page', AccountLanguage::class])->group(function (): void {
    Route::post('/pages/{page}/only-change', OnlyThisChangeController::class)->name('pages.only-change');
});
