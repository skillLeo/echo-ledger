<?php

declare(strict_types=1);

use App\Models\AppRelease;
use App\Support\UpdaterSignature;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;

/*
 * A desktop build's updater signature goes live only when every installed app will take it (since 2.0.0-ci): the apps'
 * key, a prehashed minisign signature of that very file, its trusted comment intact and naming the version, the same
 * checks as desktop/scripts/check-updater-signature.mjs. The keys here are throwaway ones made with sodium, signing the
 * way `tauri signer sign` does.
 */

beforeEach(function (): void {
    Storage::fake('downloads');
    $this->key = updaterKey();
    config(['downloads.updater_pubkey' => $this->key['public']]);
});

/**
 * A throwaway updater key: its id, secret key and public key as tauri.conf.json carries it.
 *
 * @return array{id: string, secret: string, public: string}
 */
function updaterKey(?string $id = null): array
{
    $pair = sodium_crypto_sign_keypair();
    $id ??= random_bytes(8);
    $text = 'untrusted comment: minisign public key: '.UpdaterSignature::keyId($id)."\n".base64_encode('Ed'.$id.sodium_crypto_sign_publickey($pair))."\n";

    return ['id' => $id, 'secret' => sodium_crypto_sign_secretkey($pair), 'public' => base64_encode($text)];
}

/**
 * [$key]'s .sig of [$bytes] as tauri signer writes it; [$trusted] is its trusted comment, [$algorithm] ED (prehashed)
 * unless a test says otherwise, [$edit] changes the trusted comment after signing.
 *
 * @param  array{id: string, secret: string, public: string}  $key
 */
function updaterSig(array $key, string $bytes, string $trusted, string $algorithm = 'ED', ?string $edit = null): string
{
    $message = $algorithm === 'ED' ? sodium_crypto_generichash($bytes, '', SODIUM_CRYPTO_GENERICHASH_BYTES_MAX) : $bytes;
    $signature = sodium_crypto_sign_detached($message, $key['secret']);
    $global = sodium_crypto_sign_detached($signature.$trusted, $key['secret']);
    $lines = "untrusted comment: signature from tauri secret key\n".base64_encode($algorithm.$key['id'].$signature)."\n"
        .'trusted comment: '.($edit ?? $trusted)."\n".base64_encode($global)."\n";

    return base64_encode($lines);
}

/** A file holding [$contents] in a folder of its own, named [$name]. */
function signedReleaseFile(string $name, string $contents): string
{
    $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'echoledger-signed-'.bin2hex(random_bytes(6));
    mkdir($dir);
    file_put_contents($dir.DIRECTORY_SEPARATOR.$name, $contents);

    return $dir.DIRECTORY_SEPARATOR.$name;
}

function versionComment(string $version): string
{
    return "timestamp:1766563200\tfile:EchoLedger_{$version}_x64-setup.exe\tversion:{$version}";
}

/** @param array<string, mixed> $options */
function publishSigned(string $file, string $signature, array $options = []): int
{
    return Artisan::call('echoledger:publish-release', ['file' => $file, '--platform' => 'windows', '--app-version' => '2.3.0',
        '--signature' => signedReleaseFile('build.exe.sig', $signature), ...$options]);
}

it('publishes a Windows build whose signature every installed app will take', function () {
    $exe = signedReleaseFile('build.exe', 'windows 2.3.0');
    $sig = updaterSig($this->key, 'windows 2.3.0', versionComment('2.3.0'));

    expect(UpdaterSignature::problems($exe, $sig, '2.3.0', $this->key['public']))->toBe([]);
    expect(publishSigned($exe, $sig))->toBe(0, Artisan::output());
    expect(AppRelease::query()->sole()->signature)->toBe($sig);
});

