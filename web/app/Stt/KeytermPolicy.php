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

    /** What makes a word a number: a digit of any script (½, ² and Ⅷ too), a percent sign or a currency sign. */
    private const OF_NUMBERS = '\p{N}%٪‰％﹪\p{Sc}';

    /** What a word is made of. Everything else, a space as well as a hyphen, a slash, a comma or a dot, stands between two. */
    private const OF_WORDS = "\\p{L}\\p{M}'’".self::OF_NUMBERS;

    /**
     * Words that only belong to a number. When no other word is left of a term whose number was taken out, there is no name
     * in it. A word missing here does little harm: it goes without its number.
     */
    private const NO_NAMES = [
        // Currencies.
        'aed', 'dh', 'dhs', 'dirham', 'dirhams', 'sar', 'sr', 'riyal', 'riyals', 'rial', 'rials', 'qar', 'qr', 'kwd', 'kd', 'bhd', 'bd',
        'omr', 'dinar', 'dinars', 'jod', 'egp', 'pkr', 'inr', 'rs', 're', 'rupee', 'rupees', 'usd', 'us', 'dollar', 'dollars', 'cad', 'aud',
        'sgd', 'hkd', 'eur', 'euro', 'euros', 'gbp', 'pound', 'pounds', 'chf', 'franc', 'francs', 'cny', 'yuan', 'jpy', 'yen', 'try', 'lira',
        'fils', 'halala', 'halalas', 'cent', 'cents', 'paisa', 'paise', 'pence',
        'درهم', 'درهما', 'دراهم', 'درہم', 'ريال', 'ريالا', 'ريالات', 'دينار', 'دينارا', 'دنانير', 'جنيه', 'جنيها', 'ليرة', 'فلس', 'هللة', 'قرش', 'دولار', 'دولارا',
        'يورو', 'یورو', 'روبية', 'روپے', 'روپیہ', 'روپیے', 'پیسے', 'پیسہ', 'ڈالر', 'پاؤنڈ',
        // Months.
        'jan', 'feb', 'mar', 'apr', 'may', 'jun', 'jul', 'aug', 'sep', 'sept', 'oct', 'nov', 'dec', 'january', 'february', 'march',
        'april', 'june', 'july', 'august', 'september', 'october', 'november', 'december',
        'جنوری', 'فروری', 'مارچ', 'اپریل', 'مئی', 'جون', 'جولائی', 'اگست', 'ستمبر', 'اکتوبر', 'نومبر', 'دسمبر',
        'يناير', 'فبراير', 'مارس', 'أبريل', 'مايو', 'يونيو', 'يوليو', 'أغسطس', 'سبتمبر', 'أكتوبر', 'نوفمبر', 'ديسمبر',
        // Shares, sizes and measures.
        'percent', 'pct', 'فيصد', 'فیصد', 'بالمئة', 'بالمائة', 'المئة', 'المائة', 'في',
        'mn', 'mln', 'bn', 'bln', 'tn', 'kg', 'kgs', 'kilo', 'kilos', 'gm', 'gms', 'gram', 'grams', 'mg', 'lb', 'lbs', 'oz', 'ton', 'tons', 'ltr',
        'litre', 'litres', 'liter', 'liters', 'ml', 'km', 'cm', 'mm', 'meter', 'meters', 'metre', 'metres', 'mile', 'miles', 'ft', 'feet', 'foot',
        'sqft', 'sqm', 'inch', 'inches', 'kb', 'mb', 'gb', 'tb', 'hz', 'khz', 'mhz', 'ghz', 'kw', 'kwh', 'mw', 'hp', 'pc', 'pcs', 'piece', 'pieces',
        'کلو', 'كيلو', 'كجم', 'گرام', 'غرام', 'جرام', 'کلوگرام', 'میٹر', 'متر', 'لیٹر', 'لتر',
        // Times and ordinals.
        'am', 'pm', 'hr', 'hrs', 'hour', 'hours', 'min', 'mins', 'minute', 'minutes', 'sec', 'secs', 'second', 'seconds', 'day', 'days', 'week',
        'weeks', 'wk', 'wks', 'month', 'months', 'mo', 'yr', 'yrs', 'year', 'years', 'st', 'nd', 'rd', 'th',
        'ثانية', 'ثواني', 'دقيقة', 'دقائق', 'ساعة', 'ساعات', 'يوم', 'يوما', 'أيام', 'أسبوع', 'أسابيع', 'شهر', 'شهرا', 'أشهر', 'شهور', 'سنة', 'سنوات', 'سنين', 'عام', 'أعوام', 'تاريخ',
        'سیکنڈ', 'منٹ', 'گھنٹہ', 'گھنٹے', 'دن', 'روز', 'ہفتہ', 'ہفتے', 'ماہ', 'مہینہ', 'مہینے', 'سال', 'تاریخ', 'بجے', 'واں', 'ویں',
        // Number words.
        'zero', 'one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'nine', 'ten', 'eleven', 'twelve', 'thirteen', 'fourteen',
        'fifteen', 'sixteen', 'seventeen', 'eighteen', 'nineteen', 'twenty', 'thirty', 'forty', 'fifty', 'sixty', 'seventy', 'eighty', 'ninety',
        'half', 'hundred', 'hundreds', 'thousand', 'thousands', 'lac', 'lacs', 'lakh', 'lakhs', 'cr', 'crore', 'crores', 'million', 'millions',
        'billion', 'billions', 'trillion',
        'صفر', 'واحد', 'واحدة', 'اثنان', 'اثنين', 'ثلاث', 'ثلاثة', 'أربع', 'أربعة', 'خمس', 'خمسة', 'ست', 'ستة', 'سبع', 'سبعة', 'ثمان', 'ثمانية', 'تسع', 'تسعة',
        'عشر', 'عشرة', 'عشرون', 'عشرين', 'ثلاثون', 'ثلاثين', 'أربعون', 'أربعين', 'خمسون', 'خمسين', 'ستون', 'ستين', 'سبعون', 'سبعين', 'ثمانون', 'ثمانين', 'تسعون', 'تسعين',
        'مئة', 'مائة', 'مئتان', 'مئتين', 'ألف', 'ألفا', 'ألفان', 'ألفين', 'آلاف', 'مليون', 'ملايين', 'مليار', 'نصف', 'ربع',
        'ایک', 'دو', 'تین', 'چار', 'پانچ', 'چھ', 'سات', 'آٹھ', 'نو', 'دس', 'گیارہ', 'بارہ', 'تیرہ', 'چودہ', 'پندرہ', 'سولہ', 'سترہ', 'اٹھارہ', 'انیس', 'بیس', 'پچیس', 'تیس',
        'چالیس', 'پچاس', 'ساٹھ', 'ستر', 'اسی', 'نوے', 'سو', 'ہزار', 'لاکھ', 'کروڑ', 'ارب', 'ملین', 'آدھا', 'ڈیڑھ', 'ڈھائی', 'ساڑھے', 'سوا', 'پونے',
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
     * The terms an engine may be given: cleaned as sanitize() does, and no number among them. An engine leans toward the
     * words it is given, so a price, a share or a date could decide what was "heard". From a term with a number the name
     * goes alone ("Omar 0500000000" as "Omar", "Studio 54" as "Studio"); a term without a name does not go at all
     * ("SAR 4,000", "15%", "Q3"), and neither does a name whose only word has a digit ("10Pearls"). Only what is sent: the
     * vocabulary people wrote stays stored as they wrote it (sanitize()).
     *
     * @param  iterable<mixed>  $terms
     * @return list<string>
     */
    public static function forEngines(iterable $terms): array
    {
        return self::sanitize(array_map(self::withoutNumbers(...), self::sanitize($terms)));
    }

    /**
     * Whether [$term] has a digit of any script, a percent sign or a currency sign.
     * Number words ("five thousand", "پانچ ہزار") are not seen yet.
     */
    public static function carriesNumber(string $term): bool
    {
        return preg_match('/['.self::OF_NUMBERS.']/u', $term) !== 0;
    }

    /** [$term] without its words that carry a number; empty when no name is left. A term without a number stays as it is. */
    private static function withoutNumbers(string $term): string
    {
        if (! self::carriesNumber($term)) {
            return $term;
        }
        // The word goes with the signs that touch it: "Khalid (2)", "price-5000", "24/7 Fitness".
        [$word, $between] = ['['.self::OF_WORDS.']*', '[^\s'.self::OF_WORDS.']*'];
        $left = (string) preg_replace("~{$between}{$word}[".self::OF_NUMBERS."]{$word}{$between}~u", ' ', $term);
        $left = (string) preg_replace('/[()"“”«»]+/u', ' ', $left);
        $left = (string) preg_replace('/^[^\p{L}]+|[^\p{L}\p{M}]+$/u', '', $left);

        return self::hasName($left) ? $left : '';
    }

    /** Whether a word of two letters or more is left that does not only belong to a number (NO_NAMES). */
    private static function hasName(string $text): bool
    {
        /** @var array<string, int>|null $none */
        static $none = null;
        $none ??= array_flip(array_map(UrduText::fold(...), self::NO_NAMES));

        preg_match_all('/['.self::OF_WORDS.']+/u', UrduText::fold($text), $words);
        foreach ($words[0] as $word) {
            // Arabic writes "the" onto the word: "الدرهم" is "درهم".
            if (mb_strlen($word) >= 2 && ! isset($none[$word]) && ! isset($none[(string) preg_replace('/^ال/u', '', $word)])) {
                return true;
            }
        }

        return false;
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
