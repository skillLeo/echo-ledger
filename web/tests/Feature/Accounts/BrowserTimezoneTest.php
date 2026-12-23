<?php

declare(strict_types=1);

use App\Services\SettingsRepository;
use Filament\Facades\Filament;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * A person with no time zone gets their browser's, sent once by a customer console page: kept only then, so a zone
 * they chose (or one kept before) is never replaced. Only IANA names PHP knows are kept.
 */

beforeEach(function () {
    app(SettingsRepository::class)->set('display.timezone', 'Asia/Karachi');
    Filament::setCurrentPanel('app');
});

it('keeps the browser\'s zone once, and never over a zone the person has', function () {
    $user = Fx::user();

    $this->actingAs($user, 'web')->postJson('/account/timezone', ['zone' => 'America/New_York'])->assertNoContent();
    expect($user->fresh()->timezone)->toBe('America/New_York');

    // Another browser (or the same one travelling) changes nothing once a zone is kept.
    $this->actingAs($user->fresh(), 'web')->postJson('/account/timezone', ['zone' => 'Asia/Dubai'])->assertNoContent();
    expect($user->fresh()->timezone)->toBe('America/New_York');

    $chosen = Fx::user(['timezone' => 'Europe/London']);
    $this->actingAs($chosen, 'web')->postJson('/account/timezone', ['zone' => 'Asia/Dubai'])->assertNoContent();
    expect($chosen->fresh()->timezone)->toBe('Europe/London');
});

it('refuses a zone that is not an IANA name, and takes nothing from someone signed out', function (mixed $zone) {
    $user = Fx::user();

    $this->actingAs($user, 'web')->postJson('/account/timezone', ['zone' => $zone])->assertStatus(422);
    expect($user->fresh()->timezone)->toBeNull();
})->with(['Mars/Olympus', 'UTC+5', '', 'asia/karachi', [['Asia/Karachi']]]);

it('takes no zone from a browser nobody signed in to', function () {
    $this->postJson('/account/timezone', ['zone' => 'Asia/Dubai'])->assertUnauthorized();
});

it('asks the browser for its zone only while the person has none', function () {
    $user = Fx::user();

    expect($this->actingAs($user, 'web')->get('/app')->assertOk()->getContent())->toContain('data-browser-timezone');

    $user->forceFill(['timezone' => 'Asia/Karachi'])->save();
    expect($this->actingAs($user->fresh(), 'web')->get('/app')->assertOk()->getContent())->not->toContain('data-browser-timezone');
});
