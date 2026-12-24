<?php

declare(strict_types=1);

use App\Filament\Auth\Login;
use DanHarrin\LivewireRateLimiting\Exceptions\TooManyRequestsException;
use Filament\Notifications\Notification;

// The console's sign-in page says a full count in its own words, never Filament's "Too many login attempts · Please try
// again in 888 seconds.": failed sign-ins where a password or code was checked, tries for the other steps, and the wait
// in whole minutes, rounded up, in English and Urdu.

/** The page's notice for a count of [$method] that opens in [$seconds] seconds, as the person reads it. */
function lockNotice(string $method, int $seconds): Notification
{
    $page = new Login;
    $notice = (fn (TooManyRequestsException $e) => $this->getRateLimitedNotification($e))
        ->call($page, new TooManyRequestsException(Login::class, $method, '127.0.0.1', $seconds));

    return $notice;
}

function lockNoticeText(Notification $notice): string
{
    return str_replace(["\u{2068}", "\u{2069}"], '', (string) $notice->getTitle().' '.(string) $notice->getBody());
}

it('says a locked password or code in minutes, in English and Urdu', function (string $language, string $method, int $seconds, string $words) {
    app()->setLocale($language);

    expect(trim(lockNoticeText(lockNotice($method, $seconds))))->toBe($words);
})->with([
    'the password lock, 888 seconds left' => ['en', 'authenticate', 888, 'Too many failed sign-ins. Try again in 15 minutes.'],
    'the network\'s count, under a minute left' => ['en', 'authenticate', 45, 'Too many failed sign-ins. Try again in 1 minute.'],
    'two-step codes' => ['en', 'checkOtp', 300, 'Too many failed sign-ins. Try again in 5 minutes.'],
    'email codes' => ['en', 'checkCode', 61, 'Too many failed sign-ins. Try again in 2 minutes.'],
    'the password lock, in Urdu' => ['ur', 'authenticate', 888, 'بہت زیادہ ناکام سائن اِن۔ 15 منٹ بعد دوبارہ کوشش کریں۔'],
]);

it('says tries for the steps that look up an address or send a code', function (string $language, string $method, int $seconds, string $words) {
    app()->setLocale($language);

    expect(trim(lockNoticeText(lockNotice($method, $seconds))))->toBe($words);
})->with([
    'Continue' => ['en', 'continue', 60, 'Too many tries. Try again in 1 minute.'],
    'the hour\'s look-ups' => ['en', 'continue', 3480, 'Too many tries. Try again in 58 minutes.'],
    'sending a code' => ['en', 'emailCode', 30, 'Too many tries. Try again in 1 minute.'],
    'creating the account' => ['en', 'createAccount', 59, 'Too many tries. Try again in 1 minute.'],
    'Continue, in Urdu' => ['ur', 'continue', 60, 'بہت زیادہ کوششیں۔ 1 منٹ بعد دوبارہ کوشش کریں۔'],
]);

it('never uses Filament\'s own words, in either language', function (string $language) {
    app()->setLocale($language);

    foreach (['authenticate', 'continue'] as $method) {
        expect(lockNoticeText(lockNotice($method, 888)))->not->toContain('login attempts')->not->toContain('seconds')
            ->not->toContain('لاگ ان کوششیں')->not->toContain('سیکنڈ');
    }
})->with(['en', 'ur']);
