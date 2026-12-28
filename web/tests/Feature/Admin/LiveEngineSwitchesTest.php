<?php

declare(strict_types=1);

use App\Filament\Admin\Pages\Settings;
use App\Models\AuditEvent;
use App\Services\CredentialVault;
use App\Services\SettingsRepository;
use App\Services\SettingsSearch;
use App\Services\Usage\EngineRoom;
use App\Services\Workspaces\ChangeSwitch;
use Filament\Facades\Filament;
use Livewire\Features\SupportTesting\Testable;
use Tests\Feature\Admin\Support\AdminTestHelpers;

uses(AdminTestHelpers::class);

/*
| Who hears live captions of a chosen language first (App\Stt\SonioxFirst): two rows in the live part of the settings, off,
| our test account, everyone, with the numbers that were measured, what is still missing, and one button back.
*/

/** The live part of the settings: only the open tab is drawn. */
function liveTab(object $test): Testable
{
    return $test->panelComponent(Settings::class)->set('activeTab', 'captions');
}

beforeEach(function () {
    Filament::setCurrentPanel('app');
    $this->provesOnSignIn = true;
    $this->signInAsAdmin();
});

it('shows both rows with their numbers, off until somebody chooses', function (): void {
    liveTab($this)
        ->assertSee('Urdu chosen: Soniox hears live captions first')->assertSee('8.7 of 100 words wrong with Soniox, 12.2 with AssemblyAI')
        ->assertSee('Arabic chosen: Soniox hears live captions first')->assertSee('3.3 of 100 words wrong with Soniox, 9.0 with AssemblyAI')
        ->assertSee('nobody from the Gulf was heard yet')
        ->assertFormSet(['changes_live_urdu_soniox' => 'off', 'changes_live_arabic_soniox' => 'off'])
        ->assertDontSee('Back to today’s engine');
    // With the live engines and not among the words, and found by what people look for.
    expect(SettingsSearch::firstGroup('soniox first urdu'))->toBe('captions');
});

it('keeps each row by itself', function (string $field, string $setting, string $other): void {
    foreach (['test', 'everyone', 'off'] as $value) {
        liveTab($this)->fillForm([$field => $value])->call('save')->assertHasNoFormErrors();
        expect(app(SettingsRepository::class)->get($setting))->toBe($value)->and(app(SettingsRepository::class)->get($other))->toBe('off');
    }
    liveTab($this)->fillForm([$field => 'yes'])->call('save')->assertHasFormErrors([$field]);
})->with([
    ['changes_live_urdu_soniox', ChangeSwitch::LIVE_URDU, ChangeSwitch::LIVE_ARABIC],
    ['changes_live_arabic_soniox', ChangeSwitch::LIVE_ARABIC, ChangeSwitch::LIVE_URDU],
]);

it('says what is missing for the rows to do anything, and nothing when all is there', function (): void {
    $says = 'These two do nothing yet:';
    liveTab($this)->assertSee($says)->assertSee('“Move on before a speech engine is full” is off')->assertSee('Soniox has no key');

    app(SettingsRepository::class)->set(EngineRoom::SETTING, true);
    app(CredentialVault::class)->put('soniox', 'api_key', 'snx-invented-key-1234567890');
    liveTab($this)->assertDontSee($says);
});

it('goes back with one click: both off at once, without a save and without touching what else was typed', function (): void {
    app(SettingsRepository::class)->setMany([ChangeSwitch::LIVE_URDU => 'everyone', ChangeSwitch::LIVE_ARABIC => 'test', ChangeSwitch::RIYALS => 'test']);
    $days = app(SettingsRepository::class)->get('retention_days');

    $page = liveTab($this)->assertSee('Back to today’s engine')->fillForm(['retention_days' => 77])
        ->call('liveBack')->assertNotified('Today’s engine is first again');

    $settings = app(SettingsRepository::class);
    expect($settings->get(ChangeSwitch::LIVE_URDU))->toBe('off')->and($settings->get(ChangeSwitch::LIVE_ARABIC))->toBe('off')
        ->and($settings->get(ChangeSwitch::RIYALS))->toBe('test', 'another change stays as it is')
        ->and($settings->get('retention_days'))->toBe($days)
        ->and(AuditEvent::query()->latest('id')->value('meta'))->toBe(['keys' => ChangeSwitch::LIVE]);
    $page->assertFormSet(['changes_live_urdu_soniox' => 'off', 'changes_live_arabic_soniox' => 'off'])->assertDontSee('Back to today’s engine');
});
