<?php

declare(strict_types=1);

namespace App\Services\Madad\Facts;

/** Where a sentence, or a part of it between commas, begins and ends in a line of Arabic, Urdu or English. Pure. */
final class Sentences
{
    private const ENDS = ['.', '?', '!', '؟', '۔', "\n"];

    private const PARTS = [',', '،', ';', '؛', ':'];

    private const QUESTION = ['?', '؟'];

    /** Longer words that are written with a point in front of a number. */
    private const SHORTENED = ['approx', 'incl', 'excl'];

    /**
     * The sentence (or, with [$clauses], the part between commas) that holds the characters [$from, $to).
     *
     * @return array{0: int, 1: int} without the spaces at its ends; a sentence keeps its last mark
     */
    public static function around(string $text, int $from, int $to, bool $clauses): array
    {
        $chars = mb_str_split($text, 1, 'UTF-8');
        $marks = $clauses ? [...self::ENDS, ...self::PARTS] : self::ENDS;
        $start = $from;
        while ($start > 0 && ! self::endsAt($chars, $start - 1, $marks)) {
            $start--;
        }
        $end = $to;
        $count = count($chars);
        while ($end < $count && ! self::endsAt($chars, $end, $marks)) {
            $end++;
        }
        if ($end < $count && ! $clauses && $chars[$end] !== "\n") {
            $end++;
        }
        while ($start < $from && trim($chars[$start]) === '') {
            $start++;
        }
        while ($end > $to && trim($chars[$end - 1]) === '') {
            $end--;
        }

        return [$start, $end];
    }

    /**
     * Every part of a text between commas, full stops and question marks.
     *
     * @return list<array{0: int, 1: int}>
     */
    public static function parts(string $text): array
    {
        $length = mb_strlen($text, 'UTF-8');
        $parts = [];
        for ($at = 0; $at < $length; $at = $end + 1) {
            [$from, $end] = self::around($text, $at, $at, clauses: true);
            if ($end > $from) {
                $parts[] = [$from, $end];
            }
            $end = max($end, $at);
        }

        return $parts;
    }

    /** Whether the sentence that goes on after character [$at] ends with a question mark. */
    public static function isAsked(string $text, int $at): bool
    {
        $chars = mb_str_split($text, 1, 'UTF-8');
        // The mark can already be the last character of the piece itself.
        for ($i = max(0, $at - 1); $i < count($chars); $i++) {
            if (self::endsAt($chars, $i, self::ENDS)) {
                return in_array($chars[$i], self::QUESTION, true);
            }
        }

        return false;
    }

    /**
     * A mark ends something only where it is one: not the point in "2.5", the comma in "5,000", the colon in "3:30",
     * the points in "ر.س", nor the one in "Rs. 5,000".
     *
     * @param  list<string>  $chars
     * @param  list<string>  $marks
     */
    private static function endsAt(array $chars, int $i, array $marks): bool
    {
        $mark = $chars[$i];
        if (! in_array($mark, $marks, true)) {
            return false;
        }
        $next = $chars[$i + 1] ?? ' ';
        $before = $chars[$i - 1] ?? ' ';
        if (self::isDigit($before) && self::isDigit($next)) {
            return false;
        }
        if ($mark !== '.') {
            return true;
        }
        if (trim($next) !== '' && ! in_array($next, [...self::ENDS, '"', '”', '»', ')'], true)) {
            return false;
        }
        // "Rs. 5,000", "max. 4": a short word, its point, then a number.
        $after = $i + 1;
        while (isset($chars[$after]) && trim($chars[$after]) === '') {
            $after++;
        }
        $word = '';
        for ($n = $i - 1; isset($chars[$n]) && preg_match('/\p{L}/u', $chars[$n]) === 1; $n--) {
            $word = mb_strtolower($chars[$n], 'UTF-8').$word;
        }
        $isShort = $word !== '' && (mb_strlen($word, 'UTF-8') <= 3 || in_array($word, self::SHORTENED, true));

        return ! ($isShort && isset($chars[$after]) && self::isDigit($chars[$after]));
    }

    private static function isDigit(string $char): bool
    {
        return preg_match('/\p{Nd}/u', $char) === 1;
    }
}
