<?php

declare(strict_types=1);

use App\Filament\Admin\Pages\InterfaceFlagsPage;
use App\Models\InterfaceFlag;
use App\Models\User;
use App\Services\InterfaceFlags;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

uses(ApiClient::class);

/*
 * Card payments' switch (InterfaceFlags::CARD_PAYMENTS): off for everyone until the admin turns it on, off or everyone
 * and the admin's lists, never opt-in. Only the server reads it, so the apps' `ui_flags` stay exactly as they were.
 */

beforeEach(function () {
    $this->provesOnSignIn = true; // admin changes ask Confirm it's you (Admin/AdminProofTest)
});

it('is off for everyone by default, a server-only flag outside the apps\' ui_flags', function () {
    $person = Fx::user();
    $flags = app(InterfaceFlags::class);

    expect(InterfaceFlags::CARD_PAYMENTS)->toBe('card_payments')
        ->and(InterfaceFlags::all())->toContain('card_payments')
        ->and(InterfaceFlags::names())->not->toContain('card_payments')
        ->and(InterfaceFlags::defaultAvailability('card_payments'))->toBe('off')
        ->and(InterfaceFlags::hasOptIn('card_payments'))->toBeFalse()
        ->and($flags->active('card_payments', $person))->toBeFalse()
        ->and($flags->forEveryone('card_payments'))->toBeFalse()
        ->and(array_keys($flags->for($person)))->toBe(InterfaceFlags::names());

    $config = $this->api(Fx::token(Fx::device($person, ['workspace_id' => $person->current_workspace_id])))->getJson('/api/config')->assertOk();
    expect($config->json('ui_flags'))->not->toHaveKey('card_payments')->and(array_keys($config->json('ui_flags')))->toBe(InterfaceFlags::names());
});

it('turns on for the admin\'s lists or everyone, never opt-in, and stays out of ui_flags when on', function () {
    [$listed, $teammate, $other] = [Fx::user(), Fx::user(), Fx::user()];
    $flags = app(InterfaceFlags::class);

    $flags->set('card_payments', false, 0, [$teammate->current_workspace_id], [$listed->id], 'opt_in');
    expect(InterfaceFlag::query()->where('flag', 'card_payments')->value('availability'))->toBe('off')
        ->and($flags->active('card_payments', $listed))->toBeTrue()
        ->and($flags->active('card_payments', $teammate))->toBeTrue()
        ->and($flags->active('card_payments', $other))->toBeFalse();

    $flags->set('card_payments', true, 0, [], []);
    expect($flags->active('card_payments', $other))->toBeTrue()->and($flags->forEveryone('card_payments'))->toBeTrue();
    $this->api(Fx::token(Fx::device($other, ['workspace_id' => $other->current_workspace_id])))->getJson('/api/config')->assertOk()
        ->assertJsonMissingPath('ui_flags.card_payments');
});

it('stays as it is when the person switches back to the classic design', function () {
    $person = Fx::user();
    $flags = app(InterfaceFlags::class);
    $flags->set('card_payments', false, 0, [], [$person->id], 'off');
    $flags->setDesign($person, 'classic');

    expect($flags->active('card_payments', $person->fresh()))->toBeTrue();
});

it('lists card_payments on the admin page with its line, Off until the admin switches it on', function () {
    Filament::setCurrentPanel('admin');
    $admin = User::factory()->create();
    $admin->forceFill(['is_super_admin' => true])->save();
    $person = Fx::user();
    $this->actingAs($admin, 'web');
    $on = fn (): bool => app(InterfaceFlags::class)->active('card_payments', $person);

    Livewire::test(InterfaceFlagsPage::class)->assertOk()->assertSee('card_payments')->assertSee(InterfaceFlags::LABELS['card_payments'])
        ->assertSet('data.card_payments.availability', 'off')->call('save')->assertHasNoErrors();
    expect($on())->toBeFalse();

    Livewire::test(InterfaceFlagsPage::class)->set('data.card_payments.people', [$person->id])->call('save')->assertHasNoErrors()->assertNotified('Saved');
    expect(InterfaceFlag::query()->where('flag', 'card_payments')->value('availability'))->toBe('off')->and($on())->toBeTrue();
});

it('has its admin line in Urdu too', function () {
    $english = InterfaceFlags::LABELS['card_payments'];
    app()->setLocale('ur');

    expect(__($english))->not->toBe($english)->toContain('Freemius');
    app()->setLocale('en');
});
