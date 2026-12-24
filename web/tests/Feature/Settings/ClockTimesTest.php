<?php

declare(strict_types=1);

use App\Services\SettingsRepository;
use App\Support\Formats;
use Illuminate\Support\Carbon;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| Times of day as the apps write them: "7:10 AM" and "7:10 PM" on the 12-hour clock, "19:10" on the 24-hour one; in
| Urdu with صبح and شام, never Latin letters.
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

it('writes the time of day in Urdu words in Urdu', function () {
    $this->actingAs(Fx::user(), 'web');
    app()->setLocale('ur');

    expect(Formats::time(Carbon::parse('2026-12-24 07:10:00', 'UTC')))->toBe('7:10 صبح')
        ->and(Formats::time(Carbon::parse('2026-12-24 19:10:00', 'UTC')))->toBe('7:10 شام');
    app()->setLocale('en');
});
