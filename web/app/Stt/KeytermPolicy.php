<?php

declare(strict_types=1);

namespace App\Stt;

use App\Services\NumberChecks;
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

    /** Signs without a width. They stand inside a word and in place of a space (جمعہ\u{200C}کو): a term with one is read both ways. */
    private const GAPS = '/[\x{200b}-\x{200f}\x{061c}\x{202a}-\x{202e}\x{2066}-\x{2069}]/u';

    /**
     * Words that only belong to a number. When no other word is left of a term whose number was taken out, there is no name
     * in it. A word missing here does little harm: it goes without its number. The number words themselves are not here.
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
        'first', 'third', 'fourth', 'fifth', 'sixth', 'seventh', 'eighth', 'ninth', 'tenth', 'أول', 'أولى', 'ثاني', 'ثانية', 'ثالث', 'ثالثة', 'رابع', 'رابعة', 'خامس',
        'خامسة', 'پہلا', 'پہلی', 'پہلے', 'دوسرا', 'دوسری', 'دوسرے', 'تیسرا', 'تیسری', 'تیسرے', 'چوتھا', 'چوتھی', 'پانچواں', 'پانچویں', 'pehla', 'pehli', 'pehle', 'dusra',
        'dusri', 'doosra', 'doosri', 'teesra', 'teesri', 'chautha', 'chauthi',
        // Sizes. The other number words stand in Madad's shared table (HintNumbers::isWord()).
        'cr', 'trillion', 'ألفا',
    ];

    /**
     * Words that name a currency and nothing else, and the three-letter codes of the ones people deal in. Letters that also
     * mean something else (CAD, QR, BD, US, TRY) and pounds, which are a weight too, are not here: they are sent as before.
     */
    private const CURRENCIES = [
        'riyal', 'riyals', 'rial', 'rials', 'dirham', 'dirhams', 'dhs', 'dinar', 'dinars', 'rupee', 'rupees', 'rupay', 'rupaye', 'rupiya',
        'dollar', 'dollars', 'euro', 'euros', 'yen', 'yuan', 'franc', 'francs', 'fils', 'halala', 'halalas', 'paisa', 'paise',
        'sar', 'aed', 'qar', 'omr', 'bhd', 'kwd', 'jod', 'egp', 'pkr', 'inr', 'usd', 'eur', 'gbp', 'aud', 'sgd', 'hkd', 'chf', 'cny', 'jpy',
        'ريال', 'ريالا', 'ريالات', 'درهم', 'درهما', 'دراهم', 'درہم', 'دينار', 'دينارا', 'دنانير', 'جنيه', 'جنيها', 'هللة', 'دولار', 'دولارا', 'يورو',
        'روبية', 'روپے', 'روپیہ', 'روپیے', 'پیسے', 'پیسہ', 'ڈالر',
    ];

    /** Whose currency it is: "Saudi riyals", "ريال سعودي". Alone they are no currency, and are sent. */
    private const WHOSE = [
        'saudi', 'qatari', 'omani', 'emirati', 'uae', 'kuwaiti', 'bahraini', 'jordanian', 'iraqi', 'yemeni', 'iranian', 'egyptian', 'pakistani', 'indian',
        'us', 'american', 'canadian', 'australian', 'swiss', 'chinese', 'japanese', 'and', 'or',
        'سعودي', 'قطري', 'عماني', 'إماراتي', 'كويتي', 'بحريني', 'أردني', 'عراقي', 'يمني', 'إيراني', 'مصري', 'باكستاني', 'هندي', 'أمريكي', 'پاکستانی', 'امریکی',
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
     * The terms an engine may be given: cleaned as sanitize() does, and no number, day, month or price among them. An engine
     * leans toward the words it is given, so any of these could decide what was "heard". From a term with one the name goes
     * alone ("Omar 0500000000" as "Omar", "Studio 54" as "Studio", "Budget five thousand" as "Budget", "April Johnson" as
     * "Johnson"); a term without a name does not go at all ("SAR 4,000", "15%", "Q3", "پانچ ہزار", "Monday", "half price"), and
     * neither does a name whose only word has a digit ("10Pearls") or is such a word ("June"). Only what is sent: the
     * vocabulary people wrote stays stored as they wrote it (sanitize()).
     *
     * @param  iterable<mixed>  $terms
     * @return list<string>
     */
    public static function forEngines(iterable $terms): array
    {
        return self::sanitize(array_map(self::cut(...), self::sanitize($terms)));
    }

    /**
     * What an engine is sent of [$terms]: without numbers, days, months and prices (forEngines()) while the server's switch for
     * it is on (NumberChecks), as people wrote them while it is off. The switch is asked only when there is one to take out.
     *
     * @param  iterable<mixed>  $terms
     * @param  bool  $noCurrencies  a term that is only a currency does not go either (ChangeSwitch::RIYALS)
     * @return list<string>
     */
    public static function toSend(iterable $terms, bool $noCurrencies = false): array
    {
        $written = self::sanitize($terms);
        if ($noCurrencies) {
            // The currencies once more after the numbers: "100 Saudi riyals" leaves "Saudi riyals".
            return self::withoutCurrencies(self::toSend(self::withoutCurrencies($written)));
        }
        $without = self::forEngines($written);

        return $without === $written || NumberChecks::on() ? $without : $written;
    }

    /**
     * [$terms] without those that are only a currency. An engine that is given "riyals" writes riyals where rupees were said:
     * with six such words in the list, five of 132 prices got a wrong currency that were right without it (AssemblyAI 3.7, English).
     *
     * @param  list<string>  $terms
     * @return list<string>
     */
    public static function withoutCurrencies(array $terms): array
    {
        return array_values(array_filter($terms, fn (string $term): bool => ! self::isCurrency($term)));
    }

    /** Whether [$term] names a currency and nothing else ("riyals", "Saudi riyals", "SAR"); "Dinar Trading" is a name. */
    public static function isCurrency(string $term): bool
    {
        /** @var array{0: array<string, int>, 1: array<string, int>}|null $known */
        static $known = null;
        $known ??= [array_flip(array_map(UrduText::fold(...), self::CURRENCIES)), array_flip(array_map(UrduText::fold(...), self::WHOSE))];

        preg_match_all('/['.self::OF_WORDS.']+/u', UrduText::fold($term), $words);
        $currency = false;
        foreach ($words[0] as $word) {
            // Arabic writes "the" onto the word: "الدرهم" is "درهم".
            $bare = (string) preg_replace('/^ال/u', '', $word);
            $is = isset($known[0][$word]) || isset($known[0][$bare]);
            if (! $is && ! isset($known[1][$word]) && ! isset($known[1][$bare])) {
                return false;
            }
            $currency = $currency || $is;
        }

        return $currency;
    }

    /**
     * Whether [$term] has a number: a digit of any script, a percent or currency sign, or a number in words. A single small
     * one ("Khalid Three"), a day, a month or a price is none: forEngines() takes those out as well.
     */
    public static function carriesNumber(string $term): bool
    {
        return self::hasDigit($term) || array_any(array_unique([$term, self::spaced($term)]), HintNumbers::holds(...));
    }

    private static function hasDigit(string $term): bool
    {
        return preg_match('/['.self::OF_NUMBERS.']/u', $term) !== 0;
    }

    private static function spaced(string $term): string
    {
        return (string) preg_replace(self::GAPS, ' ', $term);
    }

    /** What an engine may be given of [$term], as it is written and then once more with a space for every GAPS sign. */
    private static function cut(string $term): string
    {
        $left = self::withoutNumbers($term);
        $spaced = self::spaced($left);
        if ($spaced === $left) {
            return $left;
        }
        $cut = self::withoutNumbers($spaced);

        return $cut === $spaced ? $left : $cut;
    }

    /** [$term] without its numbers, days, months and prices; empty when no name is left. Any other term stays as it is. */
    private static function withoutNumbers(string $term): string
    {
        // Numbers in words first: "half past 3" and "5 thousand riyals" go as a whole.
        $left = HintNumbers::without($term);
        if (self::hasDigit($left)) {
            // The word goes with the signs that touch it: "Khalid (2)", "price-5000", "24/7 Fitness".
            [$word, $between] = ['['.self::OF_WORDS.']*', '[^\s'.self::OF_WORDS.']*'];
            $left = HintNumbers::without((string) preg_replace("~{$between}{$word}[".self::OF_NUMBERS."]{$word}{$between}~u", ' ', $left));
        }
        $left = HintWords::without($left);
        if ($left === $term) {
            return $term;
        }
        $left = (string) preg_replace('/[()"“”«»]+/u', ' ', $left);
        $left = (string) preg_replace('/^[^\p{L}]+|[^\p{L}\p{M}]+$/u', '', $left);

        return self::hasName($left) ? $left : '';
    }

    /** Whether a word of two letters or more is left that is no number and does not only belong to one (NO_NAMES). */
    private static function hasName(string $text): bool
    {
        /** @var array<string, int>|null $none */
        static $none = null;
        $none ??= array_flip(array_map(UrduText::fold(...), self::NO_NAMES));

        preg_match_all('/['.self::OF_WORDS.']+/u', UrduText::fold($text), $words);
        foreach ($words[0] as $word) {
            // Arabic writes "the" onto the word: "الدرهم" is "درهم".
            if (mb_strlen($word) >= 2 && ! isset($none[$word]) && ! isset($none[(string) preg_replace('/^ال/u', '', $word)]) && ! HintNumbers::isWord($word)) {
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

        $filtered = array_filter(self::toSend($terms), function (string $t) use ($maxChars, $caps): bool {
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
