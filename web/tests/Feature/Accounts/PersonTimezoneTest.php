<?php

declare(strict_types=1);

use App\Filament\Auth\EditProfile;
use App\Services\SettingsRepository;
use Filament\Facades\Filament;
use Filament\Support\Facades\FilamentTimezone;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * Each person reads times in their own zone, chosen in Settings › Profile; without one, the site's. Only IANA names
 * PHP knows are kept. Timestamps stay in UTC.
 */

beforeEach(function () {
    app(SettingsRepository::class)->set('display.timezone', 'Asia/Karachi');
    Filament::setCurrentPanel('app');
});

it('shows times in the person\'s zone with its summer time, else in the site\'s', function () {
    $settings = app(SettingsRepository::class);
    $newYork = Fx::user(['timezone' => 'America/New_York']);
    $july = Carbon::parse('2026-07-01 16:00:00', 'UTC');
    $january = Carbon::parse('2026-01-15 16:00:00', 'UTC');

    $this->actingAs($newYork, 'web');
    expect($settings->consoleTimezone())->toBe('America/New_York')
        ->and(FilamentTimezone::get())->toBe('America/New_York')
        ->and($july->copy()->setTimezone($settings->consoleTimezone())->format('H:i T'))->toBe('12:00 EDT')
        ->and($january->copy()->setTimezone($settings->consoleTimezone())->format('H:i T'))->toBe('11:00 EST')
        // The site's own periods (month limits) still count in the site's zone.
        ->and($settings->displayTimezone())->toBe('Asia/Karachi');

    // No zone, or one PHP does not know (kept before the check): the site's.
    $this->actingAs(Fx::user(), 'web');
    expect($settings->consoleTimezone())->toBe('Asia/Karachi');
    expect($settings->timezoneFor(Fx::user(['timezone' => 'Mars/Olympus'])))->toBe('Asia/Karachi')
        ->and($settings->timezoneFor(null))->toBe('Asia/Karachi')
        ->and($settings->timezoneFor($newYork))->toBe('America/New_York');
});

it('changes the zone in Settings › Profile, and refuses one not on the list', function () {
    $user = Fx::user(['timezone' => 'America/New_York']);
    $this->actingAs($user, 'web');

    Livewire::test(EditProfile::class, ['subpage' => 'profile'])
        ->assertSeeHtml('data-setting="profile.timezone"')
        ->assertSee('Asia/Karachi (UTC+05:00)')
        ->fillForm(['timezone' => 'Asia/Dubai'])
        ->call('save')
        ->assertHasNoFormErrors();
    expect($user->fresh()->timezone)->toBe('Asia/Dubai');

    Livewire::test(EditProfile::class, ['subpage' => 'profile'])
        ->fillForm(['timezone' => 'Mars/Olympus'])
        ->call('save')
        ->assertHasFormErrors(['timezone']);
    expect($user->fresh()->timezone)->toBe('Asia/Dubai');
});
