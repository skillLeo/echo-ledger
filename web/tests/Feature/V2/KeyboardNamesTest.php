<?php

declare(strict_types=1);

use App\Filament\Auth\EditProfile;
use App\Filament\Pages\Upgrade\ChoosePlan;
use App\Filament\Support\SettingsContext;
use App\Models\AppRelease;
use App\Services\InterfaceFlags;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * A keyboard-only walk through sign-up, sign-in, Upgrade and the downloads, in English and Urdu, with a screen
 * reader's eyes: a button that is one of several alike says which one it is (the builds' Download buttons, the
 * browsers' Sign out), the promo code's field takes the focus when "Add" opens it (the button that had the focus is
 * gone), and a Filament button's keyboard focus is a solid outline with a gap, as the passkey and Google buttons'.
 * The names hold the words the buttons show (label in name), in both languages.
 */

beforeEach(function () {
    Storage::fake('downloads');
    Filament::setCurrentPanel('app');
    $this->person = Fx::user();
});

afterEach(function () {
    app()->setLocale('en');
});

/** Publishes a Windows or Mac build for [$platform] (a phone build must be a real APK). */
function kbBuild(string $platform): void
{
    $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'echoledger-kb-'.bin2hex(random_bytes(6));
    mkdir($dir);
    $file = $dir.DIRECTORY_SEPARATOR.'build.'.($platform === AppRelease::WINDOWS ? 'exe' : 'dmg');
    file_put_contents($file, $platform);
    expect(Artisan::call('echoledger:publish-release', ['file' => $file, '--platform' => $platform, '--app-version' => '2.0.0']))
        ->toBe(0, Artisan::output());
}

/** The console's Get the apps page for the signed-in person, in [$language]. */
function kbAppsPage(object $test, bool $v2, string $language): string
{
    foreach (InterfaceFlags::UI_V2 as $flag) {
        app(InterfaceFlags::class)->set($flag, $v2, 0, [], [], $v2 ? 'everyone' : 'off');
    }
    $test->person->forceFill(['console_preferences' => ['shell' => ['app_language' => $language]]])->save();
    app('auth')->forgetGuards();
    SettingsContext::forget();

    return (string) $test->actingAs($test->person->fresh(), 'web')->get('/app/get-the-apps')->assertOk()->getContent();
}

/** Every Download button's name in [$html], in page order. */
function kbDownloadNames(string $html): array
{
    preg_match_all('~<a\b[^>]*\bhref="[^"]*/downloads/[^"]*"[^>]*>~', $html, $links);
    $names = [];
    foreach ($links[0] as $tag) {
        if (preg_match('~aria-label="([^"]*)"~', $tag, $m)) {
            $names[] = html_entity_decode($m[1], ENT_QUOTES);
        }
    }

    return $names;
}

dataset('site designs', ['new site' => [true], 'old site' => [false]]);

it('names each build\'s Download button by its platform on the downloads page, in English and Urdu', function (bool $v2) {
    kbBuild(AppRelease::WINDOWS);
    kbBuild(AppRelease::MAC_ARM);
    app(InterfaceFlags::class)->set('ui_v2.website', $v2, 0, [], []);

    $en = (string) $this->get('/downloads')->assertOk()->getContent();
    expect(kbDownloadNames($en))->toContain('Download for Windows', 'Download for Mac with Apple chip, M1 or newer');

    $ur = (string) $this->get('/downloads?lang=ur')->assertOk()->getContent();
    // The Urdu name holds the button's own words, the platform isolated so it keeps its direction.
    expect(kbDownloadNames($ur))->toContain("\u{2068}".__('Windows', [], 'ur')."\u{2069} کے لیے ڈاؤن لوڈ کریں")
        ->and($ur)->toContain('>ڈاؤن لوڈ کریں</a>');
})->with('site designs');

