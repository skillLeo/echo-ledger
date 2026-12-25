<?php

declare(strict_types=1);

use App\Http\Controllers\AgreementPageController;
use Illuminate\Support\Facades\Route;

// The page a client opens from a link to say whether an agreement is right (docs/MADAD_API.md, MM-13a).
Route::get('/a/{token}', [AgreementPageController::class, 'show'])->name('agreement.show');
Route::post('/a/{token}', [AgreementPageController::class, 'answer'])->name('agreement.answer');
Route::get('/a/{token}/copy', [AgreementPageController::class, 'copy'])->name('agreement.copy');
