<?php

declare(strict_types=1);

use App\Filament\Support\ConsoleDates;
use App\Services\SettingsRepository;
use App\Support\Formats;
use Illuminate\Support\Carbon;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| Times of day as the apps write them: "7:10 AM" and "7:10 PM" on the 12-hour clock, "19:10" on the 24-hour one; in
| Urdu the part of the day first, as it is said and as the apps write it ("شام 7:10"), never Latin letters.
*/

beforeEach(function () {
    app(SettingsRepository::class)->set('console_timezone', 'UTC');
});

it('writes AM and PM as the apps do, and the 24-hour clock when chosen', function () {
    $this->actingAs(Fx::user(), 'web');

    expect(Formats::time(Carbon::parse('2026-12-24 07:10:00', 'UTC')))->toBe('7:10 AM')
        ->and(Formats::time(Carbon::parse('2026-12-24 19:10:00', 'UTC')))->toBe('7:10 PM');

    $this->actingAs(Fx::user(['console_preferences' => ['shell' => ['clock' => '24h']]]), 'web');
    expect(Formats::time(Carbon::parse('2026-12-24 19:10:00', 'UTC')))->toBe('19:10');
});

it('writes the time of day in Urdu the apps\' way, the part of the day first', function (string $at, string $words) {
    $this->actingAs(Fx::user(), 'web');
    app()->setLocale('ur');

    expect(Formats::time(Carbon::parse("2026-12-24 {$at}:00", 'UTC')))->toBe($words);
    app()->setLocale('en');
})->with([
    'morning' => ['07:10', 'صبح 7:10'],
    'midday' => ['13:05', 'دوپہر 1:05'],
    'afternoon' => ['16:45', 'سہ پہر 4:45'],
    'evening' => ['19:10', 'شام 7:10'],
    'night' => ['23:30', 'رات 11:30'],
]);

it('keeps the Urdu time the apps\' way inside a date, in every place that writes one', function () {
    $at = Carbon::parse('2026-12-24 19:10:00', 'UTC');

    expect(ConsoleDates::dateTime($at, 'g:i A', 'ur'))->toBe('24 دسمبر 2026 · شام 7:10')
        ->and(ConsoleDates::format($at, 'j F Y, g:i A', 'j F Y, g:i A', 'ur'))->toBe('24 دسمبر 2026, شام 7:10')
        ->and(ConsoleDates::time($at, 'H:i', 'ur'))->toBe('19:10')
        ->and(ConsoleDates::time($at, 'g:i A', 'en'))->toBe('7:10 PM');
    // No page writes an Urdu time itself: each goes through ConsoleDates, so none says "7:10 شام".
    foreach ([app_path(), resource_path('views')] as $dir) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $file) {
            expect(preg_match('/translatedFormat\([^;]*timeFormat\(\)/', (string) file_get_contents((string) $file)))->toBe(0, (string) $file);
        }
    }
});
