<?php

declare(strict_types=1);

use App\Livewire\ActivityBell;
use App\Providers\Filament\AppPanelProvider;
use App\Services\ActivityFeed;
use App\Services\SettingsRepository;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * Filament's Laravel Echo client (echo.js, about 90 KB) only serves broadcast notifications. While broadcasting is off
 * ('log' or 'null', as on the server) no page of the console loads it, the sign-in and sign-up pages included, and the
 * bell keeps polling; a real broadcasting driver brings the script back by itself.
 */

function echoWith(string $driver): void
{
    config(['broadcasting.default' => $driver]);
    AppPanelProvider::echoOnlyWhenBroadcasting();
}

it('leaves echo.js out of the sign-in, sign-up and console pages while broadcasting is off', function (string $driver) {
    echoWith($driver);
    app(SettingsRepository::class)->set('signup.mode', 'anyone');

    $signIn = $this->get('/app/login')->assertOk()->getContent();
    $signUp = $this->get('/app/register')->assertOk()->getContent();
    $this->actingAs(Fx::user(), 'web');
    $library = $this->get('/app/sessions')->assertOk()->getContent();

    foreach ([$signIn, $signUp, $library] as $page) {
        expect($page)->not->toContain('/js/filament/filament/echo.js')->toContain('/js/filament/filament/app.js');
    }
})->with(['log' => ['log'], 'null' => ['null']]);

it('loads echo.js again once broadcasting has a real driver', function () {
    echoWith('reverb');

    expect($this->get('/app/login')->assertOk()->getContent())->toContain('/js/filament/filament/echo.js');
});

it('keeps the bell polling, and a new notification shows at the next poll', function () {
    echoWith('log');
    $person = Fx::user();
    $this->actingAs($person, 'web');
    Filament::setCurrentPanel('app');

    $bell = Livewire::test(ActivityBell::class);
    expect($bell->html())->toContain('wire:poll.30s')->toMatch('/data-action-badge=""/');

    app(ActivityFeed::class)->post($person, 'transcript_failed', 'Call with Omar', 'Could not be made', null, 'heroicon-o-bell');
    expect($bell->call('$refresh')->html())->toMatch('/data-action-badge="1"/');
});
