<?php

declare(strict_types=1);

namespace App\Services\Backup;

use RuntimeException;

/**
 * Encrypts a database backup before it leaves the server (QA-H01), with libsodium's secretstream (XChaCha20-Poly1305)
 * in 1 MiB pieces, so a big dump never sits in memory and a file cut short or changed anywhere fails to open. The key is
 * BACKUP_ENCRYPTION_KEY (32 random bytes, base64), kept in the owner's password manager too: without it a backup cannot
 * be opened. `php artisan echoledger:backup-decrypt` opens one for a restore.
 *
 * File: "ELBK0001", the stream's 24-byte header, then pieces of [4-byte big-endian length][encrypted piece]; the last
 * piece carries the final tag.
 */
final class BackupCipher
{
    public const MAGIC = 'ELBK0001';

    private const PIECE = 1024 * 1024;

    public function __construct(private readonly string $key) {}

    /** The configured key, or null when BACKUP_ENCRYPTION_KEY is not set (or is not 32 bytes). */
    public static function configured(): ?self
    {
        $raw = trim((string) config('echoledger.backup.key'));
        if ($raw === '') {
            return null;
        }
        $key = base64_decode(str_starts_with($raw, 'base64:') ? substr($raw, 7) : $raw, true);

        return is_string($key) && strlen($key) === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES ? new self($key) : null;
    }

    /** A checksum of [$text] that only a holder of the key can make. */
    public function sum(string $text): string
    {
        return hash_hmac('sha256', $text, $this->key);
    }

    public function encryptFile(string $source, string $target): void
    {
        [$in, $out] = $this->open($source, $target);
        try {
            [$state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push($this->key);
            fwrite($out, self::MAGIC.$header);
            $piece = (string) fread($in, self::PIECE);
            do {
                $next = feof($in) ? '' : (string) fread($in, self::PIECE);
                $last = $next === '' && feof($in);
                $sealed = sodium_crypto_secretstream_xchacha20poly1305_push($state, $piece, '',
                    $last ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE);
                fwrite($out, pack('N', strlen($sealed)).$sealed);
                $piece = $next;
            } while (! $last);
        } finally {
            fclose($in);
            fclose($out);
        }
    }

    public function decryptFile(string $source, string $target): void
    {
        [$in, $out] = $this->open($source, $target);
        try {
            if (fread($in, strlen(self::MAGIC)) !== self::MAGIC) {
                throw new RuntimeException('This is not an encrypted backup.');
            }
            $header = (string) fread($in, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES);
            if (strlen($header) !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES) {
                throw new RuntimeException('The backup is cut short.');
            }
            $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull($header, $this->key);
            $final = false;
            while (! $final) {
                $length = fread($in, 4);
                if (! is_string($length) || strlen($length) !== 4) {
                    throw new RuntimeException('The backup is cut short.');
                }
                $size = (int) unpack('N', $length)[1];
                $sealed = $size > 0 && $size <= self::PIECE + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES ? (string) fread($in, $size) : '';
                $opened = strlen($sealed) === $size ? sodium_crypto_secretstream_xchacha20poly1305_pull($state, $sealed) : false;
                if ($opened === false) {
                    throw new RuntimeException('The backup is damaged or the key is wrong.');
                }
                [$plain, $tag] = $opened;
                fwrite($out, $plain);
                $final = $tag === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL;
            }
            if (fread($in, 1) !== '') {
                throw new RuntimeException('The backup has data after its end.');
            }
        } catch (RuntimeException $e) {
            fclose($out);
            @unlink($target);

            throw $e;
        } finally {
            fclose($in);
            if (is_resource($out)) {
                fclose($out);
            }
        }
    }

    /** @return array{0: resource, 1: resource} */
    private function open(string $source, string $target): array
    {
        $in = @fopen($source, 'rb');
        if ($in === false) {
            throw new RuntimeException("Cannot read {$source}.");
        }
        $out = @fopen($target, 'wb');
        if ($out === false) {
            fclose($in);

            throw new RuntimeException("Cannot write {$target}.");
        }
        @chmod($target, 0600);

        return [$in, $out];
    }
}
