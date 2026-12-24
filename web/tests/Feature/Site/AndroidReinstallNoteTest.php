<?php

declare(strict_types=1);

use App\Models\AppRelease;
use App\Services\InterfaceFlags;
use App\Support\ApkCheck;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;

/*
 * Phone builds before 24 December were signed with another key, so the new one can't install over them: the downloads
 * page says so by the Android build, until staff turn the line off (ECHOLEDGER_ANDROID_REINSTALL_NOTE). Uninstalling
 * removes what the phone has not uploaded yet, so the line asks to let uploads finish first. The same in the new and
 * the old site, in English and Urdu.
 */

const REINSTALL_NOTE_EN = 'Installed EchoLedger on Android before 24 December? Let its recordings finish uploading, then uninstall it and install this one. Uploaded recordings stay safe on the server.';

beforeEach(function (): void {
    Storage::fake('downloads');
    // These tests publish stand-in files; what the APK check refuses is in PublishReleaseApkCheckTest.
    app()->instance(ApkCheck::class, new class extends ApkCheck
    {
        public function check(string $path): array
        {
            return [];
        }

        public function read(string $path): ?array
        {
            return ['code' => 160, 'name' => '1.6.0'];
        }
    });
});

/** Publishes version 1.6.0 for [$platform], a file of [$contents]. */
function reinstallNoteBuild(string $platform, string $contents): void
{
    $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'echoledger-reinstall-'.bin2hex(random_bytes(6));
    mkdir($dir);
    $file = $dir.DIRECTORY_SEPARATOR.'build.'.($platform === AppRelease::ANDROID ? 'apk' : 'exe');
    file_put_contents($file, $contents);
    $options = ['file' => $file, '--platform' => $platform, '--app-version' => '1.6.0', ...($platform === AppRelease::ANDROID ? ['--code' => 160] : [])];
    expect(Artisan::call('echoledger:publish-release', $options))->toBe(0, Artisan::output());
}

/** The downloads page in the new design or the old one, in English or Urdu. */
function reinstallNotePage(bool $v2, string $lang = 'en'): string
{
    app(InterfaceFlags::class)->set('ui_v2.website', $v2, 0, [], []);

    return (string) test()->get('/downloads'.($lang === 'ur' ? '?lang=ur' : ''))->assertOk()->getContent();
}

dataset('reinstall site designs', ['new site' => [true], 'old site' => [false]]);

it('is on by default', function () {
    expect(config('downloads.android_reinstall_note'))->toBeTrue();
});

it('tells people with an older phone build to reinstall, next to the Android button and only there', function (bool $v2) {
    reinstallNoteBuild(AppRelease::ANDROID, 'android');
    reinstallNoteBuild(AppRelease::WINDOWS, 'windows');
    $html = reinstallNotePage($v2);

    $button = strpos($html, 'href="'.e(route('downloads.file', ['name' => AppRelease::latest(AppRelease::ANDROID)->file_name])).'"');
    $note = strpos($html, REINSTALL_NOTE_EN);
    $windows = strpos($html, 'href="'.e(route('downloads.file', ['name' => AppRelease::latest(AppRelease::WINDOWS)->file_name])).'"');
    expect($button)->not->toBeFalse()
        ->and(substr_count($html, REINSTALL_NOTE_EN))->toBe(1)
        ->and(substr_count($html, 'data-android-reinstall'))->toBe(1)
        // Right under the Android button, before the next build's card.
        ->and($note)->toBeGreaterThan($button)
        ->and($note)->toBeLessThan($windows);
})->with('reinstall site designs');

it('stays away without an Android build, and when staff turn it off', function (bool $v2) {
    reinstallNoteBuild(AppRelease::WINDOWS, 'windows');
    expect(reinstallNotePage($v2))->not->toContain('data-android-reinstall')->not->toContain('24 December');

    reinstallNoteBuild(AppRelease::ANDROID, 'android');
    config(['downloads.android_reinstall_note' => false]);
    expect(reinstallNotePage($v2))->not->toContain('data-android-reinstall')->not->toContain('24 December');
})->with('reinstall site designs');

it('says it in Urdu too', function (bool $v2) {
    reinstallNoteBuild(AppRelease::ANDROID, 'android');
    $html = reinstallNotePage($v2, 'ur');

    // The app's name sits in its own direction island (U+2068 … U+2069) inside the Urdu sentence.
    expect($html)->toContain("کیا آپ نے 24 دسمبر سے پہلے Android پر \u{2068}EchoLedger\u{2069} انسٹال کیا تھا؟")
        ->toContain('اپ لوڈ ہو چکی ریکارڈنگز سرور پر محفوظ رہتی ہیں۔')
        ->not->toContain('24 December');
})->with('reinstall site designs');
