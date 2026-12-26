<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed;

use App\Support\Brand;
use DateTimeImmutable;
use DateTimeZone;

/**
 * The days of a page everybody said yes to, as a calendar file (RFC 5545). The same page always gives the same file, so whoever
 * opens it twice has every day once. The address of the page is not in it: a calendar is often shared with others.
 */
final class PageCalendar
{
    /** Bytes of one line; a longer one goes on in the next. */
    private const LINE = 75;

    /**
     * @param  string  $page  the id of the page: with it a later version changes the same days and adds none
     * @param  int  $at  when everybody had said yes
     */
    public static function of(PageLook $look, string $page, int $version, int $at): string
    {
        $about = implode("\n", array_filter([$look->title(), $look->from()]));
        $lines = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//'.self::text(Brand::name()).'//Page//EN', 'CALSCALE:GREGORIAN', 'METHOD:PUBLISH'];
        foreach ($look->days() as $day) {
            $zone = $day['time'] === null ? null : $look->zoneOf((string) $day['date'], $day['time']);
            $says = $zone === null && $day['time'] !== null ? $day['says'].', '.$look->time((string) $day['date'], $day['time']) : $day['says'];
            $lines = [...$lines, 'BEGIN:VEVENT', 'UID:'.substr(hash('sha256', $page.'|'.$day['id']), 0, 32).'@'.(parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'localhost'),
                'DTSTAMP:'.gmdate('Ymd\THis\Z', $at), 'SEQUENCE:'.($version - 1), ...self::when((string) $day['date'], $day['time'], $zone),
                'SUMMARY:'.self::text($says), ...($about === '' ? [] : ['DESCRIPTION:'.self::text($about)]), 'TRANSP:TRANSPARENT', 'END:VEVENT'];
        }

        return implode('', array_map(self::folded(...), [...$lines, 'END:VCALENDAR']));
    }

    /** @return list<string> a whole day, or a time when it is known in which zone it is */
    private static function when(string $date, ?string $time, ?DateTimeZone $zone): array
    {
        if ($time !== null && $zone !== null) {
            return ['DTSTART:'.(new DateTimeImmutable("{$date} {$time}", $zone))->setTimezone(new DateTimeZone('UTC'))->format('Ymd\THis\Z')];
        }
        $day = new DateTimeImmutable($date, new DateTimeZone('UTC'));

        return ['DTSTART;VALUE=DATE:'.$day->format('Ymd'), 'DTEND;VALUE=DATE:'.$day->modify('+1 day')->format('Ymd')];
    }

    /** Somebody's words as a value: they never begin a line of their own. The signs for the direction are for pages only. */
    private static function text(string $words): string
    {
        return str_replace(["\r\n", "\r", "\n"], '\n', addcslashes((string) preg_replace('/[\x{2066}-\x{2069}]/u', '', $words), '\\;,'));
    }

    private static function folded(string $line): string
    {
        $parts = [];
        while (strlen($line) > self::LINE - ($parts === [] ? 0 : 1)) {
            $part = mb_strcut($line, 0, self::LINE - ($parts === [] ? 0 : 1), 'UTF-8');
            $parts[] = $part;
            $line = substr($line, strlen($part));
        }

        return implode("\r\n ", [...$parts, $line])."\r\n";
    }
}
