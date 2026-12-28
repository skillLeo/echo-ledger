<?php

declare(strict_types=1);

use App\Http\Controllers\Api\Madad\PhonePageController;
use App\Http\Middleware\EnsureCanRecord;
use App\Http\Middleware\EnsureMadadOpen;
use App\Services\InterfaceFlags;
use App\Services\Madad\PageSwitch;
use Illuminate\Support\Facades\Route;

// "What now?", "Check", "Send" and the answer on the phone: the page of a call for the app of its owner. Looking changes nothing;
// each press asks for the right to write and a role that may change its own content.
$write = ['abilities:sessions:write', EnsureCanRecord::class.':ownContent', 'throttle:120,1,madad-phone-page'];

Route::prefix('calls/{session}/page')->name('phone.call.')->middleware([EnsureMadadOpen::class.':'.PageSwitch::FLAG, EnsureMadadOpen::class.':'.InterfaceFlags::MD_PEOPLE])->group(function () use ($write): void {
    Route::get('/', [PhonePageController::class, 'now'])->middleware('abilities:library:read')->name('now');
    Route::post('/want', [PhonePageController::class, 'want'])->middleware($write)->name('want');
    Route::post('/change', [PhonePageController::class, 'change'])->middleware($write)->name('change');
    Route::post('/next', [PhonePageController::class, 'next'])->middleware($write)->name('next');
});

Route::prefix('pages/{page}')->name('phone.page.')->middleware(EnsureMadadOpen::class.':'.PageSwitch::FLAG)->group(function () use ($write): void {
    Route::get('/send', [PhonePageController::class, 'toSend'])->middleware('abilities:library:read')->name('send');
    Route::post('/send', [PhonePageController::class, 'send'])->middleware($write)->name('send.press');
    Route::post('/pressed', [PhonePageController::class, 'pressed'])->middleware($write)->name('pressed');
    Route::get('/file/pdf', [PhonePageController::class, 'pdf'])->middleware('abilities:library:read')->name('pdf');
    Route::get('/answer', [PhonePageController::class, 'answer'])->middleware('abilities:library:read')->name('answer');
    Route::post('/answer', [PhonePageController::class, 'reply'])->middleware($write)->name('answer.press');
});
