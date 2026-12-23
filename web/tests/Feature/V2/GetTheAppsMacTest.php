<?php

declare(strict_types=1);

use App\Filament\Support\SettingsContext;
use App\Models\AppRelease;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * Get the apps, where a new account lands (BW-47): the same Mac rule as the downloads page. The Mac with an Apple chip
 * has the Download row, and the Intel build is a small "Older Intel Mac?" line under it, so nobody takes it by mistake
 * (on an Apple chip it runs through Rosetta, which macOS 28 drops). Without an Apple chip build, the Intel build keeps
 * its own row. In classic and in the new frame, and in Urdu.
 */

require_once __DIR__.'/Support/parity_world.php';

beforeEach(function () {
    Storage::fake('downloads');
    Filament::setCurrentPanel('app');
    $this->person = Fx::user();
});

/** Publishes version 1.6.0 for [$platform], a file of [$contents]. */
function appsMacPublish(string $platform, string $contents): void
{
    $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'echoledger-apps-'.bin2hex(random_bytes(6));
    mkdir($dir);
    $file = $dir.DIRECTORY_SEPARATOR.'build.'.match ($platform) {
        AppRelease::WINDOWS => 'exe',
        AppRelease::ANDROID => 'apk',
        default => 'dmg',
    };
    file_put_contents($file, $contents);
    expect(Artisan::call('echoledger:publish-release', ['file' => $file, '--platform' => $platform, '--app-version' => '1.6.0']))
        ->toBe(0, Artisan::output());
}

/** Get the apps in classic or the new frame, with the console in [$language]. */
function appsMacPage(object $test, bool $v2, string $language = 'en'): string
{
    webParityDesign($v2);
    $prefs = is_array($test->person->console_preferences) ? $test->person->console_preferences : [];
    $prefs['shell'] = ['app_language' => $language];
    $test->person->forceFill(['console_preferences' => $prefs])->save();
    app('auth')->forgetGuards();
    SettingsContext::forget();

    return (string) $test->actingAs($test->person->fresh(), 'web')->get('/app/get-the-apps')->assertOk()->getContent();
}

dataset('get the apps designs', ['classic' => [false], 'new frame' => [true]]);

it('offers the Apple chip build as the Mac row and the Intel build as a small line under it', function (bool $v2) {
    appsMacPublish(AppRelease::MAC_ARM, 'apple chip');
    appsMacPublish(AppRelease::MAC_INTEL, 'intel chip');
    appsMacPublish(AppRelease::WINDOWS, 'windows');
    $html = appsMacPage($this, $v2);
    $intel = AppRelease::latest(AppRelease::MAC_INTEL);

    $apple = strpos($html, 'Mac with Apple chip, M1 or newer');
    $older = strpos($html, 'Older Intel Mac?');
    expect($apple)->not->toBeFalse()
        ->and($older)->toBeGreaterThan($apple)
        // No row and no Download button of its own: one line, with its link.
        ->and($html)->not->toContain('Mac with Intel chip')
        ->and(substr_count($html, 'data-intel-build'))->toBe(1)
        ->and(substr($html, $older, 400))->toContain('Download the Intel version')
        ->toContain(e(route('downloads.file', ['name' => $intel->file_name])))
        // The other platforms keep their rows.
        ->and($html)->toContain('Windows');
})->with('get the apps designs');

it('keeps a row for the Intel build while there is no Apple chip build', function (bool $v2) {
    appsMacPublish(AppRelease::MAC_INTEL, 'intel chip');
    $html = appsMacPage($this, $v2);

    expect($html)->toContain('Mac with Intel chip')->not->toContain('Older Intel Mac?')->not->toContain('data-intel-build');
})->with('get the apps designs');

it('says it in Urdu in the new frame', function () {
    appsMacPublish(AppRelease::MAC_ARM, 'apple chip');
    appsMacPublish(AppRelease::MAC_INTEL, 'intel chip');
    $html = appsMacPage($this, true, 'ur');

    expect($html)->toContain('Apple چپ والا Mac، M1 یا اس سے نیا')
        ->toContain('پرانا Intel Mac ہے؟')
        ->toContain('Intel ورژن ڈاؤن لوڈ کریں')
        ->not->toContain('Older Intel Mac?');
});
