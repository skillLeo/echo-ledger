<?php

declare(strict_types=1);

use App\Filament\Support\SettingsContext;
use App\Support\Brand;
use Illuminate\Support\Carbon;

/*
 * FIX-09: the recording page's "Show as" for a screen reader and its Find field's focus ring, and Settings › Privacy & data's values in the person's language (they stayed English on an Urdu page: "Acknowledged
 * on 11 Dec 2026", "Off"), and Storage's amount in its own order on a right-to-left page ("4 MB", never "MB 4").
 */

require_once __DIR__.'/Support/parity_world.php';

beforeEach(function () {
    [$this->owner, $this->pages] = webParityWorld();
    webParityDesign(true);
});

function settingsValuesPage(object $test, string $language, string $path = '/app/settings/privacy'): string
{
    $prefs = is_array($test->owner->console_preferences) ? $test->owner->console_preferences : [];
    $prefs['shell'] = ['app_language' => $language];
    $test->owner->forceFill(['console_preferences' => $prefs, 'consent_seen_at' => Carbon::parse('2026-11-10 09:00:00', 'UTC'), 'support_access_until' => null])->save();
    app('auth')->forgetGuards();
    SettingsContext::forget();

    return (string) $test->actingAs($test->owner->fresh(), 'web')->get($path)->assertOk()->getContent();
}

it('says Privacy & data\'s values in Urdu, and in English as before', function () {
    $english = settingsValuesPage($this, 'en');
    expect($english)->toContain('Acknowledged on')->toContain('>Off<');

    // (The date in its own direction marks, as every value with digits.)
    $urdu = str_replace(["\u{2066}", "\u{2067}", "\u{2068}", "\u{2069}"], '', settingsValuesPage($this, 'ur'));
    expect($urdu)->not->toContain('Acknowledged on')->not->toContain('>Off<')
        ->toContain('10 نومبر 2026 کو پڑھ لیا')->toContain('>آف<');
});

it('says a time on Privacy & data in Urdu too, never an English am or pm', function () {
    Carbon::setTestNow(Carbon::parse('2026-11-12 08:00:00', 'UTC'));
    $this->owner->forceFill(['console_preferences' => ['shell' => ['app_language' => 'ur', 'clock' => '12h']], 'support_access_until' => Carbon::parse('2026-11-14 15:05:00', 'UTC')])->save();
    app('auth')->forgetGuards();
    SettingsContext::forget();
    $urdu = str_replace(["\u{2066}", "\u{2067}", "\u{2068}", "\u{2069}"], '', (string) $this->actingAs($this->owner->fresh(), 'web')->get('/app/settings/privacy')->assertOk()->getContent());

    expect($urdu)->toContain('14 نومبر')->toMatch('/(صبح|دوپہر|سہ پہر|شام|رات) \d{1,2}:05/u')->not->toMatch('/\d:\d\d\s?(am|pm)/i');
    Carbon::setTestNow();
});

it('keeps Storage\'s amount in its own order on a right-to-left page', function () {
    // Since STO-C each size in its own direction inside the Urdu sentence ("1 KB استعمال ہو چکی ہے").
    expect(settingsValuesPage($this, 'ur', '/app/settings/storage'))->toMatch('#<span class="el-set-value" style="max-width:60%;white-space:normal;text-align:end">\x{2068}?<bdi>[^<]*[KMG]B</bdi>\x{2069}? استعمال ہو چکی ہے</span>#u');
});

it('names the recording page\'s view choices in Urdu for a screen reader ("Show as")', function () {
    $html = settingsValuesPage($this, 'ur', $this->pages['recording']);
    expect($html)->toContain('aria-label="بطور دکھائیں"')->not->toContain('aria-label="Show as"');
});

it('says the recording page\'s meta line in Urdu: edited, and the views being made', function () {
    $html = settingsValuesPage($this, 'ur', $this->pages['recording']);
    expect($html)->toContain('· ترمیم شدہ</span>')->toContain('· ویوز بن رہے ہیں…</span>')
        ->not->toContain('· edited')->not->toContain('making the views');
});

it('shows where focus is in the transcript\'s Find field (its box takes the ring the field leaves out)', function () {
    expect(settingsValuesPage($this, 'en', $this->pages['recording']))->toContain('.el-player .el-find:focus-within { outline: 2px solid var(--el-focus)');
});

it('names every feature of Settings › Plan\'s comparison in Urdu, the brand\'s too', function () {
    $urdu = str_replace(["\u{2066}", "\u{2067}", "\u{2068}", "\u{2069}"], '', settingsValuesPage($this, 'ur', '/app/settings/plan'));
    expect($urdu)->toContain('data-setting="plan.feature.platform_transcription"')
        ->toContain(Brand::fill(__('Transcription on {brand}', [], 'ur')))->not->toContain('Transcription on '.Brand::name());
    expect(settingsValuesPage($this, 'en', '/app/settings/plan'))->toContain('Transcription on '.Brand::name());
});
