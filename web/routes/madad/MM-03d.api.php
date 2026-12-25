<?php

declare(strict_types=1);

use App\Http\Controllers\Api\Madad\PagePictureController;
use App\Http\Middleware\EnsureMadadOpen;
use Illuminate\Support\Facades\Route;

Route::get('/projects/{project}/files/{file}/pages/{page}', PagePictureController::class)->where('page', '[1-9][0-9]{0,3}')
    ->middleware(['abilities:library:read', EnsureMadadOpen::class.':md_people'])->name('projects.files.page');
