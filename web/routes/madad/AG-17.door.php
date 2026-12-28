<?php

declare(strict_types=1);

use App\Http\Controllers\Madad\PageWindowController;
use Illuminate\Support\Facades\Route;

// The way into a window of the app. Opening it changes nothing and says nothing about anybody; the press of its script takes the address.
Route::get('/', [PageWindowController::class, 'door'])->name('show');
Route::post('/', [PageWindowController::class, 'enter'])->name('enter');
