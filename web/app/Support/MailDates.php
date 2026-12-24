<?php

declare(strict_types=1);

namespace App\Support;

use App\Filament\Support\ConsoleDates;
use App\Filament\Support\Shell;
use App\Models\User;
use App\Services\SettingsRepository;
use Carbon\CarbonInterface;

/**
 * Dates and times inside an email, as the person it is for reads them in the console: in their language (Urdu month
 * names with the digits 0–9, ConsoleDates), in their time zone (the site's when they have none), and a time on their
 * 12- or 24-hour clock with the zone named.
 */
final class MailDates
{
    /** "Dec 24, 2026" · "24 دسمبر 2026" */
    public static function date(CarbonInterface $at, User $for): string
    {
        return ConsoleDates::date(self::local($at, $for), $for->preferredLocale());
    }

    /** "Dec 24, 2026 at 9:05 PM PKT" · "24 دسمبر 2026 · 9:05 شام PKT" */
    public static function dateTime(CarbonInterface $at, User $for): string
    {
        $time = self::clock($for);

        return ConsoleDates::format(self::local($at, $for), 'M j, Y \a\t '.$time.' T', 'j F Y · '.$time.' T', $for->preferredLocale());
    }

    /** A weekday and its date, without the year: "Monday 21 December" · "پیر 21 دسمبر" */
    public static function weekday(CarbonInterface $at, User $for): string
    {
        return ConsoleDates::format(self::local($at, $for), 'l j F', 'l j F', $for->preferredLocale());
    }

    /** A time alone: "9:05 PM PKT" · "9:05 شام PKT" */
    public static function time(CarbonInterface $at, User $for): string
    {
        return ConsoleDates::time(self::local($at, $for), self::clock($for).' T', $for->preferredLocale());
    }

    /** The person's 12- or 24-hour clock, as a format. */
    private static function clock(User $for): string
    {
        return Shell::preferences($for)['clock'] === '24h' ? 'H:i' : 'g:i A';
    }

    private static function local(CarbonInterface $at, User $for): CarbonInterface
    {
        return $at->copy()->setTimezone(app(SettingsRepository::class)->timezoneFor($for));
    }
}
