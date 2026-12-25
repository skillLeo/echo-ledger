<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Whether a desktop updater signature (the .sig `tauri signer sign` writes) is one every installed app will take: made
 * with the key the apps trust (config downloads.updater_pubkey, as desktop/src-tauri/tauri.conf.json carries it), a
 * prehashed minisign signature of this very file (Ed25519 over its BLAKE2b-512), its trusted comment intact, and naming
 * this version (`version:<v>`, which the apps require). The same checks as desktop/scripts/check-updater-signature.mjs,
 * so publish-release refuses what the apps would refuse even when the release Mac's own check was skipped. Fails closed:
 * anything that can't be read is a problem.
 */
class UpdaterSignature
{
    /** @return list<string> what the command says when it refuses [$signature] for [$path] at [$version]; empty when it may go live */
    public function check(string $path, string $signature, string $version): array
    {
        return self::problems($path, $signature, $version, (string) config('downloads.updater_pubkey'));
    }

    /** @return list<string> why [$signature] is not the apps' signature of [$path] at [$version]; empty when it is */
    public static function problems(string $path, string $signature, string $version, string $publicKey): array
    {
        if (! function_exists('sodium_crypto_sign_verify_detached') || ! function_exists('sodium_crypto_generichash_init')) {
            return ['this server\'s PHP has no sodium extension, so the signature can\'t be checked'];
        }
        $key = self::publicKey($publicKey);
        if ($key === null) {
            return ['the apps\' updater key on this server (ECHOLEDGER_UPDATER_PUBKEY) is not a minisign public key'];
        }
        $sig = self::signature($signature);
        if ($sig === null) {
            return ['it is not an updater signature (tauri signer sign writes a base64 minisign signature)'];
        }

        $found = [];
        if (! hash_equals($key['id'], $sig['id'])) {
            $found[] = 'it was made with another key ('.self::keyId($sig['id']).'); the apps trust only '.self::keyId($key['id']);
        }
        $named = preg_match('/(?:^|\t)version:([^\t]+)/', $sig['trusted'], $m) === 1 ? $m[1] : null;
        if ($named !== $version) {
            $found[] = $named !== null ? "it was made for version {$named}, not {$version}" : "it names no version (the apps need version:{$version})";
        }
        if ($found !== []) {
            return $found;
        }
        if ($sig['algorithm'] !== 'ED') {
            return ["it is not a prehashed signature ({$sig['algorithm']}); tauri signer sign makes ED"];
        }
        $digest = self::blake2b($path);
        if ($digest === null || ! sodium_crypto_sign_verify_detached($sig['signature'], $digest, $key['key'])) {
            $found[] = 'it is not a signature of this file';
        }
        if (! sodium_crypto_sign_verify_detached($sig['global'], $sig['signature'].$sig['trusted'], $key['key'])) {
            $found[] = 'its trusted comment was changed';
        }

        return $found;
    }

    /**
     * A public key in tauri.conf.json's form (base64 of minisign's two-line key file) or the key file's own text.
     *
     * @return array{id: string, key: string}|null
     */
    public static function publicKey(string $value): ?array
    {
        $text = str_contains($value, 'minisign public key') ? $value : (string) base64_decode(trim($value), true);
        $lines = preg_split('/\r?\n/', trim($text)) ?: [];
        $blob = base64_decode((string) end($lines), true);
        if (! is_string($blob) || strlen($blob) !== 42 || substr($blob, 0, 2) !== 'Ed') {
            return null;
        }

        return ['id' => substr($blob, 2, 8), 'key' => substr($blob, 10, 32)];
    }

    /**
     * A .sig's text: base64 of minisign's four lines (untrusted comment, signature, trusted comment, global signature).
     *
     * @return array{algorithm: string, id: string, signature: string, trusted: string, global: string}|null
     */
    private static function signature(string $value): ?array
    {
        $decoded = base64_decode(trim($value), true);
        if (! is_string($decoded)) {
            return null;
        }
        $lines = preg_split('/\r?\n/', trim($decoded)) ?: [];
        if (count($lines) !== 4 || ! str_starts_with($lines[0], 'untrusted comment:') || ! str_starts_with($lines[2], 'trusted comment: ')) {
            return null;
        }
        $blob = base64_decode($lines[1], true);
        $global = base64_decode($lines[3], true);
        if (! is_string($blob) || ! is_string($global) || strlen($blob) !== 74 || strlen($global) !== 64) {
            return null;
        }

        return ['algorithm' => substr($blob, 0, 2), 'id' => substr($blob, 2, 8), 'signature' => substr($blob, 10, 64),
            'trusted' => substr($lines[2], strlen('trusted comment: ')), 'global' => $global];
    }

    /** The file's BLAKE2b-512, read in pieces; null when it can't be read. */
    private static function blake2b(string $path): ?string
    {
        $handle = is_file($path) ? fopen($path, 'rb') : false;
        if ($handle === false) {
            return null;
        }
        $state = sodium_crypto_generichash_init('', SODIUM_CRYPTO_GENERICHASH_BYTES_MAX);
        while (! feof($handle)) {
            $chunk = fread($handle, 1 << 20);
            if ($chunk === false) {
                fclose($handle);

                return null;
            }
            sodium_crypto_generichash_update($state, $chunk);
        }
        fclose($handle);

        return sodium_crypto_generichash_final($state, SODIUM_CRYPTO_GENERICHASH_BYTES_MAX);
    }

    /** The key id as minisign prints it (its 8 bytes, little-endian, in hex). */
    public static function keyId(string $id): string
    {
        return strtoupper(bin2hex(strrev($id)));
    }
}
