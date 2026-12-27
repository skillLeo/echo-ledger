<?php

declare(strict_types=1);

use App\Http\Controllers\Madad\FollowCallController;
use App\Http\Middleware\AccountLanguage;
use App\Http\Middleware\EnsureMadadOpen;
use Illuminate\Support\Facades\Route;

Route::get('/calls/{session}', [FollowCallController::class, 'page'])->middleware([EnsureMadadOpen::class.':md_window', AccountLanguage::class])->name('calls.follow');
Route::post('/calls/{session}/ticket', [FollowCallController::class, 'ticket'])->middleware(EnsureMadadOpen::class.':md_window')->name('calls.follow.ticket');
