<?php

declare(strict_types=1);

use App\Models\AppRelease;
use App\Support\ApkCheck;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;

/*
 * Only a release build goes on the downloads page (after 2.2.0). The fixtures in tests/Fixtures/apk are tiny real APKs
 * (one empty application, no code) made with aapt2 and apksigner and signed with throwaway keys: a release key, a key
 * named "Android Debug", the debug key that signed the website's builds up to 2.2.0, and a release key whose signing
 * history (a v3 rotation proof) starts at a debug key.
 */

beforeEach(function (): void {
    Storage::fake('downloads');
});

function apkFixture(string $name): string
{
    return base_path('tests/Fixtures/apk/'.$name.'.apk');
}

it('publishes a release build signed with APK Signature Scheme v3, or v2 alone', function (string $fixture) {
    expect(ApkCheck::problems(apkFixture($fixture)))->toBe([]);

    expect(Artisan::call('echoledger:publish-release', ['file' => apkFixture($fixture), '--platform' => 'android', '--app-version' => '2.3.0', '--code' => 44]))
        ->toBe(0, Artisan::output());
    Storage::disk('downloads')->assertExists('android/EchoLedger-2.3.0.apk');
})->with(['v3' => 'release-signed', 'v2 only' => 'v2-only-signed']);

it('refuses a debug, test-only, unsigned or debug-key build and keeps it off the downloads page', function (string $fixture, string $reason) {
    expect(ApkCheck::problems(apkFixture($fixture)))->toBe([$reason]);

    expect(Artisan::call('echoledger:publish-release', ['file' => apkFixture($fixture), '--platform' => 'android', '--app-version' => '2.3.0', '--code' => 44]))
        ->toBe(1);
    expect(Artisan::output())->toContain("This APK can't go on the downloads page: {$reason}.")->toContain('mobile/RELEASE.md');
    expect(AppRelease::query()->count())->toBe(0);
    expect(Storage::disk('downloads')->allFiles())->toBe([]);
})->with([
    'debuggable' => ['debuggable', 'it is debuggable (a debug build)'],
    'test-only' => ['test-only', 'it is marked test-only'],
    'unsigned' => ['unsigned', 'it is not signed with APK Signature Scheme v2 or v3'],
    'a key named Android Debug' => ['debug-key-signed', 'it is signed with an Android debug key, or one is in its signing history'],
    'the old debug key, by its digest' => ['old-debug-key-signed', 'it is signed with an Android debug key, or one is in its signing history'],
    'a debug key in the signing history' => ['debug-key-in-lineage', 'it is signed with an Android debug key, or one is in its signing history'],
]);

it('refuses a file that is not an APK at all', function () {
    $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'echoledger-not-an-apk-'.bin2hex(random_bytes(4)).'.apk';
    file_put_contents($path, 'not a zip');

    expect(ApkCheck::problems($path))->toBe(['it is not an APK (no AndroidManifest.xml could be read)']);
    expect(Artisan::call('echoledger:publish-release', ['file' => $path, '--platform' => 'android', '--app-version' => '2.3.0', '--code' => 44]))->toBe(1);
    unlink($path);
});

it('knows the old debug certificate by the digest every 2.2.0 install was signed with', function () {
    expect(ApkCheck::OLD_DEBUG_CERT)->toBe('d217d196652559760dc0a9f2380a0169ff1e07ccaf2093ff6deb597ab1271415');
});
