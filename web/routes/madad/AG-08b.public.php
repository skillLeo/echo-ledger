<?php

declare(strict_types=1);

use App\Http\Controllers\AgreementPageController;
use App\Http\Controllers\AgreementPageVoiceController;
use Illuminate\Support\Facades\Route;

// What the other person says about a page after a call instead of writing it (docs/MADAD_API.md, AG-08b).
Route::post('/a/{token}/voice', [AgreementPageVoiceController::class, 'store'])->name('agreement.voice');
// Somebody who loads that address again reads the page. It changes nothing.
Route::get('/a/{token}/voice', [AgreementPageController::class, 'show'])->name('agreement.voice.show');
