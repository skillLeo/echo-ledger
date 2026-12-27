<?php

declare(strict_types=1);

use App\Http\Controllers\AgreementSignController;
use Illuminate\Support\Facades\Route;

// "Sign here", behind the link and the lock of an agreement to sign (docs/MADAD_API.md, AG-11). The controller asks both switches of its owner.
Route::get('/a/{token}/sign', [AgreementSignController::class, 'show'])->name('sign');
Route::post('/a/{token}/sign', [AgreementSignController::class, 'press'])->name('sign.press');
