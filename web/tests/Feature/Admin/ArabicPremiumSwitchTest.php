<?php

declare(strict_types=1);

use App\Filament\Admin\Pages\Settings;
use App\Services\Accounts\WebProof;
use App\Services\SettingsRepository;
use App\Services\SettingsTransfer;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| The switch for `routing.open_premium_for` on Admin › Settings › Recording: Arabic recordings use ElevenLabs on
| every paid plan and the free trial. Off by default. It costs the owner more, so it changes only after "Confirm it's
| you", on the page and from a settings file; a save for another reason leaves it, and any other language, as it is.
*/

beforeEach(function () {
    Filament::setCurrentPanel('admin');
    $this->actingAs(Fx::superAdmin(), 'web');
});

function openedLanguages(): array
{
    app(SettingsRepository::class)->flush();

    return app(SettingsRepository::class)->get('routing.open_premium_for');
}

function arabicSwitchFile(mixed $value): UploadedFile
{
    return UploadedFile::fake()->createWithContent('settings.json', json_encode(['format' => SettingsTransfer::FORMAT, 'version' => 1,
        'settings' => ['retention_days' => 60, 'routing.open_premium_for' => $value]]));
}

it('shows what is stored and is off by default', function (?array $stored, bool $on) {
    if ($stored !== null) {
        app(SettingsRepository::class)->set('routing.open_premium_for', $stored);
    }

    Livewire::test(Settings::class)->assertFormSet(['arabic_premium' => $on])->set('activeTab', 'recording')
        ->assertSee('Arabic recordings: ElevenLabs on every paid plan and the free trial');
})->with([
    'nothing stored' => [null, false],
    'none' => [[], false],
    'Arabic' => [['ar'], true],
    'Arabic of a region, as the router reads it' => [['ar-EG'], true],
    'another language' => [['ur'], false],
]);

it('turns Arabic on and off after "Confirm it\'s you" and keeps the other languages', function (array $stored, bool $on, array $saved) {
    app(SettingsRepository::class)->set('routing.open_premium_for', $stored);
    WebProof::remember();

    Livewire::test(Settings::class)->set('data.arabic_premium', $on)->call('save')->assertHasNoFormErrors()->assertNotified('Settings saved');

    expect(openedLanguages())->toBe($saved);
})->with([
    'on' => [[], true, ['ar']],
    'off' => [['ar'], false, []],
    'on, Urdu stays' => [['ur'], true, ['ar', 'ur']],
    'off, Urdu stays' => [['ar', 'ur'], false, ['ur']],
]);

it('asks "Confirm it\'s you" first and changes nothing without it', function (array $stored, bool $on) {
    app(SettingsRepository::class)->set('routing.open_premium_for', $stored);

    Livewire::test(Settings::class)->set('data.arabic_premium', $on)->call('save')->assertActionMounted('confirmItsYou');

    expect(openedLanguages())->toBe($stored);
})->with(['on' => [[], true], 'off' => [['ar'], false]]);

it('leaves the switch as it is when the page is saved for another reason', function (array $stored) {
    app(SettingsRepository::class)->set('routing.open_premium_for', $stored);
    WebProof::remember();

    Livewire::test(Settings::class)->set('data.retention_days', 60)->call('save')->assertHasNoFormErrors()->assertNotified('Settings saved');

    expect(openedLanguages())->toBe($stored)->and(app(SettingsRepository::class)->retentionDays())->toBe(60);
})->with(['off' => [[]], 'on' => [['ar']], 'Urdu only' => [['ur']]]);

it('goes with a settings file: exported as stored, imported after "Confirm it\'s you"', function () {
    app(SettingsRepository::class)->set('routing.open_premium_for', ['ar']);
    expect(app(SettingsTransfer::class)->export()['settings']['routing.open_premium_for'])->toBe(['ar']);
    app(SettingsRepository::class)->set('routing.open_premium_for', []);

    Livewire::test(Settings::class)->callAction('importSettings', ['file' => arabicSwitchFile(['ar'])])->assertHasActionErrors(['proof' => 'required']);
    expect(openedLanguages())->toBe([]);

    WebProof::remember();
    Livewire::test(Settings::class)->callAction('importSettings', ['file' => arabicSwitchFile(['ar'])])->assertNotified('Settings imported');
    expect(openedLanguages())->toBe(['ar']);
});

it('keeps the stored switch when a file holds no list for it', function (mixed $value) {
    app(SettingsRepository::class)->set('routing.open_premium_for', ['ar']);
    WebProof::remember();

    Livewire::test(Settings::class)->callAction('importSettings', ['file' => arabicSwitchFile($value)])->assertNotified('Settings imported');

    expect(openedLanguages())->toBe(['ar'])->and(app(SettingsRepository::class)->retentionDays())->toBe(60);
})->with(['a text' => 'ar', 'yes or no' => true, 'nothing' => null]);