it('names each build\'s Download button by its platform on the console\'s Get the apps page', function (bool $v2, string $language) {
    kbBuild(AppRelease::WINDOWS);
    kbBuild(AppRelease::MAC_ARM);

    $names = $language === 'en'
        ? ['Download for Windows', 'Download for Mac with Apple chip, M1 or newer']
        : ["\u{2068}".__('Windows', [], 'ur')."\u{2069} کے لیے ڈاؤن لوڈ کریں", "\u{2068}".__('Mac with Apple chip, M1 or newer', [], 'ur')."\u{2069} کے لیے ڈاؤن لوڈ کریں"];
    expect(kbDownloadNames(kbAppsPage($this, $v2, $language)))->toEqualCanonicalizing($names);
})->with(['classic' => [false, 'en'], 'new frame' => [true, 'en'], 'new frame in Urdu (classic stays English)' => [true, 'ur']]);

it('says which browser each Sign out signs out, and points it at that browser\'s last activity', function () {
    config(['session.driver' => 'database']);
    $this->actingAs($this->person, 'web');
    foreach (['firefox' => 'Firefox/130.0 (Windows)', 'chrome' => 'Chrome/131.0 (Macintosh; Intel Mac OS X 10_15_7)'] as $id => $agent) {
        DB::table('sessions')->insert(['id' => $id, 'user_id' => $this->person->id, 'ip_address' => '198.51.100.4', 'user_agent' => $agent,
            'payload' => '', 'last_activity' => now()->subHours(2)->timestamp]);
    }

    $html = Livewire::test(EditProfile::class, ['subpage' => 'security'])->assertOk()->html();
    preg_match_all('~<button\b[^>]*signOutBrowser[^>]*>~', $html, $buttons);

    expect($buttons[0])->toHaveCount(2);
    $names = [];
    foreach ($buttons[0] as $button) {
        expect($button)->toMatch('~aria-describedby="(el-browser-\d+)"~');
        preg_match('~aria-label="([^"]*)"~', $button, $name);
        preg_match('~aria-describedby="([^"]*)"~', $button, $line);
        $names[] = html_entity_decode($name[1], ENT_QUOTES);
        // The line it points at is that browser's "Active …" line, there once.
        expect(substr_count($html, 'id="'.$line[1].'"'))->toBe(1)
            ->and($html)->toMatch('~id="'.$line[1].'">Active ~');
    }
    sort($names);
    expect($names)->toBe(['Sign out Chrome on macOS', 'Sign out Firefox on Windows']);
});

it('words the browsers\' Sign out names in Urdu with the button\'s own words', function () {
    expect(__('Sign out :browser', ['browser' => 'Firefox on Windows'], 'ur'))->toBe("\u{2068}Firefox on Windows\u{2069} سے سائن آؤٹ کریں")
        ->toContain(__('Sign out', [], 'ur'))
        ->and(__('Download for :platform', ['platform' => 'Windows'], 'ur'))->toContain(__('Download', [], 'ur'));
});

it('moves the focus into the promo code\'s field when Add opens it, never when the page opens with a code', function () {
    $this->actingAs($this->person, 'web');
    $focus = 'x-init="$nextTick(() => $el.focus())"';

    $page = Livewire::test(ChoosePlan::class);
    expect($page->html())->not->toContain('id="el-promo"');
    $opened = $page->set('promoOpen', true)->html();
    expect($opened)->toMatch('~<input id="el-promo"[^>]*'.preg_quote($focus, '~').'~');

    // A link with ?promo= opens the field with its code in it: the page keeps the focus where a page starts.
    $linked = (string) $this->get('/app/settings/plan/upgrade?promo=SAVE50')->assertOk()->getContent();
    expect($linked)->toContain('id="el-promo"')->not->toContain($focus);
});

it('draws a Filament button\'s keyboard focus as a solid outline with a gap, in the new design\'s values', function () {
    $css = (string) file_get_contents(resource_path('css/filament/admin/theme.css'));

    expect($css)->toContain(".fi-btn:focus-visible {\n    outline: var(--el-focus-width, 2px) solid var(--el-role-accent-focus, var(--accent));\n    outline-offset: var(--el-focus-offset, 2px);\n}");
});
