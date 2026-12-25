<?php

namespace App\Services\Madad\KeyFacts;

use IntlChar;
use Normalizer;

/**
 * Folding, tokens and the number rules the key facts reader shares with the Python, Rust and Kotlin readers. Positions
 * are counted in characters (code points) inside the reader and in UTF-16 units at the border ([utf16]).
 */
final class Text
{
    /** Vowel marks, tatweel and direction marks: dropped before matching, never in what the user sees. */
    public const MARKS = '\x{0610}-\x{061a}\x{0640}\x{064b}-\x{065f}\x{0670}\x{06d6}-\x{06ed}\x{200b}-\x{200f}\x{202a}-\x{202e}\x{2066}-\x{2069}\x{061c}';

    /** A letter as the shared rules count it: any letter, letter number or other number (not a decimal digit). */
    public const LETTER = '\p{L}\p{Nl}\p{No}';

    /** White space as the shared rules count it (Python's str.isspace). */
    public const SPACE = '[\t\n\x{0b}\x{0c}\r\x{1c}-\x{1f}\x{85}\p{Z}]';

    private const SAME_LETTER = [
        'أ' => 'ا', 'إ' => 'ا', 'ٱ' => 'ا', 'ى' => 'ي', 'ی' => 'ي', 'ې' => 'ي', 'ے' => 'ي', 'ۓ' => 'ي', 'ئ' => 'ي', 'ؤ' => 'و',
        'ة' => 'ه', 'ۃ' => 'ه', 'ہ' => 'ه', 'ھ' => 'ه', 'ە' => 'ه', 'ۀ' => 'ه', 'ۂ' => 'ه', 'ک' => 'ك', 'ں' => 'ن', 'ء' => '', '’' => "'", '`' => "'",
    ];

    private const PREFIXES = ['وبال', 'وال', 'بال', 'فال', 'كال', 'هال', 'ولل', 'لل', 'ال', 'وب', 'ول', 'و', 'ب', 'ل', 'ف', 'ك'];

    /** @var array<string, string> */
    private static array $folded = [];

    /** One line is asked about a hundred lists of words, one after the other: the last ones stay cut into words. */
    private const LINES_KEPT = 200;

    /** @var array<string, list<Token>> */
    private static array $cut = [];

    /** One simple form for matching: no vowel marks, one form per letter, normal digits, small letters. */
    public static function fold(string $word, string $lang = 'ar'): string
    {
        $key = $lang === 'ur' ? 'u'.$word : 'a'.$word;
        if (isset(self::$folded[$key])) {
            return self::$folded[$key];
        }
        $w = Normalizer::normalize($word, Normalizer::FORM_KC);
        $w = preg_replace('/['.self::MARKS.']/u', '', $w === false ? $word : $w) ?? '';
        $w = strtr($w, self::SAME_LETTER);
        if ($lang !== 'ur') { // in Urdu, آٹھ (eight) and اٹھ (get up) must stay different
            $w = str_replace('آ', 'ا', $w);
        }
        $w = preg_replace_callback('/\p{N}/u', static function (array $m): string {
            $cp = IntlChar::ord($m[0]);
            $type = IntlChar::getIntPropertyValue($cp, IntlChar::PROPERTY_NUMERIC_TYPE);

            return $type === IntlChar::NT_DECIMAL || $type === IntlChar::NT_DIGIT ? (string) (int) IntlChar::getNumericValue($cp) : $m[0];
        }, $w) ?? '';
        $w = mb_strtolower($w, 'UTF-8');
        if (count(self::$folded) > 20000) {
            self::$folded = [];
        }

        return self::$folded[$key] = $w;
    }

    /** @return list<Token> */
    public static function tokens(string $text, string $lang): array
    {
        $key = $lang.' '.$text;
        if (! isset(self::$cut[$key])) {
            self::$cut = count(self::$cut) < self::LINES_KEPT ? self::$cut : [];
            self::$cut[$key] = self::cut($text, $lang);
        }

        return self::$cut[$key];
    }

    /** @return list<Token> */
    private static function cut(string $text, string $lang): array
    {
        static $pattern = null;
        $pattern ??= '/د\.'.self::SPACE.'?إ\.?|ر\.'.self::SPACE.'?س\.?|ر\.'.self::SPACE.'?ق\.?|د\.'.self::SPACE.'?ك\.?|ر\.'.self::SPACE.'?ع\.?'
            .'|[AaPp]\.'.self::SPACE.'?[Mm]\.?|US\$'
            .'|\p{Nd}+(?:[.,:\/٬٫،]\p{Nd}+)*'
            .'|(?:['.self::LETTER.']|['.self::MARKS.'])+(?:[\'’]['.self::LETTER.']+)*'
            .'|[%٪$€£₹]/u';
        preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);
        $out = [];
        $lastByte = 0;
        $lastChar = 0;
        foreach ($matches as $m) {
            [$raw, $byte] = $m[0];
            $gap = substr($text, $lastByte, $byte - $lastByte);
            $start = $lastChar + mb_strlen($gap, 'UTF-8');
            $end = $start + mb_strlen($raw, 'UTF-8');
            $word = self::fold($raw, $lang);
            if (str_ends_with($word, '.')) {
                $word = substr($word, 0, -1); // د.إ. and د.إ, a.m. and a.m
            }
            $word = AsHeard::usual($word, $lang); // ڈیرہمز
            $out[] = new Token($raw, $word, $start, $end, $gap, preg_match('/[A-Za-z]/', $raw) === 1);
            $lastByte = $byte + strlen($raw);
            $lastChar = $end;
        }

