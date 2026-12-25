<?php

declare(strict_types=1);

use App\Http\Controllers\Api\Madad\CallTicketController;
use Illuminate\Support\Facades\Route;

Route::post('/calls/{session}/ticket', CallTicketController::class)->middleware('abilities:stt:token')->name('calls.ticket');
