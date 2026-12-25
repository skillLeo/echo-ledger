<?php

declare(strict_types=1);

use App\Http\Controllers\Api\Madad\AgreementOfCallController;
use App\Http\Middleware\EnsureMadadOpen;
use Illuminate\Support\Facades\Route;

Route::get('/calls/{session}/agreement', AgreementOfCallController::class)
    ->middleware([EnsureMadadOpen::class.':md_agreed', 'abilities:library:read'])->name('calls.agreement');