        return $out;
    }

    /**
     * وخمسين -> (و, خمسين). Arabic writes "and", "the", "for", "with" inside the next word.
     *
     * @return list<array{0: string, 1: string}>
     */
    public static function arabicPrefixes(string $word): array
    {
        $out = [];
        $length = mb_strlen($word, 'UTF-8');
        foreach (self::PREFIXES as $p) {
            if (str_starts_with($word, $p) && $length - mb_strlen($p, 'UTF-8') >= 2) {
                $out[] = [$p, substr($word, strlen($p))];
            }
        }

        return $out;
    }

    /** Python's str.strip(): white space off both ends. */
    public static function strip(string $text): string
    {
        return preg_replace('/^'.self::SPACE.'+|'.self::SPACE.'+$/u', '', $text) ?? $text;
    }

    /** The first character of [$word] is a digit (words are folded, so digits are 0-9). */
    public static function startsWithDigit(string $word): bool
    {
        return $word !== '' && $word[0] >= '0' && $word[0] <= '9';
    }

    /** A number with Python's typing: a whole number is an int, any other a float, rounded to 4 places. */
    public static function tidy(int|float|string $v): int|float
    {
        $v = (float) sprintf('%.4F', (float) $v);

        return floor($v) === $v && abs($v) < 9.0e18 ? (int) $v : $v;
    }

    /** Python's round(x): to the nearest whole number, a tie to the even one. */
    public static function roundHalfEven(float $x): int
    {
        $floor = floor($x);
        $part = $x - $floor;
        if ($part === 0.5) {
            return (int) (fmod($floor, 2.0) === 0.0 ? $floor : $floor + 1);
        }

        return (int) round($x);
    }

    /** Python's a % b: the sign of b; an int when both are ints. */
    public static function mod(int|float $a, int|float $b): int|float
    {
        if (is_int($a) && is_int($b)) {
            $r = $a % $b;

            return $r !== 0 && (($r < 0) !== ($b < 0)) ? $r + $b : $r;
        }
        $r = fmod((float) $a, (float) $b);

        return $r != 0.0 && (($r < 0) !== ($b < 0)) ? $r + $b : $r;
    }

    /** Python's a // b. */
    public static function floorDiv(int|float $a, int|float $b): int|float
    {
        return is_int($a) && is_int($b) ? intdiv($a - self::mod($a, $b), $b) : floor($a / $b);
    }

    /** A float that is a whole number (Python's float(v).is_integer()). */
    public static function isWhole(int|float $v): bool
    {
        return is_int($v) || floor($v) === $v;
    }

    /** One key for values that Python counts as equal (7000 == 7000.0, "7000" is not 7000). */
    public static function key(mixed $v): string
    {
        if (is_bool($v)) {
            return 'n:'.(int) $v;
        }
        if (is_int($v) || is_float($v)) {
            return 'n:'.(is_float($v) && floor($v) === $v && abs($v) < 9.0e18 ? (string) (int) $v : (string) $v);
        }

        return $v === null ? 'null' : 's:'.$v;
    }

    /** Python's == for the values of facts. */
    public static function same(mixed $a, mixed $b): bool
    {
        return self::key($a) === self::key($b);
    }

    /**
     * Python's `x in (…)` for numbers and words.
     *
     * @param  array<mixed>  $list
     */
    public static function in(mixed $v, array $list): bool
    {
        foreach ($list as $x) {
            if (self::same($v, $x)) {
                return true;
            }
        }

        return false;
    }

    /** A fact's value in words; a whole number has no point. */
    public static function str(mixed $v): string
    {
        return is_float($v) && floor($v) === $v && abs($v) < 1e16 ? sprintf('%.0F', $v) : (string) $v;
    }

    /** The number of a fact's value, or null when the value is words. */
    public static function number(mixed $v): int|float|null
    {
        return is_int($v) || is_float($v) ? $v : null;
    }

    /** One or more of the digits 0 to 9 and nothing else. */
    public static function allDigits(string $s): bool
    {
        return $s !== '' && strspn($s, '0123456789') === strlen($s);
    }

    /** At most one letter more, less or other. */
    public static function oneSlip(string $x, string $y): bool
    {
        [$a, $b] = [mb_str_split($x), mb_str_split($y)];
        if (count($a) > count($b)) {
            [$a, $b] = [$b, $a];
        }
        $more = count($b) - count($a);
        if ($more > 1) {
            return false;
        }
        $same = 0;
        while ($same < count($a) && $a[$same] === $b[$same]) {
            $same++;
        }

        return array_slice($a, $more === 0 ? $same + 1 : $same) === array_slice($b, $same + 1);
    }

    /** A position in characters as UTF-16 units (how the shared record and JavaScript count). */
    public static function utf16(string $text, int $chars): int
    {
        return intdiv(strlen(mb_convert_encoding(mb_substr($text, 0, $chars, 'UTF-8'), 'UTF-16LE', 'UTF-8')), 2);
    }
}
