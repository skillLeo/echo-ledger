<?php

declare(strict_types=1);

use App\Filament\Auth\RequestPasswordReset;
use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\NotificationMailbox;
use Livewire\Livewire;

// "Forgot password?" says too many sends in its own words, never Filament's "Too many requests · Please try again in
// 54 seconds.": the wait in whole minutes, rounded up, in English and Urdu.

/** The notices the page sent since the last call, as the person reads them. */
function resetNotices(): array
{
    app(NotificationMailbox::class)->flush();
    $notices = new Notifications;
    $notices->mount();
    $notices->pullNotificationsFromSession();

    return $notices->notifications->map(fn ($n): string => str_replace(["\u{2068}", "\u{2069}"], '', trim($n->getTitle().' · '.$n->getBody(), ' ·')))->values()->all();
}

it('says too many sends in its own words, the wait in minutes, in each language', function (string $language, string $notice) {
    $this->freezeTime();
    app()->setLocale($language);
    resetNotices();
    // Two sends a minute for one address; the third waits.
    foreach (range(1, 2) as $i) {
        Livewire::test(RequestPasswordReset::class)->fillForm(['email' => 'farah@example.test'])->call('request');
    }
    resetNotices();

    Livewire::test(RequestPasswordReset::class)->fillForm(['email' => 'farah@example.test'])->call('request');

    expect(resetNotices())->toBe([$notice]);
})->with([
    'English' => ['en', 'Too many requests for a link. Try again in 1 minute.'],
    'Urdu' => ['ur', 'لنک کی بہت زیادہ درخواستیں۔ 1 منٹ بعد دوبارہ کوشش کریں۔'],
]);

it('sends again once the minute is over', function () {
    $this->freezeTime();
    foreach (range(1, 3) as $i) {
        Livewire::test(RequestPasswordReset::class)->fillForm(['email' => 'farah@example.test'])->call('request');
    }
    resetNotices();

    $this->travel(61)->seconds();
    Livewire::test(RequestPasswordReset::class)->fillForm(['email' => 'farah@example.test'])->call('request');

    expect(resetNotices())->toBe(['Check your email · If an account uses that address, a link to choose a new password is on its way.']);
});
