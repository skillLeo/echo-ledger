<?php

declare(strict_types=1);

use App\Filament\Support\SettingsContext;
use App\Models\AppRelease;
use App\Support\ApkCheck;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * Get the apps, where a new account lands, follows the downloads page's two settings: with the Windows app's Store
 * listing set (owner decision 3), the Windows row opens the Store and the installer is a small line under it; and
 * while the reinstall line is on (SN-12), the Android row says that a phone build from before 24 December must be
 * uninstalled first. In classic and in the new frame, and in Urdu in the new frame.
 */

require_once __DIR__.'/Support/parity_world.php';

beforeEach(function () {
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
    Filament::setCurrentPanel('app');
    $this->person = Fx::user();
});

/** Publishes version 1.6.0 for [$platform], a file of [$contents]. */
function appsStorePublish(string $platform, string $contents): void
{
    $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'echoledger-apps-store-'.bin2hex(random_bytes(6));
    mkdir($dir);
    $file = $dir.DIRECTORY_SEPARATOR.'build.'.($platform === AppRelease::ANDROID ? 'apk' : 'exe');
    file_put_contents($file, $contents);
    $options = ['file' => $file, '--platform' => $platform, '--app-version' => '1.6.0', ...($platform === AppRelease::ANDROID ? ['--code' => 160] : [])];
    expect(Artisan::call('echoledger:publish-release', $options))->toBe(0, Artisan::output());
}

/** Get the apps in classic or the new frame, with the console in [$language]. */
function appsStorePage(object $test, bool $v2, string $language = 'en'): string
{
    webParityDesign($v2);
    $prefs = is_array($test->person->console_preferences) ? $test->person->console_preferences : [];
    $prefs['shell'] = ['app_language' => $language];
    $test->person->forceFill(['console_preferences' => $prefs])->save();
    app('auth')->forgetGuards();
    SettingsContext::forget();

    return (string) $test->actingAs($test->person->fresh(), 'web')->get('/app/get-the-apps')->assertOk()->getContent();
}

/** The address of [$platform]'s newest build, as the page writes it. */
function appsStoreFile(string $platform): string
{
    return e(route('downloads.file', ['name' => AppRelease::latest($platform)->file_name]));
}

const APPS_STORE_LISTING = 'https://apps.microsoft.com/detail/9NTESTLISTING';

const APPS_REINSTALL_EN = 'Installed EchoLedger on Android before 24 December? Let its recordings finish uploading, then uninstall it and install this one. Uploaded recordings stay safe on the server.';

dataset('get the apps store designs', ['classic' => [false], 'new frame' => [true]]);

it('keeps the installer as the Windows button while there is no Store listing', function (bool $v2) {
    config(['downloads.windows_store_url' => null]);
    appsStorePublish(AppRelease::WINDOWS, 'windows');
    $html = appsStorePage($this, $v2);

    expect($html)->not->toContain('Microsoft Store')->not->toContain('data-windows-installer')
        ->and(preg_match('~<a\b[^>]*href="'.preg_quote(appsStoreFile(AppRelease::WINDOWS), '~').'"[^>]*class="[^"]*fi-btn~s', $html)
            + preg_match('~<a\b[^>]*class="[^"]*fi-btn[^"]*"[^>]*href="'.preg_quote(appsStoreFile(AppRelease::WINDOWS), '~').'"~s', $html))->toBe(1);
})->with('get the apps store designs');

it('opens the Store from the Windows row and keeps the installer as a small line under it', function (bool $v2) {
    config(['downloads.windows_store_url' => APPS_STORE_LISTING]);
    appsStorePublish(AppRelease::WINDOWS, 'windows');
    appsStorePublish(AppRelease::ANDROID, 'android');
    $html = appsStorePage($this, $v2);

    $store = strpos($html, 'href="'.APPS_STORE_LISTING.'"');
    $installer = strpos($html, 'href="'.appsStoreFile(AppRelease::WINDOWS).'"');
    expect($html)->toContain('Get it from Microsoft Store')
        ->and($store)->not->toBeFalse()
        ->and($installer)->toBeGreaterThan($store)
        ->and(substr_count($html, 'data-windows-installer'))->toBe(1)
        ->and(substr($html, $installer - 300, 900))->toContain('Download the installer')
        ->toContain('Windows may warn about the installer; the Store version updates itself.')
        // The installer is a link in the small line, not a button.
        ->and(preg_match('~<a\b[^>]*class="[^"]*fi-btn[^"]*"[^>]*href="'.preg_quote(appsStoreFile(AppRelease::WINDOWS), '~').'"~s', $html))->toBe(0)
        // Only Windows: the phone keeps its Download row.
        ->and($html)->toContain('href="'.appsStoreFile(AppRelease::ANDROID).'"');
})->with('get the apps store designs');

it('tells people with an older phone build to reinstall, under the Android row, until staff turn it off', function (bool $v2) {
    appsStorePublish(AppRelease::ANDROID, 'android');
    appsStorePublish(AppRelease::WINDOWS, 'windows');
    $html = appsStorePage($this, $v2);

    $android = strpos($html, 'href="'.appsStoreFile(AppRelease::ANDROID).'"');
    $note = strpos($html, APPS_REINSTALL_EN);
    expect(substr_count($html, 'data-android-reinstall'))->toBe(1)
        ->and($note)->toBeGreaterThan($android)
        ->and($note)->toBeLessThan(strpos($html, 'href="'.appsStoreFile(AppRelease::WINDOWS).'"'));

    config(['downloads.android_reinstall_note' => false]);
    expect(appsStorePage($this, $v2))->not->toContain('data-android-reinstall')->not->toContain('24 December');
})->with('get the apps store designs');

it('has no reinstall line without an Android build', function (bool $v2) {
    appsStorePublish(AppRelease::WINDOWS, 'windows');

    expect(appsStorePage($this, $v2))->not->toContain('data-android-reinstall');
})->with('get the apps store designs');

it('says both in Urdu in the new frame', function () {
    config(['downloads.windows_store_url' => APPS_STORE_LISTING]);
    appsStorePublish(AppRelease::WINDOWS, 'windows');
    appsStorePublish(AppRelease::ANDROID, 'android');
    $html = appsStorePage($this, true, 'ur');

    expect($html)->toContain('اسے Microsoft Store سے حاصل کریں')
        ->toContain('انسٹالر ڈاؤن لوڈ کریں')
        ->toContain('انسٹالر پر Windows خبردار کر سکتا ہے؛ Store والا ورژن خود اپ ڈیٹ ہوتا ہے۔')
        ->toContain('اپ لوڈ ہو چکی ریکارڈنگز سرور پر محفوظ رہتی ہیں۔')
        ->not->toContain('Get it from Microsoft Store')->not->toContain('24 December');
});
