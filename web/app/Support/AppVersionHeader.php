<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Http\Request;

/**
 * The app version a desktop or phone app sends on every API call (since 2.0.0-ao, docs/API.md "Conventions"):
 * `X-App-Version: 2.2.0`. Only a version is taken (major.minor[.patch] with an optional -suffix or +build, at most
 * 32 characters); anything else counts as no header.
 */
final class AppVersionHeader
{
    public const NAME = 'X-App-Version';

    public const MAX_LENGTH = 32;

    private const PATTERN = '/^\d+\.\d+(?:\.\d+)?(?:[-+][0-9A-Za-z][0-9A-Za-z.+-]*)?$/D';

    public static function of(Request $request): ?string
    {
        $value = $request->header(self::NAME);
        if (! is_string($value)) {
            return null;
        }
        $value = trim($value);

        return $value !== '' && strlen($value) <= self::MAX_LENGTH && preg_match(self::PATTERN, $value) === 1 ? $value : null;
    }

    /** Whether [$version] ("2.2.0", "2.2", "2.2.0-beta") is [$since] or later; an unknown version is not. */
    public static function atLeast(?string $version, string $since): bool
    {
        if (! is_string($version) || preg_match('/^(\d+)\.(\d+)(?:\.(\d+))?/', $version, $m) !== 1) {
            return false;
        }

        return version_compare("{$m[1]}.{$m[2]}.".($m[3] ?? '0'), $since, '>=');
    }
}
