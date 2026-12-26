<?php

declare(strict_types=1);

use App\Http\Controllers\AgreementPaperController;
use Illuminate\Support\Facades\Route;

// A page after a call as a file, behind the link and the lock of that page (docs/MADAD_API.md, AG-10).
Route::get('/a/{token}/pdf', [AgreementPaperController::class, 'pdf'])->name('paper.pdf');
Route::post('/a/{token}/pdf', [AgreementPaperController::class, 'make'])->name('paper.make');
Route::get('/a/{token}/word', [AgreementPaperController::class, 'word'])->name('paper.word');
