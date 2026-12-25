<?php

declare(strict_types=1);

namespace App\Support;

use IntlChar;

/**
 * A phone number as the server compares it: the country it was written with, if any, and the number inside that country.
 * "050 123 4567", "+966 50 123 4567" and "00966501234567" are one number; "+966 50 123 4567" and "+971 50 123 4567" are
 * two. Written the local way a number names no country, so it can be either: whoever compares decides what to do then.
 */
final readonly class PhoneNumber
{
    /** Shorter than this is no number of a person. */
    private const MIN_DIGITS = 6;

    /**
     * The country codes of one and two digits; all others have three. No number in the world has more than 15 digits: more
     * are two numbers in one field, and what they begin with says nothing about the last one, which is compared.
     */
    private const COUNTRY = '/^(?!\d{16})(1|7|2[07]|3[0-469]|4[013-9]|5[1-8]|6[0-6]|8[1246]|9[0-58]|[2-9]\d\d)0*(\d{'.self::MIN_DIGITS.',})$/';

    /** Codes people also write without + or 00, each with the length of a number there, so no local number is taken for one. */
    private const WITHOUT_PLUS = '/^(?:(?:92|44)0?\d{10}|9660?\d{9}|9710?\d{8,9}|(?:965|968|973|974)\d{8})$/';

    /**
     * What is dialled before a country's code: 00 nearly everywhere, 0011 from Australia, 011 from America. 011 is Riyadh's
     * and Delhi's own code too, so it counts only before more digits than any number at home has; no number of America
     * begins with 1, so 0011 is never 00 and America.
     */
    private const ABROAD = '/^(?:0011|011(?=\d{11})|00+)/';

    /**
     * @param  string|null  $country  its calling code ("966"), or null when it was written without one
     * @param  string  $key  what one number has in common however it is written: its last 10 digits inside the country
     * @param  string  $digits  all of them, the country's code first when there is one
     */
    private function __construct(public ?string $country, public string $key, private string $digits) {}

    /** Null when it is too short to be a phone number. */
    public static function read(?string $phone): ?self
    {
        // "٠٥٠" is "050".
        $text = (string) preg_replace_callback('/\p{Nd}/u', fn (array $digit): string => (string) IntlChar::charDigitValue($digit[0]), (string) $phone);
        $digits = (string) preg_replace('/\D+/', '', $text);
        if (strlen($digits) < self::MIN_DIGITS) {
            return null;
        }
        $abroad = preg_match('/^\D*\+/', $text) === 1 || preg_match(self::ABROAD, $digits) === 1 || preg_match(self::WITHOUT_PLUS, $digits) === 1;
        if ($abroad && preg_match(self::COUNTRY, (string) preg_replace(self::ABROAD, '', $digits), $part) === 1) {
            return new self($part[1], substr($part[2], -10), $part[1].$part[2]);
        }
        $local = ltrim($digits, '0');

        return $local === '' ? null : new self(null, substr($local, -10), $local);
    }

    /** Whether both can be the same number: a country is compared only when both were written with one. */
    public function same(self $other): bool
    {
        if ($this->country !== null && $other->country !== null) {
            return $this->digits === $other->digits;
        }

        // The second: one of them has its country's code and only lacks the + ("33612345678" and "+33 6 12 34 56 78").
        return $this->key === $other->key || $this->digits === $other->digits;
    }

    /** As it is kept to compare: "+966501234567", or "501234567" when the country is not known. */
    public function written(): string
    {
        return $this->country !== null ? '+'.$this->digits : $this->key;
    }

    /**
     * The keys under which the same number can be stored: its own, and those of a number written without its +.
     *
     * @return list<string>
     */
    public function keys(): array
    {
        $keys = [$this->key, substr($this->digits, -10)];
        if ($this->country === null && strlen($this->digits) > 10 && preg_match(self::COUNTRY, $this->digits, $part) === 1) {
            $keys[] = substr($part[2], -10);
        }

        return array_values(array_unique($keys));
    }
}
