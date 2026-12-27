<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed;

/** Money on a page: a whole number of the smallest coin, so nothing is lost by rounding. Code writes it, never an AI. */
final class PageMoney
{
    /** The most coins one line may have: with more, a percent of it is no whole number for the computer any more. */
    public const MOST = 1_000_000_000_000_000;

    public static function isUnit(string $unit): bool
    {
        return isset(PageWords::table()['money']['en'][$unit]);
    }

    /** Digits after the point: three in Kuwait, Bahrain and Oman. */
    public static function places(string $unit): int
    {
        return in_array($unit, PageWords::table()['money']['three_decimals'], true) ? 3 : 2;
    }

    /**
     * "5,000" SAR is 500000 halalas, however the keyboard writes its digits. A comma only stands between thousands: whoever
     * types "1,5" means one and a half, and never gets 15. In Pakistan 150,000 is also written 1,50,000.
     */
    public static function toCoins(string $amount, string $unit): int
    {
        $typed = strtr(PageText::plainDigits($amount), ['٬' => ',', '٫' => '.']);
        $places = self::places($unit);
        $pakistan = $unit === 'PKR' ? '|\d{1,2}(?:,\d{2})+,\d{3}' : '';
        if (! self::isUnit($unit) || preg_match('/^(\d{1,3}(?:,\d{3})+'.$pakistan.'|\d+)(?:\.(\d*))?$/D', $typed, $found) !== 1 || strlen($found[2] ?? '') > $places) {
            throw new Refused(Reason::BadAmount);
        }
        $coins = ltrim(str_replace(',', '', $found[1]).str_pad($found[2] ?? '', $places, '0'), '0');
        if (strlen($coins) > strlen((string) self::MOST) || (int) $coins > self::MOST) {
            throw new Refused(Reason::BadAmount);
        }

        return (int) $coins;
    }

    /** 500000 SAR is "5,000 SAR" and "5,000 ريال", 8000 is "80 ريالًا": in Arabic the word goes by the number. */
    public static function write(int $coins, string $unit, string $lang): string
    {
        $word = PageWords::table()['money'][$lang][$unit] ?? null;
        if ($word === null || $coins < 0) {
            throw new Refused(Reason::BadValue);
        }
        $places = self::places($unit);
        [$whole, $part] = [intdiv($coins, 10 ** $places), $coins % 10 ** $places];
        if (is_array($word)) {
            $last = $whole % 100;
            $word = $word[match (true) {
                $part > 0 || $last < 3 => 'other',
                $last <= 10 => 'few',
                default => 'many',
            }];
        }

        return number_format($whole).($part > 0 ? '.'.str_pad((string) $part, $places, '0', STR_PAD_LEFT) : '').' '.$word;
    }
}
