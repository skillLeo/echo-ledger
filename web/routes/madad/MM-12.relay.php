<?php

declare(strict_types=1);

use App\Http\Controllers\Api\Madad\CallAgreementController;
use Illuminate\Support\Facades\Route;

Route::post('/calls/agreement', CallAgreementController::class)->name('calls.agreement');
