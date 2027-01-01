<?php

declare(strict_types=1);

namespace App\Support;

/**
 * About how many tokens a text has for Claude, by letters measured on its own counts of calls of one hour (at most 3 % off
 * in English, Urdu and Arabic): Latin letters and spaces 0.31, Arabic ones 0.83 in Arabic and 0.97 in Urdu, and half a
 * token for every other sign (clocks, numbers and the JSON around the lines). Likely, not the worst case: what a limit of
 * money is held against is counted elsewhere.
 */
final class LikelyTokens
{
    /** @param  string|null  $spoken  the language that is spoken, when it is one (`ar`) */
    public static function of(string $text, ?string $spoken = null): float
    {
        $count = static fn (string $letters): int => mb_strlen((string) preg_replace('/[^'.$letters.']+/u', '', $text));
        $latin = $count('A-Za-z ');
        $arabic = $count('\p{Arabic}');

        return $latin * 0.31 + $arabic * ($spoken === 'ar' ? 0.83 : 0.97) + (mb_strlen($text) - $latin - $arabic) * 0.5;
    }
}
