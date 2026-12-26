<?php

declare(strict_types=1);

namespace App\Services\Madad\Shown;

/**
 * A value of a call as a person reads it: "5,000 SAR", «5 ريالات», "after Maghrib". The words, their forms and the rule for
 * each form stand in tokens/words/values.json, one file for the computer, the phone and the web (its copy here:
 * resources/madad/words); its own cases are the test of this reader. What cannot be read gives null: never a guess.
 */
final class ValueWords
{
    public const LANGS = ['en', 'ar', 'ur'];

    private const WEEKDAYS = ['sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'];

    /** @var array<string, mixed>|null */
    private static ?array $file = null;

    /** @param  array<string, mixed>  $given  kind, value, unit and per (docs/MADAD_CONTRACT.md, 4.3) */
    public static function text(array $given, string $lang): ?string
    {
        $value = $given['value'] ?? null;
        $unit = is_string($given['unit'] ?? null) ? $given['unit'] : null;
        $kind = $given['kind'] ?? null;

        return match ($kind) {
            'text' => is_string($given['names'][$lang] ?? null) && $given['names'][$lang] !== '' ? $given['names'][$lang] : null,
            'amount' => self::isNumber($value) ? self::each(self::withUnit('money', $value, $unit, self::digits($value, floor($value) == $value ? 0 : 2), $lang), $given['per'] ?? null, $lang) : null,
            'number' => self::isNumber($value) ? implode(' ', array_filter([self::digits($value), $unit], static fn (?string $part): bool => $part !== null && $part !== '')) : null,
            'percent' => self::isNumber($value) ? self::fill(self::file()['percent'][$lang], ['n' => self::digits($value)]) : null,
            'duration' => self::isNumber($value) ? self::withUnit('duration', $value, $unit, self::digits($value), $lang) : null,
            'time' => is_array($value) && self::isWhole($value['min'] ?? null, 0, 719) ? self::clock($value['min'], $value['half'] ?? null, $lang) : null,
            'date' => is_array($value) ? self::date($value, $lang) : null,
            'prayer', 'event' => self::moment($kind, $value, $unit, $lang),
            'weekday', 'month', 'day', 'per', 'not', 'yesno' => self::plain(self::from($kind, $value)[$lang] ?? null),
            'code', 'name', 'word' => is_string($value) && trim($value) !== '' ? $value : null,
            default => null,
        };
    }

