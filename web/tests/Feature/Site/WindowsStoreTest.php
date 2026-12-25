<?php

declare(strict_types=1);

use App\Models\AppRelease;
use App\Services\InterfaceFlags;
use App\Support\ApkCheck;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;

/*
 * Owner decision 3: once the Windows app is in the Microsoft Store, the downloads page's Windows button opens the Store
 * listing (it updates itself, and Windows trusts it), and the installer stays as a smaller "Download the installer"
 * with one line on why. Until the listing's address is set (ECHOLEDGER_WINDOWS_STORE_URL) the installer keeps the
 * button. The same in the new and the old site, in English and Urdu.
 */

/** A Store listing's address, as staff would set it. */
function storeListingUrl(): string
{
    return 'https://apps.microsoft.com/detail/9NTESTLISTING';
}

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
function storeBuild(string $platform, string $contents): void
{
    $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'echoledger-store-'.bin2hex(random_bytes(6));
    mkdir($dir);
    $file = $dir.DIRECTORY_SEPARATOR.'build.'.match ($platform) {
        AppRelease::WINDOWS => 'exe',
        AppRelease::ANDROID => 'apk',
        default => 'dmg',
    };
    file_put_contents($file, $contents);
    $options = ['file' => $file, '--platform' => $platform, '--app-version' => '1.6.0', ...($platform === AppRelease::ANDROID ? ['--code' => 160] : [])];
    expect(Artisan::call('echoledger:publish-release', $options))->toBe(0, Artisan::output());
}

/** The downloads page in the new design or the old one, in English or Urdu. */
function storeDownloadsPage(bool $v2, string $lang = 'en'): string
{
    app(InterfaceFlags::class)->set('ui_v2.website', $v2, 0, [], []);

    return (string) test()->get('/downloads'.($lang === 'ur' ? '?lang=ur' : ''))->assertOk()->getContent();
}

dataset('store site designs', ['new site' => [true], 'old site' => [false]]);

it('keeps the installer as the Windows button while there is no Store listing', function (bool $v2) {
    config(['downloads.windows_store_url' => null]);
    storeBuild(AppRelease::WINDOWS, 'windows');
    $html = storeDownloadsPage($v2);
    $installer = e(route('downloads.file', ['name' => AppRelease::latest(AppRelease::WINDOWS)->file_name]));

    expect($html)->not->toContain('Microsoft Store')->not->toContain('Download the installer')->not->toContain('data-windows-installer')
        // The button says which build it is for, to a screen reader as well (KeyboardNamesTest).
        ->and($html)->toMatch('~<a class="(s-btn s-btn-primary|button)" href="'.preg_quote($installer, '~').'" download aria-label="Download for Windows">Download</a>~');
})->with('store site designs');

it('opens the Store first and offers the installer as a smaller second way, with why', function (bool $v2) {
    config(['downloads.windows_store_url' => storeListingUrl()]);
    storeBuild(AppRelease::WINDOWS, 'windows');
    storeBuild(AppRelease::ANDROID, 'android');
    $html = storeDownloadsPage($v2);
    $installer = e(route('downloads.file', ['name' => AppRelease::latest(AppRelease::WINDOWS)->file_name]));

    $store = strpos($html, 'href="'.storeListingUrl().'"');
    $second = strpos($html, 'href="'.$installer.'"');
    expect($html)->toMatch('~<a class="(s-btn s-btn-primary|button)" href="'.preg_quote(storeListingUrl(), '~').'" rel="noopener">Get it from Microsoft Store</a>~')
        ->and($store)->not->toBeFalse()
        ->and($second)->toBeGreaterThan($store)
        // The installer is a link in a quiet line, not a button, with its SHA-256 and the one line on why the Store.
        ->and(substr_count($html, 'data-windows-installer'))->toBe(1)
        ->and(substr($html, $second - 200, 1200))->toContain('Download the installer')
        ->toContain(hash('sha256', 'windows'))
        ->toContain('Windows may warn about the installer; the Store version updates itself.')
        ->not->toMatch('~class="(s-btn[^"]*|button)" href="'.preg_quote($installer, '~').'"~')
        // Only Windows: the phone keeps its own Download button.
        ->and($html)->toContain(e(route('downloads.file', ['name' => AppRelease::latest(AppRelease::ANDROID)->file_name])));
})->with('store site designs');

it('says it in Urdu too', function (bool $v2) {
    config(['downloads.windows_store_url' => storeListingUrl()]);
    storeBuild(AppRelease::WINDOWS, 'windows');
    $html = storeDownloadsPage($v2, 'ur');

    expect($html)->toContain('اسے Microsoft Store سے حاصل کریں')
        ->toContain('انسٹالر ڈاؤن لوڈ کریں')
        ->toContain('انسٹالر پر Windows خبردار کر سکتا ہے؛ Store والا ورژن خود اپ ڈیٹ ہوتا ہے۔')
        ->not->toContain('Get it from Microsoft Store')->not->toContain('Download the installer');
})->with('store site designs');
