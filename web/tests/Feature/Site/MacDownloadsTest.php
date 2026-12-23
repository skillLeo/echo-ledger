<?php

declare(strict_types=1);

use App\Models\AppRelease;
use App\Services\InterfaceFlags;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;

/*
 * The downloads page offers the Mac with an Apple chip first, and the Intel build only as a small "Older Intel Mac?"
 * line under it, so nobody takes the Intel build by mistake (on an Apple chip it runs through Rosetta, which macOS 28
 * drops). Without an Apple chip build, the Intel build keeps its own card. The same in the new and the old site, in
 * English and Urdu.
 */

beforeEach(function (): void {
    Storage::fake('downloads');
});

/** Publishes a Mac build of [$version] for [$platform] with [$contents]. */
function macBuild(string $platform, string $version, string $contents): void
{
    $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'echoledger-mac-'.bin2hex(random_bytes(6));
    mkdir($dir);
    $file = $dir.DIRECTORY_SEPARATOR.'build.dmg';
    file_put_contents($file, $contents);
    expect(Artisan::call('echoledger:publish-release', ['file' => $file, '--platform' => $platform, '--app-version' => $version]))
        ->toBe(0, Artisan::output());
}

/** The downloads page in the new design or the old one, in English or Urdu. */
function macDownloadsPage(bool $v2, string $lang = 'en'): string
{
    app(InterfaceFlags::class)->set('ui_v2.website', $v2, 0, [], []);

    return (string) test()->get('/downloads'.($lang === 'ur' ? '?lang=ur' : ''))->assertOk()->getContent();
}

dataset('site designs', ['new site' => [true], 'old site' => [false]]);

it('names the Macs by their chip', function () {
    expect(AppRelease::LABELS[AppRelease::MAC_ARM])->toBe('Mac with Apple chip, M1 or newer')
        ->and(AppRelease::LABELS[AppRelease::MAC_INTEL])->toBe('Mac with Intel chip');
});

it('keeps the short names, without commas, in the staff check', function () {
    expect(AppRelease::CHECK_NAMES[AppRelease::MAC_ARM])->toBe('Mac (Apple silicon)')
        ->and(AppRelease::CHECK_NAMES[AppRelease::MAC_INTEL])->toBe('Mac (Intel)')
        ->and(array_keys(AppRelease::CHECK_NAMES))->toBe(AppRelease::PLATFORMS)
        ->and(implode('', AppRelease::CHECK_NAMES))->not->toContain(',');
});

it('offers the Apple chip build first and the Intel build as a small line under it', function (bool $v2) {
    macBuild(AppRelease::MAC_ARM, '1.6.0', 'apple chip');
    macBuild(AppRelease::MAC_INTEL, '1.6.0', 'intel chip');
    $html = macDownloadsPage($v2);

    $apple = strpos($html, 'Mac with Apple chip, M1 or newer');
    $older = strpos($html, 'Older Intel Mac?');
    expect($apple)->not->toBeFalse()
        ->and($older)->toBeGreaterThan($apple)
        // The Intel build has no card and no heading of its own: only its line, with its link, size and SHA-256.
        ->and($html)->not->toContain('Mac with Intel chip')
        ->and(substr_count($html, 'data-intel-build'))->toBe(1)
        ->and(substr($html, $older, 600))->toContain('Download the Intel version')->toContain('mac-intel')->toContain(hash('sha256', 'intel chip'))
        ->and($html)->toContain(hash('sha256', 'apple chip'));
})->with('site designs');

it('keeps a card for the Intel build while there is no Apple chip build', function (bool $v2) {
    macBuild(AppRelease::MAC_INTEL, '1.6.0', 'intel chip');
    $html = macDownloadsPage($v2);

    expect($html)->toContain('Mac with Intel chip')->not->toContain('Older Intel Mac?')->not->toContain('data-intel-build')
        ->and($html)->toContain(hash('sha256', 'intel chip'));
})->with('site designs');

it('says it in Urdu too', function (bool $v2) {
    macBuild(AppRelease::MAC_ARM, '1.6.0', 'apple chip');
    macBuild(AppRelease::MAC_INTEL, '1.6.0', 'intel chip');
    $html = macDownloadsPage($v2, 'ur');

    expect($html)->toContain('Apple چپ والا Mac، M1 یا اس سے نیا')
        ->toContain('پرانا Intel Mac ہے؟')
        ->toContain('Intel ورژن ڈاؤن لوڈ کریں')
        ->not->toContain('Older Intel Mac?');
})->with('site designs');
