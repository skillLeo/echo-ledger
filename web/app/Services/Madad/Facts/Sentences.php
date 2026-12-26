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

    private const TEXTS_KEPT = 200;

    /** @var array<string, array{chars: list<string>, ends: array<int, true>, commas: array<int, true>, parts: list<array{0: int, 1: int}>|null}> */
    private static array $texts = [];

    /**
     * The sentence (or, with [$clauses], the part between commas) that holds the characters [$from, $to).
     *
     * @return array{0: int, 1: int} without the spaces at its ends; a sentence keeps its last mark
     */
    public static function around(string $text, int $from, int $to, bool $clauses): array
    {
        ['chars' => $chars, 'ends' => $ends, 'commas' => $commas] = self::cut($text);
        $start = $from;
        while ($start > 0 && ! isset($ends[$start - 1]) && ! ($clauses && isset($commas[$start - 1]))) {
            $start--;
        }
        $end = $to;
        $count = count($chars);
        while ($end < $count && ! isset($ends[$end]) && ! ($clauses && isset($commas[$end]))) {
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
        $cut = self::cut($text);
        if ($cut['parts'] !== null) {
            return $cut['parts'];
        }
        $length = count($cut['chars']);
        $parts = [];
        for ($at = 0; $at < $length; $at = $end + 1) {
            [$from, $end] = self::around($text, $at, $at, clauses: true);
            // Without the space in front, as `around` gives it: else the first part of a sentence begins before the sentence does.
            while ($from < $end && trim($cut['chars'][$from]) === '') {
                $from++;
            }
            if ($end > $from) {
                $parts[] = [$from, $end];
            }
            $end = max($end, $at);
        }

        return self::$texts[$text]['parts'] = $parts;
    }

    /**
     * The letters of a text and which of them end a sentence or only a part of it. The gates ask a hundred things about one
     * line, so the last ones are kept.
     *
     * @return array{chars: list<string>, ends: array<int, true>, commas: array<int, true>, parts: list<array{0: int, 1: int}>|null}
     */
    private static function cut(string $text): array
    {
        if (! isset(self::$texts[$text])) {
            $chars = mb_str_split($text, 1, 'UTF-8');
            $ends = $commas = [];
            foreach ($chars as $i => $char) {
                if (self::endsAt($chars, $i, self::ENDS)) {
                    $ends[$i] = true;
                } elseif (self::endsAt($chars, $i, self::PARTS)) {
                    $commas[$i] = true;
                }
            }
            self::$texts = count(self::$texts) < self::TEXTS_KEPT ? self::$texts : [];
            self::$texts[$text] = ['chars' => $chars, 'ends' => $ends, 'commas' => $commas, 'parts' => null];
        }

        return self::$texts[$text];
    }

    /** Whether the sentence that goes on after character [$at] ends with a question mark. */
    public static function isAsked(string $text, int $at): bool
    {
        ['chars' => $chars, 'ends' => $ends] = self::cut($text);
        // The mark can already be the last character of the piece itself.
        for ($i = max(0, $at - 1), $count = count($chars); $i < $count; $i++) {
            if (isset($ends[$i])) {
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
