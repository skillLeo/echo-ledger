<?php

declare(strict_types=1);

namespace App\Stt;

use App\Stt\Data\ProviderCapabilities;
use App\Support\UrduText;

/**
 * Keyterm hygiene shared by every provider (limits from docs/research/stt-*.md):
 * trim, collapse whitespace, strip characters ElevenLabs rejects, case-insensitive dedupe, then per-provider caps.
 */
final class KeytermPolicy
{
    /** Admin-side hard limits (DB column is 100 chars; every provider accepts ≤ 50 in batch). */
    public const MAX_CHARS = 50;

    public const MAX_WORDS = 5;

    /** Letters that leave a word a number on either side of its digits: a currency, a month, Arabic's joined "and / for". */
    private const BESIDE_DIGITS = [
        'aed', 'dh', 'dhs', 'dirham', 'dirhams', 'sar', 'sr', 'riyal', 'riyals', 'qar', 'qr', 'kwd', 'kd', 'bhd', 'bd', 'omr',
        'dinar', 'dinars', 'pkr', 'inr', 'rs', 're', 'rupee', 'rupees', 'usd', 'us', 'dollar', 'dollars', 'eur', 'euro', 'euros',
        'gbp', 'pound', 'pounds',
        'درهم', 'دراهم', 'درہم', 'ريال', 'ريالات', 'دينار', 'دنانير', 'روپے', 'روپیہ', 'روپیے', 'روبية', 'ڈالر', 'دولار', 'يورو',
        'یورو', 'پاؤنڈ', 'جنيه', 'دإ', 'رس', 'رق', 'دك', 'دب', 'رع',
        'jan', 'feb', 'mar', 'apr', 'may', 'jun', 'jul', 'aug', 'sep', 'sept', 'oct', 'nov', 'dec', 'january', 'february', 'march',
        'april', 'june', 'july', 'august', 'september', 'october', 'november', 'december',
        'جنوری', 'فروری', 'مارچ', 'اپریل', 'مئی', 'جون', 'جولائی', 'اگست', 'ستمبر', 'اکتوبر', 'نومبر', 'دسمبر',
        'يناير', 'فبراير', 'مارس', 'أبريل', 'مايو', 'يونيو', 'يوليو', 'أغسطس', 'سبتمبر', 'أكتوبر', 'نوفمبر', 'ديسمبر',
        'و', 'ب', 'ل',
    ];

    /**
     * Letters that leave a word a number only after its digits: a size, a unit, an ordinal, a time. Not "g" and "d", so the
     * names 4G, 5G and 3D stay; before the digits none of these counts, so K2, B2B and M6 stay.
     */
    private const AFTER_DIGITS = [
        'k', 'm', 'mn', 'mln', 'million', 'b', 'bn', 'bln', 'billion', 'tn', 'thousand', 'lac', 'lacs', 'lakh', 'lakhs', 'cr',
        'crore', 'crores', 'ہزار', 'لاکھ', 'کروڑ', 'ارب', 'ألف', 'آلاف', 'مليون', 'ملايين', 'مليار', 'ملین',
        'kg', 'kgs', 'gm', 'gms', 'mg', 'lb', 'lbs', 'oz', 'ton', 'tons', 'l', 'ltr', 'ml', 'km', 'cm', 'mm', 'ft', 'sqft', 'sqm',
        'inch', 'kb', 'mb', 'gb', 'tb', 'hz', 'khz', 'mhz', 'ghz', 'v', 'w', 'kw', 'kwh', 'mw', 'hp', 'pc', 'pcs', 'کلو', 'كيلو', 'كجم',
        'گرام', 'کلوگرام', 'میٹر', 'متر',
        'st', 'nd', 'rd', 'th', 's', 'واں', 'ویں',
        'am', 'pm', 'h', 'hr', 'hrs', 'min', 'mins', 'sec', 'secs', 'day', 'days', 'yr', 'yrs', 'بجے', 'ص', 'م',
    ];