    /** A day of the calendar, "2027-01-15": Friday 15 January. [$short] for a narrow place: Fri 15 Jan. The year only on wish. */
    public static function day(string $iso, string $lang, bool $short = false, bool $year = false, bool $weekday = true): ?string
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $iso, $part) !== 1 || ! checkdate((int) $part[2], (int) $part[3], (int) $part[1])) {
            return null;
        }
        // Arabic and Urdu have no short names of days and months that everybody reads.
        $name = static fn (string $table, string|int $key): string => $short && $lang === 'en'
            ? mb_substr((string) self::plain(self::from($table, $key)[$lang] ?? null), 0, 3) : (string) self::plain(self::from($table, $key)[$lang] ?? null);
        $number = (int) (new \DateTimeImmutable($iso.' 00:00:00', new \DateTimeZone('UTC')))->format('w');

        return implode(' ', array_filter([$weekday ? $name('weekday', self::WEEKDAYS[$number]) : '', (string) (int) $part[3], $name('month', (int) $part[2]), $year ? $part[1] : '']));
    }

    /** A time of the clock, "17:20": 5:20 PM. */
    public static function time(string $time, string $lang): ?string
    {
        if (preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/D', $time, $part) !== 1) {
            return null;
        }

        return self::clock(((int) $part[1] % 12) * 60 + (int) $part[2], (int) $part[1] < 12 ? 'am' : 'pm', $lang);
    }

    /** @return array<string, mixed> */
    private static function file(): array
    {
        return self::$file ??= json_decode((string) file_get_contents(resource_path('madad/words/values.json')), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * Only the table's own entries: a unit called "$description" is no unit.
     *
     * @return array<string, mixed>|null
     */
    private static function from(string $table, mixed $key): ?array
    {
        $found = is_string($key) || is_int($key) ? self::file()[$table][$key] ?? null : null;

        return is_array($found) ? $found : null;
    }

    private static function plain(mixed $text): ?string
    {
        return is_string($text) ? $text : null;
    }

    /** @phpstan-assert-if-true int|float $value */
    private static function isNumber(mixed $value): bool
    {
        return is_int($value) || (is_float($value) && is_finite($value));
    }

    /** @phpstan-assert-if-true int $value */
    private static function isWhole(mixed $value, int $least, int $most): bool
    {
        return is_int($value) && $value >= $least && $value <= $most;
    }

    /** 4,500 and 1,234.5, never rounded; [$least] decimals at least. */
    private static function digits(int|float $value, int $least = 0): string
    {
        [$whole, $rest] = explode('.', number_format((float) $value, 10, '.', ','));
        $rest = str_pad(rtrim($rest, '0'), $least, '0');

        return $rest === '' ? $whole : $whole.'.'.$rest;
    }

    /** @param  array<string, string|int>  $places */
    private static function fill(string $text, array $places): string
    {
        return (string) preg_replace_callback('/\{(\w+)\}/', static fn (array $place): string => (string) ($places[$place[1]] ?? ''), $text);
    }

    /** A unit that is not in the table is written as it came, after the number. */
    private static function withUnit(string $table, int|float $value, ?string $unit, string $number, string $lang): string
    {
        $words = self::from($table, $unit)[$lang] ?? null;
        if (is_array($words)) {
            $words = $words[PeopleWords::form($value, $lang)] ?? $words['other'] ?? null;
        }

        return is_string($words) ? self::fill($words, ['n' => $number]) : implode(' ', array_filter([$number, $unit], static fn (?string $part): bool => $part !== null && $part !== ''));
    }

    private static function each(string $value, mixed $per, string $lang): string
    {
        $each = self::plain(self::from('each', $per)[$lang] ?? null);

        return $each === null ? $value : self::fill(self::file()['amount_each'][$lang], ['value' => $value, 'each' => $each]);
    }

    /** Minutes after 12 o'clock. */
    private static function clock(int $minutes, mixed $half, string $lang): string
    {
        $text = self::file()['clock'][in_array($half, ['am', 'pm'], true) ? $half : 'plain'][$lang];

        return self::fill($text, ['time' => (intdiv($minutes, 60) ?: 12).':'.str_pad((string) ($minutes % 60), 2, '0', STR_PAD_LEFT)]);
    }

    /** @param  array<string, mixed>  $value */
    private static function date(array $value, string $lang): ?string
    {
        $day = $value['day'] ?? null;
        if (! self::isWhole($day, 1, 31)) {
            return null;
        }
        $words = self::file()['date'];
        if (! isset($value['month'])) {
            $text = $words['the_day'][$lang];
            $ending = $day > 10 && $day < 14 ? 'th' : (['th', 'st', 'nd', 'rd'][$day % 10] ?? 'th');

            return self::fill(is_array($text) ? $text[$ending] : $text, ['day' => $day]);
        }
        $month = self::plain(self::from('month', $value['month'])[$lang] ?? null);
        if ($month === null) {
            return null;
        }

        return isset($value['year']) ? self::fill($words['day_month_year'][$lang], ['day' => $day, 'month' => $month, 'year' => (int) $value['year']])
            : self::fill($words['day_month'][$lang], ['day' => $day, 'month' => $month]);
    }

    private static function moment(string $kind, mixed $value, ?string $when, string $lang): ?string
    {
        $moment = self::from($kind, $value);
        $words = is_array($moment[$when ?? 'plain'] ?? null) ? $moment[$when ?? 'plain'] : $moment['plain'] ?? null;

        return is_array($words) ? self::plain($words[$lang] ?? null) : null;
    }
}