it('checks a Mac build\'s signature against the updater archive, not the disk image', function () {
    $dmg = signedReleaseFile('build.dmg', 'mac disk image');
    $archive = signedReleaseFile('build.app.tar.gz', 'mac app archive');
    $options = ['--platform' => 'macos-arm', '--updater-file' => $archive];

    expect(publishSigned($dmg, updaterSig($this->key, 'mac disk image', versionComment('2.3.0')), $options))->toBe(1);
    expect(Artisan::output())->toContain('The installed apps would refuse this updater signature: it is not a signature of this file.');
    expect(publishSigned($dmg, updaterSig($this->key, 'mac app archive', versionComment('2.3.0')), $options))->toBe(0, Artisan::output());
});

it('refuses what an installed app would refuse, and keeps it off the downloads page', function (Closure $make, string $reason) {
    $exe = signedReleaseFile('build.exe', 'windows 2.3.0');
    $sig = $make($this->key);

    expect(UpdaterSignature::problems($exe, $sig, '2.3.0', $this->key['public']))->not->toBe([])
        ->and(implode('; ', UpdaterSignature::problems($exe, $sig, '2.3.0', $this->key['public'])))->toContain($reason);
    expect(publishSigned($exe, $sig))->toBe(1);
    expect(Artisan::output())->toContain('The installed apps would refuse this updater signature: ')->toContain($reason)->toContain('desktop/RELEASE.md');
    expect(AppRelease::query()->count())->toBe(0)
        ->and(Storage::disk('downloads')->allFiles())->toBe([]);
})->with([
    'another key' => [fn (array $key): string => updaterSig($other = updaterKey(), 'windows 2.3.0', versionComment('2.3.0')),
        'it was made with another key'],
    'another version' => [fn (array $key): string => updaterSig($key, 'windows 2.3.0', versionComment('2.2.9')), 'it was made for version 2.2.9, not 2.3.0'],
    'no version' => [fn (array $key): string => updaterSig($key, 'windows 2.3.0', "timestamp:1766563200\tfile:build.exe"),
        'it names no version (the apps need version:2.3.0)'],
    'another file' => [fn (array $key): string => updaterSig($key, 'windows 2.3.0, changed', versionComment('2.3.0')), 'it is not a signature of this file'],
    'an edited trusted comment' => [fn (array $key): string => updaterSig($key, 'windows 2.3.0', versionComment('2.3.0'),
        edit: str_replace('1766563200', '1766563201', versionComment('2.3.0'))), 'its trusted comment was changed'],
    'not prehashed' => [fn (array $key): string => updaterSig($key, 'windows 2.3.0', versionComment('2.3.0'), 'Ed'), 'it is not a prehashed signature (Ed)'],
    'another key carrying our key id' => [fn (array $key): string => updaterSig(updaterKey($key['id']), 'windows 2.3.0', versionComment('2.3.0')),
        'it is not a signature of this file'],
    'not a signature' => [fn (array $key): string => base64_encode('garbage'), 'it is not an updater signature'],
]);

it('refuses every signature while the server\'s updater key is not a key', function () {
    config(['downloads.updater_pubkey' => 'not a key']);
    $exe = signedReleaseFile('build.exe', 'windows 2.3.0');

    expect(publishSigned($exe, updaterSig($this->key, 'windows 2.3.0', versionComment('2.3.0'))))->toBe(1);
    expect(Artisan::output())->toContain('(ECHOLEDGER_UPDATER_PUBKEY) is not a minisign public key');
});

it('trusts the key the apps ship with by default', function () {
    config(['downloads.updater_pubkey' => null]);
    $default = (require config_path('downloads.php'))['updater_pubkey'];
    $key = UpdaterSignature::publicKey((string) $default);

    expect($key)->not->toBeNull()
        ->and(UpdaterSignature::keyId((string) $key['id']))->toBe('FBF4156A0A9B5B35');
    $conf = dirname(base_path()).'/desktop/src-tauri/tauri.conf.json';
    if (is_file($conf)) {
        expect(json_decode((string) file_get_contents($conf), true)['plugins']['updater']['pubkey'])->toBe($default);
    }
});
