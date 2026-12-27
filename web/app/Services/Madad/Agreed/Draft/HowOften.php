<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed\Draft;

/** "3 visits a week" is not "3 visits a month". The reader of facts knows such words beside a price, and "a week" only as a length. */
final class HowOften
{
    private const EVERY = [
        'en' => '/\b(?:per|each|every|(?:once|twice|times|(?:\p{Nd}+|one|two|three|four|five|six|seven|eight|nine|ten)\s\p{L}+)\s+an?)\s+(?<unit>hour|day|week|month|year)\b|\b(?<ly>hour|dai|week|month|year)ly\b|\b(?<an>annual)/ui',
        'ar' => '/(?<!\p{L})(?:(?:في|كل|لكل)\s+(?:ال)?|بال)(?<unit>ساعة|يوم|[أا]سبوع|شهر|سنة|عام)(?!\p{L})(?!\s+(?:ال|\p{Nd}))|(?<!\p{L})(?:ال)?(?<ly>يومي|[أا]سبوعي|شهري|سنوي)(?:ًا|ا|اً|ة)?(?!\p{L})/u',
        'ur' => '/(?<!\p{L})(?:فی|ہر)\s+(?<unit>گھنٹ|دن|روز|ہفت|مہین|ماہ|سال)|(?<!\p{L})(?<!\p{Nd} )(?<in>گھنٹ|دن|ہفت|مہین|ماہ|سال)[ےہ]?\s+میں(?=\s+(?:\p{Nd}|ایک|دو|تین))|(?<!\p{L})(?<ly>روزانہ|ہفتہ وار|ماہانہ|ماہوار|سالانہ)/u',
    ];

    /** One of them. The Arabic says it without a number, so it stands beside no other one: "12 شهر" is twelve. */
    private const ONE = [
        'en' => '/\b(?:an?|one|1)\s+(?<unit>hour|day|week|month|year)\b/ui',
        'ar' => '/(?<![\p{L}\p{Nd}])(?<!\p{Nd} )[وبلف]?(?<unit>ساعة|[أا]سبوع|شهر|سنة|عام)(?:ًا|اً|ا)?(?!\p{L})/u',
        'ur' => '/(?<![\p{L}\p{Nd}])(?:ایک|1)\s+(?<unit>گھنٹ|دن|ہفت|مہین|ماہ|سال)/u',
    ];

    private const UNITS = [
        'hour' => '/^(?:hour|ساعة|گھنٹ)/u', 'day' => '/^(?:da[yi]|يوم|دن|روز)/u', 'week' => '/^(?:week|[أا]سبوع|ہفت)/u',
        'month' => '/^(?:month|شهر|مہین|ماہ)/u', 'year' => '/^(?:year|annual|سن[ةو]|عام|سال)/u',
    ];

    /** @return list<string> hour, day, week, month and year, each that comes again and again */
    public static function of(string $text, string $lang): array
    {
        return self::units(self::EVERY[$lang] ?? self::EVERY['en'], $text);
    }

    /** Whether both say one length of time, and another one: a week, and a month. */
    public static function isOtherLength(string $first, string $firstLang, string $second, string $secondLang): bool
    {
        [$one, $other] = [self::units(self::ONE[$firstLang] ?? self::ONE['en'], $first), self::units(self::ONE[$secondLang] ?? self::ONE['en'], $second)];

        return $one !== [] && $other !== [] && $one !== $other;
    }

    /** @return list<string> */
    private static function units(string $words, string $text): array
    {
        preg_match_all($words, $text, $found, PREG_SET_ORDER);
        $said = array_map(static fn (array $one): string => mb_strtolower(implode('', array_intersect_key($one, ['unit' => 0, 'ly' => 0, 'in' => 0, 'an' => 0]))), $found);

        return array_keys(array_filter(self::UNITS, static fn (string $unit): bool => preg_grep($unit, $said) !== []));
    }
}
