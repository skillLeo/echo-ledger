<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed;

use JsonException;
use Normalizer;
use stdClass;

/**
 * One exact way to write a page as text, and its fingerprint: the same page gives the same 64 letters and digits on every
 * server, and one comma more gives others. Fields are sorted, letters have one form, and there is no number with a point.
 */
final class PageText
{
    private const FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS | JSON_THROW_ON_ERROR;

    /** Deeper than any page. */
    private const DEEPEST = 16;

    /**
     * Signs that nobody sees. Some turn the letters behind them round, so "5,000" is read as "000,5"; others hide between two
     * digits. The two that join or part Urdu letters stay, but not beside a digit.
     */
    private const UNSEEN = '/[\x{00ad}\x{034f}\x{061c}\x{180e}\x{200b}\x{200e}\x{200f}\x{202a}-\x{202e}\x{2060}-\x{206f}\x{feff}]|(?<=\d)[\x{200c}\x{200d}]|[\x{200c}\x{200d}](?=\d)/u';

    /** Letters without a shape: a line or a name of them is empty. */
    private const BLANK = '\x{115f}\x{1160}\x{2800}\x{3164}\x{ffa0}';

    public static function of(mixed $body): string
    {
        try {
            return json_encode(self::clean($body), self::FLAGS);
        } catch (JsonException) {
            throw new Refused(Reason::BadText);
        }
    }

    public static function fingerprint(mixed $body): string
    {
        return hash('sha256', self::of($body));
    }

    /**
     * Reads text that came from outside. Read in the usual way, {} and [] are the same to PHP, and so are {"0": "a"} and
     * ["a"]: here they are refused before anything is saved.
     */
    public static function read(string $json): mixed
    {
        try {
            return self::clean(json_decode($json, false, self::DEEPEST, JSON_THROW_ON_ERROR));
        } catch (JsonException) {
            throw new Refused(Reason::BadText);
        }
    }

    /** What somebody typed, in one form: on one line, and without signs that nobody sees and that turn its letters round. */
    public static function typed(string $text): string
    {
        $text = Normalizer::normalize($text, Normalizer::FORM_C);
        if ($text === false) {
            throw new Refused(Reason::BadText);
        }

        return trim((string) preg_replace(['/[\p{Cc}\p{Zl}\p{Zp}'.self::BLANK.']+/u', self::UNSEEN, '/^[\p{Z}\x{200c}\x{200d}]+|[\p{Z}\x{200c}\x{200d}]+$/u'], [' ', '', ''], $text));
    }

    /** The digits of an Arabic or Urdu keyboard as 0 to 9, without the signs such a keyboard puts beside them. */
    public static function plainDigits(string $text): string
    {
        static $digits = null;
        $digits ??= array_combine([...mb_str_split('٠١٢٣٤٥٦٧٨٩'), ...mb_str_split('۰۱۲۳۴۵۶۷۸۹')], array_map(strval(...), [...range(0, 9), ...range(0, 9)]));

        return trim(strtr((string) preg_replace('/[\x{200b}-\x{200f}\x{061c}\x{202a}-\x{202e}\x{2066}-\x{2069}]/u', '', $text), $digits));
    }

    private static function clean(mixed $x, int $depth = 0): mixed
    {
        if ($depth > self::DEEPEST) {
            throw new Refused(Reason::BadText);
        }
        if ($x === null || is_bool($x) || is_int($x)) {
            return $x;
        }
        if (is_float($x)) {
            throw new Refused(Reason::NoFloats);
        }
        if (is_string($x)) {
            $text = Normalizer::normalize($x, Normalizer::FORM_C);

            return $text === false ? throw new Refused(Reason::BadText) : $text;
        }
        if (is_array($x) && array_is_list($x)) {
            return array_map(static fn (mixed $one): mixed => self::clean($one, $depth + 1), $x);
        }
        if (! is_array($x) && ! $x instanceof stdClass) {
            throw new Refused(Reason::BadText);
        }
        $fields = [];
        foreach ($x as $key => $value) {
            // PHP turns a field called "12" into the number 12, and a page with it into another page.
            if (is_int($key) || preg_match('/^(?!-?\d+$)[\x21-\x7e]+$/D', $key) !== 1) {
                throw new Refused(Reason::BadKey);
            }
            $fields[$key] = self::clean($value, $depth + 1);
        }
        if ($fields === []) {
            throw new Refused(Reason::EmptyObject);
        }
        ksort($fields, SORT_STRING);

        return $fields;
    }
}
