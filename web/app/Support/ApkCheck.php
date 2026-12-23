<?php

declare(strict_types=1);

namespace App\Support;

use ZipArchive;

/**
 * What makes a phone build unfit for the downloads page (after 2.2.0): a debuggable or test-only manifest, no APK
 * Signature Scheme v2 or v3 signature, or a signature (or a signing-key history) that names an Android debug key. Read
 * straight from the APK: its binary AndroidManifest.xml and the APK Signing Block before the zip's central directory.
 */
class ApkCheck
{
    /** SHA-256 of the debug certificate that signed the website's builds up to 2.2.0. */
    public const OLD_DEBUG_CERT = 'd217d196652559760dc0a9f2380a0169ff1e07ccaf2093ff6deb597ab1271415';

    private const ATTR_DEBUGGABLE = 0x0101000F;

    private const ATTR_TEST_ONLY = 0x01010272;

    private const BLOCK_V2 = 0x7109871A;

    private const BLOCK_V3 = 0xF05368C0;

    private const BLOCK_V31 = 0x1B93AD61;

    private const PROOF_OF_ROTATION = 0x3BA06F8C;

    /** @return list<string> what the command says when it refuses [$path]; empty when it may be published */
    public function check(string $path): array
    {
        return self::problems($path);
    }

    /** @return list<string> each reason the build must not be published; empty when it may be */
    public static function problems(string $path): array
    {
        $problems = [];
        $manifest = self::manifest($path);
        if ($manifest === null) {
            return ['it is not an APK (no AndroidManifest.xml could be read)'];
        }
        $flags = self::flags($manifest);
        if ($flags[self::ATTR_DEBUGGABLE] ?? false) {
            $problems[] = 'it is debuggable (a debug build)';
        }
        if ($flags[self::ATTR_TEST_ONLY] ?? false) {
            $problems[] = 'it is marked test-only';
        }

        $certificates = self::signerCertificates((string) file_get_contents($path));
        if ($certificates === []) {
            $problems[] = 'it is not signed with APK Signature Scheme v2 or v3';
        }
        foreach ($certificates as $der) {
            if (self::isDebugCertificate($der)) {
                $problems[] = 'it is signed with an Android debug key, or one is in its signing history';
                break;
            }
        }

        return $problems;
    }

