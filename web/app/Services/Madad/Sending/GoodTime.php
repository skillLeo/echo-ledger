<?php

declare(strict_types=1);

namespace App\Services\Madad\Sending;

use DateTimeImmutable;
use DateTimeZone;

/**
 * When a reminder may go to somebody: never at night where they are, and never on the weekly day off of their country. The
 * country comes from their time zone; the clock and the days are counted there, not where the owner is.
 */
final class GoodTime
{
    private const FROM = 8;

    private const UNTIL = 21;

    /** The days off by country, 1 is Monday. Everywhere else: Saturday and Sunday. */
    private const DAYS_OFF = [
        'SA' => [5, 6], 'KW' => [5, 6], 'BH' => [5, 6], 'QA' => [5, 6], 'OM' => [5, 6], 'YE' => [5, 6], 'JO' => [5, 6], 'IQ' => [5, 6], 'SY' => [5, 6], 'PS' => [5, 6], 'EG' => [5, 6],
        'DZ' => [5, 6], 'LY' => [5, 6], 'SD' => [5, 6], 'IL' => [5, 6], 'BD' => [5, 6], 'MV' => [5, 6], 'AF' => [4, 5], 'IR' => [5], 'DJ' => [5], 'SO' => [5], 'PK' => [7], 'IN' => [7], 'NP' => [6],
    ];

    /**
     * The next moment for a reminder, and why it is not now.
     *
     * @return array{at: DateTimeImmutable, why: 'night'|'day_off'|null}
     */
    public static function next(DateTimeImmutable $now, DateTimeZone $zone): array
    {
        [$at, $why] = [$now->setTimezone($zone), null];
        while (($no = self::no($at, $zone)) !== null) {
            $why ??= $no;
            // Early in the night the morning is still today; late, or on a day off, it is the next day.
            $at = ((int) $at->format('G') < self::FROM && $no === 'night' ? $at : $at->modify('+1 day'))->setTime(self::FROM, 0);
        }

        return ['at' => $at, 'why' => $why];
    }

    /** @return 'night'|'day_off'|null */
    private static function no(DateTimeImmutable $at, DateTimeZone $zone): ?string
    {
        $country = $zone->getLocation()['country_code'] ?? '';
        if (in_array((int) $at->format('N'), self::DAYS_OFF[$country] ?? [6, 7], true)) {
            return 'day_off';
        }

        return (int) $at->format('G') < self::FROM || (int) $at->format('G') >= self::UNTIL ? 'night' : null;
    }
}
