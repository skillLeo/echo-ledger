<?php

declare(strict_types=1);

use App\Models\AppRelease;
use App\Support\ApkCheck;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;

/*
 * Only a release build goes on the downloads page (after 2.2.0). The fixtures in tests/Fixtures/apk are tiny real APKs
 * (one empty application, no code, version 9.9.9, code 44) made with aapt2 and apksigner and signed with throwaway keys:
 * a release key, a key named "Android Debug", the debug key that signed the website's builds up to 2.2.0, and a release
 * key whose signing history (a v3 rotation proof) starts at a debug key. Since 2.0.0-ci the release key is the server's
 * (ECHOLEDGER_ANDROID_FINGERPRINTS): here the fixtures' throwaway release key, as settings write it.
 */

/** The SHA-256 of the throwaway release key the fixtures are signed with. */
const FIXTURE_RELEASE_CERT = '8e4740627ee0f9f5b94bd61b641cec98ed1255456aa987a9590de6cd93b286b8';

beforeEach(function (): void {
    Storage::fake('downloads');
    config(['echoledger.android_app.fingerprints' => [strtoupper(implode(':', str_split(FIXTURE_RELEASE_CERT, 2)))]]);
});

/** @param array<string, mixed> $options */
function publishApk(string $file, array $options = []): int
{
    return Artisan::call('echoledger:publish-release', ['file' => $file, '--platform' => 'android', '--app-version' => '9.9.9', ...$options]);
}

function apkFixture(string $name): string
{
    return base_path('tests/Fixtures/apk/'.$name.'.apk');
}

it('publishes a release build signed with APK Signature Scheme v3, or v2 alone', function (string $fixture) {
    expect(ApkCheck::problems(apkFixture($fixture)))->toBe([]);

    expect(publishApk(apkFixture($fixture), ['--code' => 44]))->toBe(0, Artisan::output());
    Storage::disk('downloads')->assertExists('android/EchoLedger-9.9.9.apk');
})->with(['v3' => 'release-signed', 'v2 only' => 'v2-only-signed']);

it('refuses a debug, test-only, unsigned or debug-key build and keeps it off the downloads page', function (string $fixture, string $reason) {
    expect(ApkCheck::problems(apkFixture($fixture)))->toBe([$reason]);

    expect(publishApk(apkFixture($fixture), ['--code' => 44]))->toBe(1);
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
    expect(publishApk($path, ['--code' => 44]))->toBe(1);
    expect(ApkCheck::version($path))->toBeNull();
    unlink($path);
});

it('refuses a build signed with any key but the release key, and refuses all while the server names none', function () {
    config(['echoledger.android_app.fingerprints' => [str_repeat('ab', 32)]]);
    $other = 'it is signed with another key (SHA-256 '.FIXTURE_RELEASE_CERT.'), not the release key';
    expect(ApkCheck::problems(apkFixture('release-signed')))->toBe([$other])
        ->and(ApkCheck::problems(apkFixture('v2-only-signed')))->toBe([$other]);
    expect(publishApk(apkFixture('release-signed')))->toBe(1);
    expect(Artisan::output())->toContain($other);

    foreach ([[], [''], ['not a digest']] as $none) {
        config(['echoledger.android_app.fingerprints' => $none]);
        expect(ApkCheck::problems(apkFixture('release-signed')))->toBe(['this server has no release key set (ECHOLEDGER_ANDROID_FINGERPRINTS, the release key\'s SHA-256), so it can\'t tell the release build']);
    }
    expect(AppRelease::query()->count())->toBe(0);

    // One of several (a key rotation): the release key may be any listed one, in any case.
    config(['echoledger.android_app.fingerprints' => [str_repeat('AB', 32), FIXTURE_RELEASE_CERT]]);
    expect(ApkCheck::problems(apkFixture('release-signed')))->toBe([]);
});

it('takes the version code and name from the APK itself, never as typed', function () {
    expect(ApkCheck::version(apkFixture('release-signed')))->toBe(['code' => 44, 'name' => '9.9.9']);

    // Without --code: the APK's own.
    expect(publishApk(apkFixture('release-signed')))->toBe(0, Artisan::output());
    expect(AppRelease::query()->sole()->code)->toBe(44);

    // A code that disagrees, or another version, is refused and changes nothing.
    expect(publishApk(apkFixture('release-signed'), ['--code' => 45]))->toBe(1);
    expect(Artisan::output())->toContain("This APK's version code is 44, not 45.");
    expect(publishApk(apkFixture('release-signed'), ['--code' => '44; rm']))->toBe(1);
    expect(publishApk(apkFixture('release-signed'), ['--app-version' => '2.3.0', '--code' => 44]))->toBe(1);
    expect(Artisan::output())->toContain('This APK is version 9.9.9, not 2.3.0.');
    expect(AppRelease::query()->sole()->code)->toBe(44)
        ->and(Storage::disk('downloads')->allFiles())->toBe(['android/EchoLedger-9.9.9.apk']);
});

it('knows the old debug certificate by the digest every 2.2.0 install was signed with', function () {
    expect(ApkCheck::OLD_DEBUG_CERT)->toBe('d217d196652559760dc0a9f2380a0169ff1e07ccaf2093ff6deb597ab1271415');
});
