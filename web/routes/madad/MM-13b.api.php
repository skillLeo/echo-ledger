<?php

declare(strict_types=1);

use App\Http\Controllers\Api\Madad\AgreementLinkController;
use App\Http\Middleware\EnsureCanRecord;
use App\Http\Middleware\EnsureMadadOpen;
use Illuminate\Support\Facades\Route;

/*
| The app's side of the client's page (docs/MADAD_API.md, MM-13b): make a link, take all of them back, read the answers.
| A link opens an agreement to somebody without an account, so making one and taking it back ask for the right to write and
| for a role that may change its own content. The links of somebody who may only watch do not open anyway.
*/
Route::prefix('agreements/{agreement}/links')->name('agreements.links.')->middleware(EnsureMadadOpen::class.':md_agreed')->group(function (): void {
    Route::get('/', [AgreementLinkController::class, 'show'])->middleware('abilities:library:read')->name('show');
    Route::post('/', [AgreementLinkController::class, 'store'])->middleware(['abilities:sessions:write', EnsureCanRecord::class.':ownContent', 'throttle:20,1,madad-agreement-links'])->name('store');
    Route::delete('/', [AgreementLinkController::class, 'destroy'])->middleware(['abilities:sessions:write', EnsureCanRecord::class.':ownContent'])->name('destroy');
});
