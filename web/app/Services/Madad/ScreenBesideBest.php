<?php

declare(strict_types=1);

namespace App\Services\Madad;

use App\Services\Accuracy\ErrorRates;
use App\Services\Madad\KeyFacts\Book;
use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\KeyFacts;
use App\Services\Madad\KeyFacts\Text;

/**
 * After a captioned call: each line as it stood on the screen (CallLines::of) beside the words of the best transcript that
 * belong to it, with the words that differ marked on both sides (MA-12c). Two engines never cut a talk at the same places, so
 * the words are laid beside each other by side, by time and by themselves, not line by line. Pure: it reads and saves nothing.
 *
 * No difference: capitals, punctuation, vowel signs, digits of another script, short forms ("don't"), a word written as two,
 * a word said twice, "um", and the same value written another way ("15,000", "fifteen thousand").
 *
 * A Run is words that stand together, and whether they differ.
 *
 * @phpstan-type Run array{0: string, 1: bool}
 * @phpstan-type Row array{at: int, side: string, speaker: string|null, lang: string|null, screen: list<Run>|null, best: list<Run>|null, translation: array{text: string, lang: string}|null, same: bool, note: 'fact'|'marked'|null}
 */
final class ScreenBesideBest
{
    /** Three hours of quick talk are about 200,000 characters; more than this is no call and is not laid side by side. */
    public const MAX_CHARS = 1_000_000;

    /** How far apart (ms) the two may hear one word: a line has no times of its own words, and the clocks may start apart. */
    private const REACH = 4000;

    /** How far (ms) a word may stand from another word it was heard in place of. */
    private const NEAR = 1000;

    /** Most words of the transcript that one word is looked for in. */
    private const WIDEST = 600;

    /** Most rows whose numbers and dates are read as one text. */
    private const TOGETHER = 12;

    /** Written another way, the same word. */
    private const SAME = ['okay' => 'ok', 'alright' => 'allright'];

    /** From a word as it is written to what it is compared by; between two digits a sign is part of the number. */
    private const WRITTEN = [
        ['/(?<=\d)[,٬،](?=\d{3}(?!\d))/u', ''], // 15,000 is 15000, and 1.5 stays 1.5
        ['/(?<=\d)[.,:\/-](?=\d)(*SKIP)(*FAIL)|[\/-]/', ' '], // "follow-up" is two words
        ['/(?<=\d)[.,:\/-](?=\d)(*SKIP)(*FAIL)|[^\p{L}\p{N}\s\'%$€£₹]/u', ''],
        ['/^\'+|\'+$/', ''],
        ['/^won\'t$/', 'will not'],
        ['/^can(?:\'t|not)$/', 'can not'],
        ['/n\'t$/', ' not'],
        ['/\'ll$/', ' will'],
        ['/\'re$/', ' are'],
        ['/\'ve$/', ' have'],
        ['/\'m$/', ' am'],
        ['/\'(?=[sd]$)/', ' '],
        ['/\'/', ''],
        ['/(?<=\d)-(?=\d)/', ' – '], // "10-12" is "10 to 12"
        ['/(?<=\d)(?=[\p{L}%$€£₹])|(?<=[$€£₹])(?=\d)/u', ' '], // "3pm", "25%", "$50"
    ];

    /** What a short form may stand for: "it's" is "it is", "it has" or, in "let's", "us". */
    private const SHORT = ['s' => ['is', 'has', 'us'], 'd' => ['would', 'had', 'did']];

    /** Sounds that are no words, as whole words. */
    private const FILLER = '/^(?:u+h*m+|u+h+|e+r+m*|h+m+|m{2,}|[اآه]{0,3}م{2,}|[اآ]{2,})$/u';

    private const COUNTED = ['amount', 'percent', 'number', 'duration', 'time', 'date', 'code'];

