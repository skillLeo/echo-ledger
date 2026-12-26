<?php

declare(strict_types=1);

namespace App\Services\Madad\Shown;

use App\Filament\Support\ConsoleDates;
use App\Filament\Support\Shell;
use Illuminate\Support\Carbon;

/**
 * Days and times of People & projects in its three languages: the digits 0-9 and our calendar, as in the design ("Tue 1 Dec
 * 2026, 3:12 PM", «الثلاثاء 1 ديسمبر 2026، 3:12 م»), in the person's time zone and with their 12- or 24-hour clock.
 */
final readonly class Clock
{
    public function __construct(private PeopleWords $words, private string $zone) {}

    /** "Tue 1 Dec 2026", or without its weekday. */
    public function full(string $at, bool $weekday = true): string
    {
        return (string) ValueWords::day($this->on($at)->toDateString(), $this->words->lang, short: true, year: true, weekday: $weekday);
    }

    /** "24 Nov" */
    public function short(string $at): string
    {
        return (string) ValueWords::day($this->on($at)->toDateString(), $this->words->lang, short: true, weekday: false);
    }

    /** "Tue 1 Dec 2026, 3:12 PM" */
    public function moment(string $at): string
    {
        return $this->words->w('dayAndTime', ['day' => $this->full($at), 'time' => $this->time($this->on($at))]);
    }

    /** The next call: "today, 11:00 AM", "Wednesday, 4:00 PM", later "14 January, 4:00 PM". */
    public function next(string $at): string
    {
        $on = $this->on($at);
        $days = $this->daysTo($on);
        $day = match (true) {
            $days <= 0 => $this->words->w('today'),
            $days === 1 => $this->words->w('tomorrow'),
            $days < 7 => (string) ValueWords::text(['kind' => 'weekday', 'value' => strtolower($on->englishDayOfWeek)], $this->words->lang),
            default => (string) ValueWords::day($on->toDateString(), $this->words->lang, weekday: false),
        };

        return $this->words->w('dayAndTime', ['day' => $day, 'time' => $this->time($on)]);
    }

    /** The last call: "today", "yesterday", "Sunday 3 January"; from another year than this winter's, with the year. */
    public function last(string $at): string
    {
        $on = $this->on($at);
        $ago = -$this->daysTo($on);

        return match (true) {
            $ago <= 0 => $this->words->w('today'),
            $ago === 1 => $this->words->w('yesterday'),
            default => (string) ValueWords::day($on->toDateString(), $this->words->lang, year: $ago > 180),
        };
    }

    public function isToday(string $at): bool
    {
        return $this->daysTo($this->on($at)) === 0;
    }

    /** What the clock shows at [$zone] now, with its weekday when that is not today here. */
    public function there(string $zone): string
    {
        $there = now($zone);
        $time = $this->time($there);

        return $there->toDateString() === now($this->zone)->toDateString() ? $time : $this->words->w('dayAndTime', [
            'day' => (string) ValueWords::text(['kind' => 'weekday', 'value' => strtolower($there->englishDayOfWeek)], $this->words->lang), 'time' => $time,
        ]);
    }

    /** A place in a recording: 14:32, also past the hour. */
    public static function at(int $ms): string
    {
        return intdiv($ms, 60_000).':'.str_pad((string) (intdiv($ms, 1000) % 60), 2, '0', STR_PAD_LEFT);
    }

    /** It never breaks in two. */
    private function time(Carbon $on): string
    {
        $format = Shell::timeFormat();
        $time = $this->words->lang === 'ar' ? str_replace(['AM', 'PM'], ['ص', 'م'], $on->format($format)) : ConsoleDates::time($on, $format, $this->words->lang);

        return str_replace(' ', "\u{a0}", $time);
    }

    private function on(string $at): Carbon
    {
        return Carbon::parse($at)->setTimezone($this->zone);
    }

    private function daysTo(Carbon $on): int
    {
        return (int) round(now($this->zone)->startOfDay()->diffInDays($on->copy()->startOfDay()));
    }
}