    private static function manifest(string $path): ?string
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            return null;
        }
        $bytes = $zip->getFromName('AndroidManifest.xml');
        $zip->close();

        return is_string($bytes) && strlen($bytes) >= 8 && self::u16($bytes, 0) === 0x0003 ? $bytes : null;
    }

    /**
     * The boolean attributes set anywhere in a binary XML document, by resource id. A value that is not a plain
     * boolean (a reference, for one) counts as set: it cannot be told apart here, so the build is refused.
     *
     * @return array<int, bool>
     */
    private static function flags(string $xml): array
    {
        $resourceIds = [];
        $flags = [];
        $offset = self::u16($xml, 2);
        $end = min(strlen($xml), self::u32($xml, 4));
        while ($offset + 8 <= $end) {
            $type = self::u16($xml, $offset);
            $headerSize = self::u16($xml, $offset + 2);
            $size = self::u32($xml, $offset + 4);
            if ($size < 8 || $offset + $size > $end) {
                break;
            }
            if ($type === 0x0180) { // resource map: attribute name index → resource id
                for ($i = $offset + 8; $i + 4 <= $offset + $size; $i += 4) {
                    $resourceIds[] = self::u32($xml, $i);
                }
            } elseif ($type === 0x0102) { // start element
                $ext = $offset + $headerSize;
                $start = self::u16($xml, $ext + 8);
                $attrSize = self::u16($xml, $ext + 10);
                $count = self::u16($xml, $ext + 12);
                for ($a = 0; $a < $count; $a++) {
                    $at = $ext + $start + $a * $attrSize;
                    $id = $resourceIds[self::u32($xml, $at + 4)] ?? null;
                    if ($id === self::ATTR_DEBUGGABLE || $id === self::ATTR_TEST_ONLY) {
                        $dataType = ord($xml[$at + 15]);
                        $flags[$id] = ($flags[$id] ?? false) || $dataType !== 0x12 || self::u32($xml, $at + 16) !== 0;
                    }
                }
            }
            $offset += $size;
        }

        return $flags;
    }

    /**
     * The certificates of the v3 (and v3.1) signers and of their key history, or of the v2 signers when there is no v3
     * block (minimum SDK 29: v1 alone is not enough, and v2 counts only without v3).
     *
     * @return list<string> DER certificates
     */
    private static function signerCertificates(string $apk): array
    {
        $blocks = self::signingBlocks($apk);
        $v3 = array_merge($blocks[self::BLOCK_V3] ?? [], $blocks[self::BLOCK_V31] ?? []);
        $certificates = [];
        foreach ($v3 !== [] ? $v3 : ($blocks[self::BLOCK_V2] ?? []) as $value) {
            // A length-prefixed run of length-prefixed signers; each starts with its length-prefixed signed data.
            foreach (self::items($value, 4, 4 + self::u32($value, 0)) as [$signer, $signerLength]) {
                $data = $signer + 4;
                $dataEnd = $data + self::u32($value, $signer);
                if ($dataEnd > $signer + $signerLength) {
                    continue;
                }
                // Signed data: digests, certificates, (v3: min and max SDK), attributes.
                [$digests, $certificatesField] = self::items($value, $data, $dataEnd, 2) + [null, null];
                if ($digests === null || $certificatesField === null) {
                    continue;
                }
                [$at, $length] = $certificatesField;
                foreach (self::items($value, $at, $at + $length) as [$certificate, $certificateLength]) {
                    $certificates[] = substr($value, $certificate, $certificateLength);
                }
                $attributes = $at + $length + ($v3 !== [] ? 8 : 0);
                if ($attributes + 4 > $dataEnd) {
                    continue;
                }
                foreach (self::items($value, $attributes + 4, min($dataEnd, $attributes + 4 + self::u32($value, $attributes))) as [$attribute, $attributeLength]) {
                    if ($attributeLength >= 8 && self::u32($value, $attribute) === self::PROOF_OF_ROTATION) {
                        array_push($certificates, ...self::lineage($value, $attribute + 4, $attribute + $attributeLength));
                    }
                }
            }
        }

        return $certificates;
    }

    /**
     * The certificates in a proof-of-rotation attribute: a version, then one length-prefixed node per key, each
     * starting with its length-prefixed signed data, which starts with the length-prefixed certificate.
     *
     * @return list<string>
     */
    private static function lineage(string $value, int $from, int $to): array
    {
        $certificates = [];
        foreach (self::items($value, $from + 4, $to) as [$node, $nodeLength]) {
            $length = self::u32($value, $node + 4);
            if ($nodeLength >= 8 && $node + 8 + $length <= $node + $nodeLength) {
                $certificates[] = substr($value, $node + 8, $length);
            }
        }

        return $certificates;
    }

    /** @return array<int, list<string>> the APK Signing Block's values, by block id */
    private static function signingBlocks(string $apk): array
    {
        $eocd = strrpos(substr($apk, -65_557), "PK\x05\x06");
        if ($eocd === false) {
            return [];
        }
        $eocd += max(0, strlen($apk) - 65_557);
        $directory = self::u32($apk, $eocd + 16);
        if ($directory < 32 || substr($apk, $directory - 16, 16) !== 'APK Sig Block 42') {
            return [];
        }
        $size = self::u64($apk, $directory - 24);
        $start = $directory - $size - 8;
        if ($start < 0 || self::u64($apk, $start) !== $size) {
            return [];
        }
        $blocks = [];
        for ($at = $start + 8; $at + 12 <= $directory - 24;) {
            $length = self::u64($apk, $at);
            if ($length < 4 || $at + 8 + $length > $directory - 24) {
                break;
            }
            $blocks[self::u32($apk, $at + 8)][] = substr($apk, $at + 12, $length - 4);
            $at += 8 + $length;
        }

        return $blocks;
    }

    /**
     * The length-prefixed items one after another between [$from] and [$to], at most [$limit]: each item's offset
     * (after its 4-byte little-endian length) and length. Reading stops at the first item that would run past [$to].
     *
     * @return list<array{int, int}>
     */
    private static function items(string $bytes, int $from, int $to, int $limit = PHP_INT_MAX): array
    {
        $items = [];
        $to = min($to, strlen($bytes));
        for ($at = $from; $at + 4 <= $to && count($items) < $limit;) {
            $length = self::u32($bytes, $at);
            if ($at + 4 + $length > $to) {
                break;
            }
            $items[] = [$at + 4, $length];
            $at += 4 + $length;
        }

        return $items;
    }

    private static function isDebugCertificate(string $der): bool
    {
        if (hash('sha256', $der) === self::OLD_DEBUG_CERT) {
            return true;
        }
        $pem = "-----BEGIN CERTIFICATE-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END CERTIFICATE-----\n";
        $parsed = openssl_x509_parse($pem);
        $common = is_array($parsed) ? ($parsed['subject']['CN'] ?? null) : null;

        return is_string($common) && strcasecmp(trim($common), 'Android Debug') === 0;
    }

    private static function u16(string $b, int $at): int
    {
        return $at + 2 <= strlen($b) ? unpack('v', $b, $at)[1] : 0;
    }

    private static function u32(string $b, int $at): int
    {
        return $at + 4 <= strlen($b) ? unpack('V', $b, $at)[1] : 0;
    }

    private static function u64(string $b, int $at): int
    {
        return $at + 8 <= strlen($b) ? unpack('P', $b, $at)[1] : 0;
    }
}
