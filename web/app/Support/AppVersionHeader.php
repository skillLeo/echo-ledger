<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Http\Request;

/**
 * The app version a desktop or phone app sends on every API call (since 2.0.0-am, docs/API.md "Conventions"):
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
}