    /**
     * Every line of the screen in the order it was said, and a row of its own for each part of the transcript that never
     * stood there. `note`: `fact` when a number, a date, a day, a name or a "not" differs that the captions had shown as
     * sure; `marked` when the captions had marked the place themselves.
     *
     * @param  array<mixed>  $screen  the records of the lines (docs/MADAD_CONTRACT.md, 4)
     * @param  array<mixed>  $best  the rows of the transcript
     * @return list<Row>|null null when there is too much of it
     */
    public static function rows(array $screen, array $best): ?array
    {
        $lines = self::lines($screen);
        $parts = self::parts($best);
        if (array_sum(array_map(static fn (array $one): int => strlen($one['text']), [...$lines, ...$parts])) > self::MAX_CHARS * 2) {
            return null;
        }
        // A transcript of one channel does not know the sides: then the whole talk is one stream.
        $known = array_diff(array_column($lines, 'side'), array_column($parts, 'side')) === [];
        $rows = [];
        foreach ($known ? ['me', 'them'] : [null] as $side) {
            $of = static fn (array $one): bool => $side === null || $one['side'] === $side;
            array_push($rows, ...self::side(array_values(array_filter($lines, $of)), array_values(array_filter($parts, $of))));
        }
        usort($rows, static fn (array $a, array $b): int => $a['at'] <=> $b['at']);

        return $rows;
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @param  list<array<string, mixed>>  $parts
     * @return list<Row>
     */
    private static function side(array $lines, array $parts): array
    {
        $a = self::stream($lines);
        $b = self::stream($parts);
        [$partner, $other] = self::align($a, $b, $lines);
        self::markKeys($a, $b, $partner);
        $home = self::homes($b, $partner, $other, $a, $lines, $parts);

        /** @var array<int, array{line: int|null, part: int|null, screen: list<int>, best: list<int>}> $rows */
        $rows = [];
        foreach ($lines as $n => $line) {
            $rows[$n] = ['line' => $n, 'part' => null, 'screen' => [], 'best' => []];
        }
        foreach ($a['words'] as $w => $word) {
            $rows[$word['of']]['screen'][] = $w;
        }
        foreach ($b['words'] as $w => $word) {
            $row = $home[$w] ?? count($lines) + $word['of'];
            $rows[$row] ??= ['line' => null, 'part' => $word['of'], 'screen' => [], 'best' => []];
            $rows[$row]['part'] ??= $word['of'];
            $rows[$row]['best'][] = $w;
        }
        $at = static fn (array $row): int => $row['line'] !== null ? $lines[$row['line']]['at'] : $parts[$row['part']]['at'];
        usort($rows, static fn (array $x, array $y): int => $at($x) <=> $at($y));
        $notes = self::facts($rows, $a, $b, $lines, $parts);

        $out = [];
        foreach ($rows as $n => $row) {
            $line = $row['line'] === null ? null : $lines[$row['line']];
            $changed = self::anyChanged($a, $row['screen']) || self::anyChanged($b, $row['best']);
            if ($line !== null && $line['echo'] && $row['best'] === []) {
                continue; // the loudspeaker heard again, not somebody's word
            }
            $part = $row['part'] === null ? null : $parts[$row['part']];
            $out[] = [
                'at' => $at($row),
                'side' => $line['side'] ?? $part['side'] ?? 'them',
                'speaker' => $part['speaker'] ?? null,
                'lang' => $line['lang'] ?? $part['lang'] ?? null,
                'screen' => $line === null ? null : self::runs($a, $row['screen']),
                'best' => $row['best'] === [] ? null : self::runs($b, $row['best']),
                'translation' => $line['translation'] ?? null,
                'same' => ! $changed,
                'note' => $changed ? $notes[$n] ?? null : null,
            ];
        }

        return $out;
    }

    // ------------------------------------------------------------------ reading both forms

    /**
     * @param  array<mixed>  $screen
     * @return list<array<string, mixed>>
     */
    private static function lines(array $screen): array
    {
        $out = [];
        foreach ($screen as $line) {
            $text = is_array($line) ? $line['shown']['text'] ?? null : null;
            if (! is_string($text) || trim($text) === '') {
                continue;
            }
            $text = mb_scrub($text, 'UTF-8');
            $at = (int) ($line['start_ms'] ?? 0);
            $translation = $line['translation']['text'] ?? null;
            $translation = is_string($translation) && trim($translation) !== '' ? mb_scrub($translation, 'UTF-8') : null;
            $out[] = [
                'side' => ($line['side'] ?? null) === 'me' ? 'me' : 'them',
                'at' => $at,
                'to' => max($at, (int) ($line['end_ms'] ?? $at)),
                'text' => $text,
                'lang' => self::language($text, $line['lang'] ?? null),
                'times' => [],
                'translation' => $translation === null ? null : ['text' => $translation, 'lang' => self::language($translation, $line['translation']['lang'] ?? null)],
                'echo' => ($line['echo'] ?? false) === true,
                'marks' => self::marks($text, (array) ($line['facts'] ?? [])),
            ];
        }
        usort($out, static fn (array $x, array $y): int => $x['at'] <=> $y['at']);

        return $out;
    }

    /**
     * @param  array<mixed>  $best
     * @return list<array<string, mixed>>
     */
    private static function parts(array $best): array
    {
        $out = [];
        foreach ($best as $part) {
            $text = is_array($part) ? $part['text'] ?? null : null;
            if (! is_string($text) || trim($text) === '') {
                continue;
            }
            $text = mb_scrub($text, 'UTF-8');
            $at = (int) ($part['start_ms'] ?? 0);
            $out[] = [
                'side' => (int) ($part['channel'] ?? 1) === 2 ? 'them' : 'me',
                'at' => $at,
                'to' => max($at, (int) ($part['end_ms'] ?? $at)),
                'text' => $text,
                'lang' => self::language($text, $part['language'] ?? null),
                'times' => self::times($text, (array) ($part['words'] ?? [])),
                'speaker' => is_string($part['speaker'] ?? null) ? $part['speaker'] : null,
            ];
        }
        usort($out, static fn (array $x, array $y): int => $x['at'] <=> $y['at']);

        return $out;
    }

    /** The word lists a text is read with: what the engine heard, when its letters are of that language. */
    private static function language(string $text, mixed $tag): string
    {
        $main = is_string($tag) ? explode('-', strtolower($tag))[0] : '';
        $main = $main === 'hi' ? 'ur' : $main; // spoken Urdu, as everywhere in the app
        if (preg_match('/(?=\p{L})\p{Arabic}/u', $text) === 1) {
            return $main === 'ar' || $main === 'ur' ? $main : KeyFacts::guessLang($text);
        }

        return $main === 'en' || $main === 'ar' ? 'en' : KeyFacts::guessLang($text); // English words in an Arabic call
    }

    /**
     * The times the engine gave its words, as [last byte, ms]; a word somebody corrected since is passed over.
     *
     * @param  array<mixed>  $words
     * @return list<array{int, int}>
     */
    private static function times(string $text, array $words): array
    {
        $out = [];
        $from = 0;
        foreach ($words as $word) {
            $said = is_array($word) && is_string($word['text'] ?? null) ? trim($word['text']) : '';
            $start = $said === '' ? false : strpos($text, $said, $from);
            if ($start !== false) {
                $from = $start + strlen($said);
                $out[] = [$from, intdiv((int) ($word['start_ms'] ?? 0) + (int) ($word['end_ms'] ?? 0), 2)];
            }
        }

        return $out;
    }

    /**
     * The places of a line the captions had not shown as sure, in bytes, with the kind of what stands there; and its names,
     * which no word list knows: only the record says that a word is one. The record counts in UTF-16 units.
     *
     * @param  array<mixed>  $facts
     * @return list<array{int, int, string, bool}> from, to, kind, shown as sure
     */
    private static function marks(string $text, array $facts): array
    {
        $out = [];
        $wide = null;
        foreach ($facts as $fact) {
            if (! is_array($fact) || ! is_int($fact['in_shown'][0] ?? null) || ! is_int($fact['in_shown'][1] ?? null)) {
                continue;
            }
            $sure = ($fact['state'] ?? null) === 'clear';
            if ($sure && ($fact['kind'] ?? null) !== 'name') {
                continue;
            }
            $wide ??= mb_convert_encoding($text, 'UTF-16LE', 'UTF-8');
            $bytes = static fn (int $units): int => strlen(mb_convert_encoding(substr($wide, 0, 2 * max(0, $units)), 'UTF-8', 'UTF-16LE'));
            $out[] = [$bytes($fact['in_shown'][0]), $bytes($fact['in_shown'][1]), is_string($fact['kind'] ?? null) ? $fact['kind'] : '', $sure];
        }

        return $out;
    }

    // ------------------------------------------------------------------ words and their keys

    /**
     * One side of the talk as words, and as the keys they are compared by. A word may have two keys ("don't": do, not) or
     * none (a dash, "um"): then it is never a difference.
     *
     * @param  list<array<string, mixed>>  $texts
     * @return array{words: list<array{text: string, of: int, from: int, to: int, at: int, roman: bool}>, key: list<string>, ms: list<int>, word: list<int>, changed: array<int, true>, keys: array<int, list<int>>, before: list<int>, after: list<int>}
     */
    private static function stream(array $texts): array
    {
        $words = $key = $ms = $wordOf = $keys = [];
        $now = 0;
        foreach ($texts as $n => $text) {
            preg_match_all('/\S+/u', $text['text'], $found, PREG_OFFSET_CAPTURE);
            $long = max(1, strlen($text['text']));
            $t = 0;
            foreach ($found[0] as [$word, $from]) {
                $to = $from + strlen($word);
                while (isset($text['times'][$t + 1]) && $text['times'][$t][0] < $to) {
                    $t++;
                }
                $at = $text['times'][$t][1] ?? $text['at'] + intdiv(($text['to'] - $text['at']) * ($from + $to), 2 * $long);
                $now = max($now, $at); // two lines may lie over each other; the search below needs one direction
                foreach (self::keys($word, $text['lang']) as $one) {
                    $keys[count($words)][] = count($key);
                    $key[] = $one;
                    $ms[] = $now;
                    $wordOf[] = count($words);
                }
                $words[] = ['text' => $word, 'of' => $n, 'from' => $from, 'to' => $to, 'at' => $now, 'roman' => $text['lang'] === 'ur-Latn'];
            }
        }

        return ['words' => $words, 'key' => $key, 'ms' => $ms, 'word' => $wordOf, 'changed' => [], 'keys' => $keys, 'before' => [], 'after' => []];
    }

    /** @return list<string> */
    private static function keys(string $word, string $lang): array
    {
        static $known = [];
        $name = ($lang === 'ur' ? 'u' : 'a').$word;
        if (isset($known[$name])) {
            return $known[$name];
        }
        $w = strtr(Text::fold($word, $lang === 'ur' ? 'ur' : 'ar'), ['٫' => '.', '–' => '-', '—' => '-', '٪' => '%']);
        foreach (self::WRITTEN as [$pattern, $with]) {
            $w = (string) preg_replace($pattern, $with, $w);
        }
        $out = [];
        foreach (preg_split('/\s+/u', $w, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $one) {
            if (preg_match(self::FILLER, $one) !== 1) {
                $out[] = self::SAME[$one] ?? $one;
            }
        }
        if (count($known) > 20_000) {
            $known = [];
        }

        return $known[$name] = $out;
    }

    // ------------------------------------------------------------------ laying them beside each other

    /**
     * The longest row of equal words both have, near each other in time; between them, the words heard in place of others.
     * Only the words within reach of each other are looked at, so three hours stay quick.
     *
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     * @param  list<array<string, mixed>>  $lines
     * @return array{array<int, int>, array<int, int>} transcript key → screen key: the same word, and another word in its place
     */
    private static function align(array $a, array $b, array $lines): array
    {
        [$keyA, $msA, $keyB, $msB] = [$a['key'], $a['ms'], $b['key'], $b['ms']];
        $m = count($keyB);
        $first = static function (int $ms) use ($msB, $m): int { // the first word of the transcript at or after it
            [$low, $high] = [0, $m];
            while ($low < $high) {
                $middle = ($low + $high) >> 1;
                $msB[$middle] < $ms ? $low = $middle + 1 : $high = $middle;
            }

            return $low;
        };
        $steps = $from = $until = [];
        $last = [0];
        $lastLow = $lastHigh = 0;
        $of = -1;
        $low = $high = $near = $behind = 0;
        foreach ($keyA as $i => $x) {
            $n = $a['words'][$a['word'][$i]]['of'];
            if ($n !== $of) {
                $of = $n;
                $low = $first($lines[$n]['at'] - self::REACH);
                $high = $first(max($lines[$n]['to'], $msA[$i]) + self::REACH + 1);
                $near = $first($lines[$n]['at'] - self::NEAR);
                $behind = $first($lines[$n]['to'] + self::NEAR + 1);
            }
            $l = $low;
            $h = $high;
            if ($h - $l > self::WIDEST) {
                $l = max($l, $first($msA[$i]) - intdiv(self::WIDEST, 2));
                $h = min($h, $l + self::WIDEST);
            }
            $l = max($l, $lastLow);
            $h = max($h, $l, $lastHigh);
            $ms = $msA[$i];
            $end = $last[$lastHigh - $lastLow];
            $step = '';
            $left = $l <= $lastHigh ? $last[$l - $lastLow] : $end;
            $row = [$left];
            $corner = $left;
            for ($j = $l; $j < $h; $j++) { // $corner: without this word on both sides; $up: without it on the screen
                $up = $j < $lastHigh ? $last[$j + 1 - $lastLow] : $end;
                $apart = $ms - $msB[$j];
                $apart = $apart < 0 ? -$apart : $apart;
                if ($x === $keyB[$j]) {
                    $score = $corner + ($apart < 4000 ? 1000 - intdiv($apart, 10) : 600);
                    $way = 'd';
                } elseif ($j >= $near && $j < $behind) {
                    $score = $corner + ($apart < 1000 ? 110 - intdiv($apart, 10) : 10) + ($x[0] === $keyB[$j][0] && ($x[1] ?? '') === ($keyB[$j][1] ?? '') ? 40 : 0);
                    $way = 's';
                } else {
                    $score = -1;
                    $way = '';
                }
                if ($score < $up || $score < $left) {
                    [$score, $way] = $up >= $left ? [$up, 'u'] : [$left, 'l'];
                }
                $row[] = $left = $score;
                $step .= $way;
                $corner = $up;
            }
            $steps[] = $step;
            $from[] = $l;
            $until[] = $h;
            [$last, $lastLow, $lastHigh] = [$row, $l, $h];
        }

        $partner = $other = [];
        $j = $m;
        for ($i = count($keyA) - 1; $i >= 0;) {
            $j = min($j, $until[$i]);
            $way = $j > $from[$i] ? $steps[$i][$j - $from[$i] - 1] : 'u';
            if ($way === 'd') {
                $partner[--$j] = $i--;
            } elseif ($way === 's') {
                $other[--$j] = $i--;
            } elseif ($way === 'l') {
                $j--;
            } else {
                $i--;
            }
        }

        return [$partner, $other];
    }

    /**
     * Which keys differ: those without an equal partner, less the ones that only are written another way or said twice.
     *
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     * @param  array<int, int>  $partner
     */
    private static function markKeys(array &$a, array &$b, array $partner): void
    {
        $same = array_flip($partner);
        $gaps = [];
        foreach ([[&$a, $same, 0], [&$b, $partner, 1]] as [&$one, $has, $which]) {
            $equal = 0; // equal words before this one: two places between the same equal words are one place
            foreach (array_keys($one['key']) as $k) {
                $one['before'][$k] = $equal;
                if (isset($has[$k])) {
                    $equal++;
                } else {
                    $one['changed'][$k] = true;
                    $gaps[$equal][$which][] = $k;
                }
                $one['after'][$k] = $equal;
            }
            unset($one);
        }
        foreach ($gaps as $gap) {
            [$x, $y] = [$gap[0] ?? [], $gap[1] ?? []];
            $roman = ($x !== [] && $a['words'][$a['word'][$x[0]]]['roman']) || ($y !== [] && $b['words'][$b['word'][$y[0]]]['roman']);
            if (self::written(array_map(static fn (int $k): string => $a['key'][$k], $x), array_map(static fn (int $k): string => $b['key'][$k], $y), $roman)) {
                $a['changed'] = array_diff_key($a['changed'], array_flip($x));
                $b['changed'] = array_diff_key($b['changed'], array_flip($y));
            }
        }
        foreach ([&$a, &$b] as &$one) {
            foreach ([-1, 1] as $beside) { // from the word that has its partner on, to both sides
                foreach ($beside < 0 ? array_keys($one['changed']) : array_reverse(array_keys($one['changed'])) as $k) {
                    $key = $one['key'][$k];
                    if ($key === ($one['key'][$k + $beside] ?? null) && ! isset($one['changed'][$k + $beside]) && ! self::isNumber($key)) {
                        unset($one['changed'][$k]);
                    }
                }
            }
            unset($one);
        }
    }

    /**
     * Whether two rows of keys are the same words written another way: "every one", "it's" and "it is", "theek" and "thik".
     *
     * @param  list<string>  $x
     * @param  list<string>  $y
     */
    private static function written(array $x, array $y, bool $roman): bool
    {
        [$one, $two] = [implode('', $x), implode('', $y)];
        if ($one === $two || $one.$two === '–') {
            return true;
        }
        if (count($x) === 1 && count($y) === 1) {
            [$p, $q] = [$x[0], $y[0]];
            if (in_array($q, self::SHORT[$p] ?? [], true) || in_array($p, self::SHORT[$q] ?? [], true)) {
                return true;
            }
            if ($p === '–' || $q === '–') {
                $word = $p === '–' ? $q : $p;

                return Book::for('ar')->has('range', $word) || Book::for('ur')->has('range', $word);
            }
        }

        return $roman && ErrorRates::foldRoman($one) === ErrorRates::foldRoman($two); // Urdu in Latin letters has no fixed spelling
    }

    /** Said twice, a word is a slip; a number is not: "4 4 7" is another code than "4 7". */
    private static function isNumber(string $key): bool
    {
        static $known = [];

        return $known[$key] ??= preg_match('/\d/', $key) === 1 || self::small($key) !== null;
    }

    /** The value of a number word that stands alone ("two people"), which is no key fact by itself: with a sign behind it, it is one. */
    private static function small(string $words, ?string $lang = null): int|float|string|null
    {
        $facts = KeyFacts::read($words.' %', $lang);

        return count($facts) === 1 && $facts[0]->kind === 'percent' && $facts[0]->start === 0 ? $facts[0]->value : null;
    }

    /**
     * The line of the screen each word of the transcript belongs to; none for a part of which nothing stood there.
     *
     * @param  array<string, mixed>  $b
     * @param  array<int, int>  $partner
     * @param  array<int, int>  $other
     * @param  array<string, mixed>  $a
     * @param  list<array<string, mixed>>  $lines
     * @param  list<array<string, mixed>>  $parts
     * @return array<int, int> word → line
     */
    private static function homes(array $b, array $partner, array $other, array $a, array $lines, array $parts): array
    {
        $home = [];
        foreach ($b['key'] as $j => $key) {
            $i = $partner[$j] ?? $other[$j] ?? null;
            if ($i !== null) {
                $home[$b['word'][$j]] ??= $a['words'][$a['word'][$i]]['of'];
            }
        }
        $words = array_fill(0, count($parts), []);
        foreach ($b['words'] as $w => $word) {
            $words[$word['of']][] = $w;
        }
        foreach ($words as $part) {
            $left = null;
            $waiting = [];
            foreach ([...$part, null] as $w) {
                $right = $w === null ? null : $home[$w] ?? null;
                if ($w !== null && $right === null) {
                    $waiting[] = $w;

                    continue;
                }
                foreach ($waiting as $one) {
                    if ($left === null && $right === null) {
                        continue;
                    }
                    $middle = $left === null || $right === null ? 0 : intdiv($lines[$left]['to'] + $lines[$right]['at'], 2);
                    $home[$one] = $left === null || ($right !== null && $b['words'][$one]['at'] >= $middle) ? $right : $left;
                }
                $waiting = [];
                $left = $right;
            }
        }

        return $home;
    }

    // ------------------------------------------------------------------ what matters most

    /**
     * Reads the key facts of the rows that differ, takes the marks off a value both have, and says for each row whether a fact
     * differs. Rows that follow each other are read as one text: a price may be cut in two.
     *
     * @param  list<array{line: int|null, part: int|null, screen: list<int>, best: list<int>}>  $rows
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     * @param  list<array<string, mixed>>  $lines
     * @param  list<array<string, mixed>>  $parts
     * @return array<int, 'fact'|'marked'>
     */
    private static function facts(array $rows, array &$a, array &$b, array $lines, array $parts): array
    {
        $notes = [];
        $run = [];
        $lang = static fn (array $row): string => $row['line'] !== null ? $lines[$row['line']]['lang'] : $parts[$row['part']]['lang'];
        foreach ([...$rows, null] as $n => $row) {
            $changed = $row !== null && (self::anyChanged($a, $row['screen']) || self::anyChanged($b, $row['best']));
            if ($run !== [] && (! $changed || count($run) === self::TOGETHER || $lang($row) !== $lang($rows[$run[0]]))) {
                $notes += self::factsOf($run, $rows, $a, $b, $lines, $parts);
                $run = [];
            }
            if ($changed) {
                $run[] = $n;
            }
        }

        return $notes;
    }

    /**
     * @param  list<int>  $run
     * @param  list<array{line: int|null, part: int|null, screen: list<int>, best: list<int>}>  $rows
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     * @param  list<array<string, mixed>>  $lines
     * @param  list<array<string, mixed>>  $parts
     * @return array<int, 'fact'|'marked'>
     */
    private static function factsOf(array $run, array $rows, array &$a, array &$b, array $lines, array $parts): array
    {
        $langs = [];
        $words = [[], []];
        foreach ($run as $n) {
            $langs[0] ??= $rows[$n]['line'] === null ? null : $lines[$rows[$n]['line']]['lang'];
            $langs[1] ??= $rows[$n]['part'] === null ? null : $parts[$rows[$n]['part']]['lang'];
            array_push($words[0], ...$rows[$n]['screen']);
            array_push($words[1], ...$rows[$n]['best']);
        }
        $screen = self::read($a, $words[0], $langs[0] ?? $langs[1] ?? 'en');
        $best = self::read($b, $words[1], $langs[1] ?? $langs[0] ?? 'en');
        foreach ([false, true] as $second) { // first those of which every word is equal
            foreach ($screen as $x => $f) {
                foreach ($best as $y => $g) {
                    if (! $f['open'] || ! $best[$y]['open'] || $f['from'] > $g['to'] || $g['from'] > $f['to'] || ($f['changed'] !== [] || $g['changed'] !== []) !== $second
                        || ! KeyFacts::same($f['fact'], $g['fact'])) {
                        continue;
                    }
                    // "50" and "50 riyals" are one value, but a word is missing: its mark stays.
                    if (($f['changed'] !== [] && $g['changed'] !== []) || [$f['fact']->kind, $f['fact']->unit] === [$g['fact']->kind, $g['fact']->unit]) {
                        self::clear($a, $f['words']);
                        self::clear($b, $g['words']);
                    }
                    $screen[$x]['open'] = $f['open'] = $best[$y]['open'] = false;
                }
            }
        }
        self::smallNumbers($screen, $a, $b, $words[1], $langs[1] ?? 'en');
        self::smallNumbers($best, $b, $a, $words[0], $langs[0] ?? 'en');

        $notes = [];
        $say = static function (int $row, bool $marked) use (&$notes): void {
            $notes[$row] = $marked && ($notes[$row] ?? 'marked') === 'marked' ? 'marked' : 'fact';
        };
        foreach ($run as $n) {
            $marks = $rows[$n]['line'] === null ? [] : $lines[$rows[$n]['line']]['marks'];
            $mine = array_flip($rows[$n]['screen']);
            $theirs = array_flip($rows[$n]['best']);
            $under = static fn (int $w, bool $sure = false): bool => array_any($marks, static fn (array $mark): bool => $mark[3] === $sure && $mark[0] < $a['words'][$w]['to'] && $a['words'][$w]['from'] < $mark[1]);
            foreach ($marks === [] ? [] : $rows[$n]['screen'] as $w) {
                if (self::anyChanged($a, [$w]) && ($under($w) || $under($w, true))) {
                    $say($n, $under($w));
                }
            }
            foreach ($screen as $f) {
                if ($f['open'] && ! $f['fact']->soft && isset($mine[$f['changed'][0] ?? -1])) {
                    $say($n, array_any($f['words'], static fn (int $w): bool => $under($w)));
                }
            }
            foreach ($best as $g) {
                if ($g['open'] && ! $g['fact']->soft && isset($theirs[$g['changed'][0] ?? -1])) {
                    $say($n, array_any($marks, static fn (array $mark): bool => ! $mark[3] && self::group($mark[2]) === self::group($g['fact']->kind)));
                }
            }
        }

        return $notes;
    }

    /**
     * The key facts of these words, each with the words it stands in, those of them that differ, and its place between the equal words.
     *
     * @param  array<string, mixed>  $one
     * @param  list<int>  $words
     * @return list<array{fact: Fact, words: list<int>, changed: list<int>, from: int, to: int, open: bool}>
     */
    private static function read(array $one, array $words, string $lang): array
    {
        $texts = $places = $out = [];
        $at = 0;
        foreach ($words as $w) {
            $texts[] = $one['words'][$w]['text'];
            $places[$w] = [$at, $at += mb_strlen($one['words'][$w]['text'], 'UTF-8')];
            $at++; // the space
        }
        foreach ($texts === [] ? [] : KeyFacts::read(implode(' ', $texts), $lang) as $fact) {
            $in = array_keys(array_filter($places, static fn (array $place): bool => $place[0] < $fact->end && $fact->start < $place[1]));
            $keys = self::keysOf($one, $in);
            if ($keys !== []) {
                $changed = array_values(array_filter($in, static fn (int $w): bool => self::anyChanged($one, [$w])));
                $out[] = ['fact' => $fact, 'words' => $in, 'changed' => $changed, 'from' => $one['before'][min($keys)], 'to' => $one['after'][max($keys)], 'open' => true];
            }
        }

        return $out;
    }

    /**
     * "2 people" and "two people": the reader leaves a small number word alone, so here the word in the same place is asked.
     *
     * @param  list<array{fact: Fact, words: list<int>, changed: list<int>, from: int, to: int, open: bool}>  $facts
     * @param  array<string, mixed>  $one
     * @param  array<string, mixed>  $two
     * @param  list<int>  $there  the words of $two to look in
     */
    private static function smallNumbers(array &$facts, array &$one, array &$two, array $there, string $lang): void
    {
        foreach ($facts as $n => $f) {
            if (! $f['open'] || $f['changed'] === [] || $f['fact']->kind !== 'number') {
                continue;
            }
            $words = array_filter($there, static fn (int $w): bool => array_any(self::keysOf($two, [$w]),
                static fn (int $k): bool => isset($two['changed'][$k]) && $two['before'][$k] >= $f['from'] && $two['before'][$k] <= $f['to']));
            $said = trim((string) preg_replace('/\p{P}+/u', ' ', implode(' ', array_map(static fn (int $w): string => $two['words'][$w]['text'], $words))));
            if (preg_match('/^\D+$/u', $said) === 1 && Text::same(self::small($said, $lang), $f['fact']->value)) {
                self::clear($one, $f['words']);
                self::clear($two, $words);
                $facts[$n]['open'] = false;
            }
        }
    }

    private static function group(string $kind): string
    {
        return in_array($kind, self::COUNTED, true) ? 'counted' : $kind;
    }

    // ------------------------------------------------------------------ small things

    /**
     * @param  array<string, mixed>  $one
     * @param  list<int>  $words
     * @return list<int>
     */
    private static function keysOf(array $one, array $words): array
    {
        $out = [];
        foreach ($words as $w) {
            array_push($out, ...$one['keys'][$w] ?? []);
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $one
     * @param  list<int>  $words
     */
    private static function anyChanged(array $one, array $words): bool
    {
        return array_any(self::keysOf($one, $words), static fn (int $k): bool => isset($one['changed'][$k]));
    }

    /**
     * @param  array<string, mixed>  $one
     * @param  list<int>  $words
     */
    private static function clear(array &$one, array $words): void
    {
        foreach (self::keysOf($one, $words) as $k) {
            unset($one['changed'][$k]);
        }
    }

    /**
     * The words as they are painted: those that stand together in one piece, so "fifteen thousand" is one mark.
     *
     * @param  array<string, mixed>  $one
     * @param  list<int>  $words
     * @return list<Run>
     */
    private static function runs(array $one, array $words): array
    {
        $marks = [];
        foreach ($words as $n => $w) {
            $keys = self::keysOf($one, [$w]);
            // A dash between two marked words belongs to the mark; at its edge it does not.
            $marks[$n] = $keys === [] ? null : self::anyChanged($one, [$w]);
        }
        $out = [];
        foreach ($words as $n => $w) {
            $marked = $marks[$n] ?? (($marks[$n - 1] ?? false) && ($marks[$n + 1] ?? false));
            $end = count($out) - 1;
            if ($end >= 0 && $out[$end][1] === $marked) {
                $out[$end][0] .= ' '.$one['words'][$w]['text'];
            } else {
                $out[] = [$one['words'][$w]['text'], $marked];
            }
        }

        return $out;
    }
}
