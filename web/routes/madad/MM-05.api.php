<?php

declare(strict_types=1);

use App\Http\Controllers\Api\Madad\BeforeCallController;
use App\Http\Middleware\EnsureMadadOpen;
use Illuminate\Support\Facades\Route;

Route::get('/files/{file}/before', BeforeCallController::class)->middleware(['abilities:library:read', EnsureMadadOpen::class.':md_window'])->name('files.before');
