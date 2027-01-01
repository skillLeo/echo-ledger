<?php

declare(strict_types=1);

namespace App\Filament\Support;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use IntlDateFormatter;

/**
 * Dates in the console's language. English keeps the formats the console has always written ("Nov 17",
 * "Nov 17, 2026", "November 2026"); Urdu reads day, month name, year ("17 نومبر 2026") with the digits 0–9
 * (docs/v2/design-review/D4-urdu-arabic-typography.md §5). A 12-hour time in Urdu is said as the apps say it, the part
 * of the day first: "صبح 9:05", "دوپہر 1:10", "شام 7:10", "رات 11:30" (ICU's day periods, which the apps use too). The
 * language is the app's locale unless one is given.
 */
final class ConsoleDates
{
    /** Arabic-Indic and Eastern Arabic-Indic digits, written as 0–9. */
    private const LATIN_DIGITS = [
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
    ];

    /** PHP's 12-hour time (Shell::timeFormat()), which Urdu writes the apps' way. */
    private const TWELVE_HOUR = 'g:i A';

    /** Stands in for the Urdu 12-hour time while the rest is formatted (no format letter, in no date). */
    private const CLOCK_MARK = "\u{E000}";

    /** Whether dates are written in Urdu. */
    public static function urdu(?string $locale = null): bool
    {
        return ($locale ?? app()->getLocale()) === 'ur';
    }

    /**
     * One date, in English with [$english] exactly as PHP's format() writes it, in Urdu with [$urdu] in Carbon's Urdu
     * month and day names.
     */
    public static function format(CarbonInterface $at, string $english, string $urdu, ?string $locale = null): string
    {
        if (! self::urdu($locale)) {
            return $at->format($english);
        }

        $text = $at->copy()->locale('ur')->translatedFormat(str_replace(self::TWELVE_HOUR, self::CLOCK_MARK, $urdu));

        return strtr(str_replace(self::CLOCK_MARK, self::urduClock($at), $text), self::LATIN_DIGITS);
    }

    /** The time in Urdu as the apps write it, the part of the day first: "صبح 9:05", "شام 7:10". */
    private static function urduClock(CarbonInterface $at): string
    {
        $formatter = new IntlDateFormatter('ur_PK', IntlDateFormatter::NONE, IntlDateFormatter::NONE, $at->getTimezone(), null, 'B h:mm');

        return (string) $formatter->format($at);
    }

    /** "Nov 17" · "17 نومبر", of another year with that year: "Nov 17, 2026" · "17 نومبر 2026" */
    public static function day(CarbonInterface $at, ?string $locale = null): string
    {
        return self::isOtherYear($at) ? self::date($at, $locale) : self::format($at, 'M j', 'j F', $locale);
    }

    /** Whether [$at] is a day of another year than [$now] (today, where [$at] is read): two calls a year apart never read the same. */
    public static function isOtherYear(CarbonInterface $at, ?CarbonInterface $now = null): bool
    {
        return $at->year !== ($now ?? now($at->getTimezone()))->year;
    }

    /** "Nov 17, 2026" · "17 نومبر 2026" */
    public static function date(CarbonInterface $at, ?string $locale = null): string
    {
        return self::format($at, 'M j, Y', 'j F Y', $locale);
    }

    /** "Nov 17, 2026 · 9:00 AM" · "17 نومبر 2026 · صبح 9:00", the time as [$time] (Shell::timeFormat()). */
    public static function dateTime(CarbonInterface $at, string $time, ?string $locale = null): string
    {
        return self::format($at, 'M j, Y · '.$time, 'j F Y · '.$time, $locale);
    }

    /** "9:00 AM" · "صبح 9:00", as [$time] (Shell::timeFormat()). */
    public static function time(CarbonInterface $at, string $time, ?string $locale = null): string
    {
        return self::format($at, $time, $time, $locale);
    }

    /**
     * A day's heading with its weekday, the year only when it is not [$now]'s: "Sunday, Nov 15" · "اتوار، 15 نومبر",
     * "Wednesday, Dec 31, 2025" · "بدھ، 31 دسمبر 2025".
     */
    public static function dayHeading(CarbonInterface $at, CarbonInterface $now, ?string $locale = null): string
    {
        return $at->year === $now->year
            ? self::format($at, 'l, M j', 'l، j F', $locale)
            : self::format($at, 'l, M j, Y', 'l، j F Y', $locale);
    }

    /** "November 2026" · "نومبر 2026", from a date or a `Y-m`. */
    public static function month(CarbonInterface|string $month, ?string $locale = null): string
    {
        return self::format(self::monthOf($month), 'F Y', 'F Y', $locale);
    }

    /** "Nov 2026" · "نومبر 2026", from a date or a `Y-m`. */
    public static function shortMonth(CarbonInterface|string $month, ?string $locale = null): string
    {
        return self::format(self::monthOf($month), 'M Y', 'F Y', $locale);
    }

    private static function monthOf(CarbonInterface|string $month): CarbonInterface
    {
        return $month instanceof CarbonInterface ? $month : Carbon::createFromFormat('!Y-m', $month);
    }
}
