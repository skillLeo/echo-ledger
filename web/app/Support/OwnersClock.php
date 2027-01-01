<?php

declare(strict_types=1);

namespace App\Support;

use App\Filament\Support\ConsoleDates;
use Closure;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Support\Carbon;
use IntlDateFormatter;

/**
 * A moment as the owner of a page reads it: in their own time zone, in the language of the page, with the digits 0-9. A day of
 * another year has that year, so two calls a year apart never read the same.
 */
final class OwnersClock
{
    /** A day, "Tue 8 Dec" · "Tue 8 Dec 2026". */
    public static function day(string $language, string $zone): Closure
    {
        return self::reads($language, $zone, 'EEE d MMM');
    }

    /** A moment, "Tue 5 Jan, 2:55 PM" · "Tue 5 Jan 2026, 2:55 PM"; its time stays on one line. */
    public static function moment(string $language, string $zone): Closure
    {
        return self::reads($language, $zone, $language === 'en' ? "EEE d MMM, h:mm\u{A0}a" : "EEE d MMM، h:mm\u{A0}a");
    }

    /** @return Closure(DateTimeInterface|int|null): string */
    private static function reads(string $language, string $zone, string $pattern): Closure
    {
        $format = static fn (string $pattern): IntlDateFormatter => new IntlDateFormatter($language.'@numbers=latn', IntlDateFormatter::NONE, IntlDateFormatter::NONE,
            new DateTimeZone($zone), IntlDateFormatter::GREGORIAN, $pattern);
        $thisYear = $format($pattern);
        $otherYear = $format(str_replace('MMM', 'MMM y', $pattern));

        return static function (DateTimeInterface|int|null $at) use ($thisYear, $otherYear, $zone): string {
            if ($at === null) {
                return '';
            }
            $day = Carbon::createFromTimestamp(is_int($at) ? $at : $at->getTimestamp(), $zone);

            return (string) (ConsoleDates::isOtherYear($day) ? $otherYear : $thisYear)->format($at);
        };
    }
}
