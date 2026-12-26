<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed;

/** A day on a page. Code writes it, never an AI, so the weekday always fits the date. */
final class PageDay
{
    /** One way to write a day, "2027-01-14": two ways would be two fingerprints of one page. */
    public static function isDay(string $day): bool
    {
        return preg_match('/^(20\d\d)-(\d\d)-(\d\d)$/D', $day, $found) === 1 && checkdate((int) $found[2], (int) $found[3], (int) $found[1]);
    }

    /** "16:00" */
    public static function isTime(string $time): bool
    {
        return preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $time) === 1;
    }

    /** 2027-01-14 is "Thursday 14 January 2027". */
    public static function write(string $day, string $lang): string
    {
        $words = PageWords::table();
        if (! self::isDay($day) || ! isset($words['weekdays'][$lang], $words['months'][$lang])) {
            throw new Refused(Reason::BadValue);
        }
        $date = new \DateTimeImmutable($day, new \DateTimeZone('UTC'));

        return $words['weekdays'][$lang][(int) $date->format('N') - 1].' '.$date->format('j').' '.$words['months'][$lang][(int) $date->format('n') - 1].' '.$date->format('Y');
    }
}