    /**
     * @param  iterable<mixed>  $terms
     * @return list<string>
     */
    public static function sanitize(iterable $terms): array
    {
        $seen = [];
        $out = [];
        foreach ($terms as $term) {
            $clean = trim((string) preg_replace('/\s+/u', ' ', str_replace(['<', '>', '{', '}', '[', ']', '\\'], '', (string) $term)));
            if ($clean === '') {
                continue;
            }
            $key = mb_strtolower($clean);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $out[] = $clean;
        }

        return $out;
    }

    /**
     * The terms an engine may be given: cleaned as sanitize() does, without any that carries a number. An engine leans
     * toward the words it is given, so a price, a share or a date among them could decide what was "heard". Only what is
     * sent: the vocabulary people wrote stays stored as they wrote it (sanitize()).
     *
     * @param  iterable<mixed>  $terms
     * @return list<string>
     */
    public static function forEngines(iterable $terms): array
    {
        return array_values(array_filter(self::sanitize($terms), fn (string $term): bool => ! self::carriesNumber($term)));
    }

    /**
     * Whether any word of [$term] is a number, price, percent, date, time or phone number, in any script. A name with a digit
     * inside (10Pearls, i2c Inc, Zong 4G) is not one.
     * Number words ("five thousand", "پانچ ہزار") are not seen yet: the shared number reader replaces the inside later.
     */
    private static function carriesNumber(string $term): bool
    {
        // "Price:5000" is a word and a number; the same signs between two digits (4,000, 10:30, 4/1/2027) belong to the number.
        $text = UrduText::fold($term);
        $text = preg_replace('~(?<!\p{N})[:=;|/(),،؛]+|[:=;|/(),،؛]+(?!\p{N})~u', ' ', $text) ?? $text;
        foreach (preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            if (self::isNumber($word)) {
                return true;
            }
        }

        return false;
    }

    /** Whether nothing but a number remains of [$word] (folded): digits, and only letters that belong to a number. */
    private static function isNumber(string $word): bool
    {
        /** @var array{0: array<string, int>, 1: array<string, int>}|null $letters */
        static $letters = null;
        $letters ??= [self::folded(self::BESIDE_DIGITS), self::folded(self::AFTER_DIGITS)];

        // "10a.m." and "٥٠٠د.إ" as "10am" and "٥٠٠دإ".
        $word = preg_replace('/(?<=\p{L})\.(?=\p{L})/u', '', $word) ?? $word;
        preg_match_all('/\p{N}+|\p{L}[\p{L}\p{M}]*/u', $word, $runs);
        $digits = false;
        foreach ($runs[0] as $run) {
            if (preg_match('/^\p{N}/u', $run) === 1) {
                $digits = true;
            } elseif (! isset($letters[0][$run]) && ! ($digits && isset($letters[1][$run]))) {
                return false;
            }
        }

        return $digits;
    }

    /**
     * @param  list<string>  $words
     * @return array<string, int>
     */
    private static function folded(array $words): array
    {
        return array_flip(array_map(UrduText::fold(...), $words));
    }

    /**
     * @param  list<string>  $terms
     * @return list<string>
     */
    public static function forProvider(array $terms, ProviderCapabilities $caps, bool $realtime): array
    {
        $maxCount = $realtime ? $caps->maxRealtimeKeyterms : $caps->maxKeyterms;
        $maxChars = $realtime ? $caps->maxRealtimeKeytermChars : $caps->maxKeytermChars;

        $filtered = array_filter(self::forEngines($terms), function (string $t) use ($maxChars, $caps): bool {
            return mb_strlen($t) <= $maxChars && count(explode(' ', $t)) <= $caps->maxKeytermWords;
        });

        return array_slice(array_values($filtered), 0, max(0, $maxCount));
    }

    /** Validation message for one admin-entered term, or null when valid. */
    public static function validate(string $term): ?string
    {
        $clean = self::sanitize([$term])[0] ?? '';
        if ($clean === '') {
            return 'Keyterm cannot be empty.';
        }
        if (mb_strlen($clean) > self::MAX_CHARS) {
            return 'Keep keyterms to '.self::MAX_CHARS.' characters or fewer.';
        }
        if (count(explode(' ', $clean)) > self::MAX_WORDS) {
            return 'Keep keyterms to '.self::MAX_WORDS.' words or fewer.';
        }

        return null;
    }
}
