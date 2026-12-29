<?php

declare(strict_types=1);

namespace App\Services\Madad\Reading;

use App\Services\Madad\KeyFacts\Text;

/**
 * The words of one page as they were read twice, each time from another picture of it. Where both say the same of a line, it was
 * read right as far as anybody can tell. A line that they do not have the same, letter by letter, or that one of them could not
 * read whole, is in doubt: what it says waits for the person, whatever it is.
 */
final class TwoReadings
{
    /** The only signs that say nothing. Every other one counts: a tick, a cross, an empty box, or what stands in the place of a word. */
    private const SILENT = '\p{Z}\p{Cf}\t\r.,:;!\'"«»“”‘’،؛|\/\\\\\-–—−';

    /** Signs that a line cannot hold: a point inside a number, two numbers beside each other, and a minus. */
    private const POINT = "\x01";

    private const APART = "\x02";

    private const MINUS = "\x03";

    /** How a row stands in the second reading: its cells in the same order, or all of them from the other side. */
    private const SAME = 'same';

    private const TURNED = 'turned';

    /** @var list<string> the lines of the first reading, without what says nothing */
    private readonly array $lines;

    /** @var list<string> its lines as they were written */
    private readonly array $written;

    /** @var array<array-key, non-empty-list<int>> the lines that say the same, by their cells */
    private array $alike = [];

    /** @var array<int, string> by line: its cells, as `alike` has them */
    private array $keys = [];

    /** @var array<int, array<int, array<string, true>>> by line and by part of the second reading: how it stands in that very place there */
    private array $found = [];

    /** @var array<int, true> the lines that one part has and another part, which shows them too, has not the same */
    private array $spoken = [];

    /** The most lines that are looked at to tell which one of some equal lines a part begins with. */
    private const AHEAD = 12;

    /** @param  list<string|null>|null  $again  a text for each part of the page; null: nobody could read it a second time */
    public function __construct(string $text, ?array $again)
    {
        $this->written = explode("\n", $text);
        $this->lines = array_map(self::letters(...), $this->written);
        foreach ($this->lines as $at => $line) {
            if ($line !== '') {
                $this->keys[$at] = implode("\t", self::cells($this->written[$at]));
                $this->alike[$this->keys[$at]][] = $at;
            }
        }
        if ($again === null || array_any([$text, ...$again], static fn (?string $said): bool => $said === null || self::hasGap($said))) {
            return; // What one of the two could not read can be another name or a "not", so nothing of the page was read twice.
        }
        foreach ($again as $part => $said) {
            $this->look($part, array_values(array_filter(explode("\n", (string) $said), static fn (string $line): bool => self::letters($line) !== '')));
        }
    }

    /**
     * Whether a word or a number of it could not be read. The reader is told to write [?] there, and can write that in another way: a question mark
     * that follows no word and has something behind it, or a cell of its own, asks nothing. "Who pays ?" does. Two of them are always a gap: "Al??us".
     */
    public static function hasGap(string $text): bool
    {
        $mark = '[?؟？]';
        $free = '(?<![\p{L}\p{M}\p{N}%"\'”’»)?؟？])';

        return preg_match("/{$free}{$mark}(?= *[^\\s])|{$mark}{2,}|^ *{$mark}+ *(?=\t|$)|\t *{$mark}+ *(?=\t|$)|\\[\\h*[.…_*-][\\h.…_*-]*\\]|\x{FFFD}/mu", (string) preg_replace('/\p{Cf}+/u', '', $text)) === 1;
    }

    /**
     * Whether line [$number], counted from 1, is in doubt. One without a letter or a number says nothing.
     *
     * "500 SAR" in a line of its own is the price of what stands over it, so it is in doubt when that line is. A row of a table has its name
     * in itself, when none of its cells is empty.
     *
     * @param  int|null  $head  the line with the heads of its columns: a number stands under the same one in both readings, or it is in doubt
     */
    public function differ(int $number, ?int $head = null): bool
    {
        $at = $number - 1;
        if (($this->lines[$at] ?? '') === '') {
            return false;
        }
        $cells = self::cells($this->written[$at]);
        for ($over = $at - 1; $over >= 0 && $this->lines[$over] === ''; $over--);

        return $this->isOther($at, $head) || ($over >= 0 && (count($cells) === 1 || in_array('', $cells, true)) && $this->isOther($over, null));
    }

    /** Whether the second reading has this line in another way, in another place, or not at all. */
    private function isOther(int $at, ?int $head): bool
    {
        if (isset($this->spoken[$at])) {
            return true;
        }
        $isOneNumber = $head === null && count(array_filter(self::cells($this->written[$at]), static fn (string $cell): bool => preg_match('/\d/', $cell) === 1)) < 2;
        foreach ($this->found[$at] ?? [] as $part => $how) {
            // Without heads the side from which a row is read says nothing about one number, and all about two.
            $heads = $head === null ? [self::SAME => true, ...($isOneNumber ? [self::TURNED => true] : [])]
                : $this->found[$head - 1][$part] ?? array_merge(...array_values($this->found[$head - 1] ?? []));
            if (array_intersect_key($how, $heads) !== []) {
                return false;
            }
        }

        return true;
    }

    /**
     * What each line of one part of the second reading is in the first one. Lines that say the same are looked for once: a page can be
     * full of them.
     *
     * @param  list<string>  $said  the lines of this part with something in them
     */
    private function look(int $part, array $said): void
    {
        $letters = array_map(self::letters(...), $said);
        $rows = [];
        foreach ($said as $n => $line) {
            $rows[implode("\t", self::cells($line))][] = $n;
        }
        $known = array_fill_keys(array_keys($said), []);
        $isRest = [];
        foreach ($this->alike as $key => $of) {
            $cells = explode("\t", (string) $key);
            if (count($cells) > 1) {
                foreach ([self::TURNED => array_reverse($cells), self::SAME => $cells] as $side => $order) {
                    foreach ($rows[implode("\t", $order)] ?? [] as $n) {
                        $known[$n][$key][$side] = true;
                    }
                }
            }
            // With an empty cell only its tabs say in which column a number stands.
            foreach (count($cells) > 1 && in_array('', $cells, true) ? [] : self::places($this->lines[$of[0]], $letters) as [$from, $to]) {
                $known[$from][$key][self::SAME] = true;
                // The rest of a line that this reading has broken is where its beginning is.
                for ($n = $from + 1; $n < $to; $n++) {
                    $isRest[$n] = true;
                }
            }
        }
        $this->compare($part, array_values(array_filter($known, static fn (array $keys, int $n): bool => $keys !== [] || ! isset($isRest[$n]), ARRAY_FILTER_USE_BOTH)));
    }

    /**
     * The places where some lines that follow each other say this together: a sentence can be broken in one of the two only.
     *
     * @param  list<string>  $lines
     * @return list<array{0: int, 1: int}> from, and up to
     */
    private static function places(string $line, array $lines): array
    {
        $places = [];
        foreach ($lines as $from => $first) {
            if (! str_starts_with($line, $first)) {
                continue;
            }
            $said = '';
            for ($at = $from; isset($lines[$at]) && strlen($said) < strlen($line); $at++) {
                $said .= ($said !== '' && ctype_digit(substr($said, -1)) && ctype_digit($lines[$at][0]) ? self::APART : '').$lines[$at];
            }
            if ($said === $line) {
                $places[] = [$from, $at];
            }
        }

        return $places;
    }

    /**
     * Goes through both readings side by side. A line is read twice only in its own place: "Website, 500, Logo, 700" and "Website, 700,
     * Logo, 500" have the same lines. What this part has in another way stands for as many lines between those that both have. Is one
     * missing, one too many or in another place, all from the last line that both have to the next one wait, with these two: nobody can
     * tell what belongs to what. The other half may agree with the first reading there: two of three is no proof.
     *
     * @param  list<array<array-key, array<string, true>>>  $known  for each line of this part the lines of the first reading that it is (`alike`), and how
     */
    private function compare(int $part, array $known): void
    {
        $lines = array_keys(array_filter($this->lines, static fn (string $line): bool => $line !== ''));
        $place = array_flip($lines);
        $last = -1;
        $others = 0;
        foreach ($known as $n => $keys) {
            if ($keys === []) {
                $others++;

                continue;
            }
            $of = array_map(fn (int|string $key): int => $last < 0 ? $this->first($key, $lines, $place, $known, $n) : $this->next($this->alike[$key], $place, $last), array_combine(array_keys($keys), array_keys($keys)));
            $here = min($of);
            if ($last < 0) {
                // More lines over it than the first reading has: one too many at the top of the page.
                $this->doubt($lines, $here - $others, $others > $here ? $here + 1 : $here);
            } elseif ($here - $last - 1 === $others) {
                $this->doubt($lines, $last + 1, $here);
            } else {
                $this->doubt($lines, min($last, $here), max($last + 1, $here) + 1);
            }
            $this->found[$lines[$here]][$part] = $keys[array_search($here, $of, true)];
            [$last, $others] = [$here, 0];
        }
        if ($others > 0 && $last < 0) {
            // Not one line of this part is known: nobody can tell where on the page it stands.
            $this->doubt($lines, 0, count($lines));
        } elseif ($others > 0) {
            $this->doubt($lines, $last + $others < count($lines) ? $last + 1 : $last, $last + 1 + $others);
        }
    }

    /**
     * With which one of some equal lines this part begins: with the one whose next lines are the next ones here too.
     *
     * @param  list<int>  $lines
     * @param  array<int, int>  $place
     * @param  list<array<array-key, array<string, true>>>  $known
     */
    private function first(int|string $key, array $lines, array $place, array $known, int $n): int
    {
        [$best, $most] = [$place[$this->alike[$key][0]], -1];
        foreach (count($this->alike[$key]) > 1 ? $this->alike[$key] : [] as $at) {
            for ($same = 0; $same < self::AHEAD && isset($known[$n + $same + 1], $lines[$place[$at] + $same + 1]); $same++) {
                if (! isset($known[$n + $same + 1][$this->keys[$lines[$place[$at] + $same + 1]]])) {
                    break;
                }
            }
            if ($same > $most) {
                [$best, $most] = [$place[$at], $same];
            }
        }

        return $best;
    }

    /**
     * The first of these lines behind [$last], or the last one of them.
     *
     * @param  non-empty-list<int>  $of
     * @param  array<int, int>  $place
     */
    private function next(array $of, array $place, int $last): int
    {
        [$low, $high] = [0, count($of) - 1];
        while ($low < $high) {
            $middle = intdiv($low + $high, 2);
            $place[$of[$middle]] > $last ? $high = $middle : $low = $middle + 1;
        }

        return $place[$of[$low]];
    }

    /** @param  list<int>  $lines */
    private function doubt(array $lines, int $from, int $to): void
    {
        for ($n = max(0, $from); $n < min($to, count($lines)); $n++) {
            $this->spoken[$lines[$n]] = true;
        }
    }

    /** @return list<string> what each cell of a row says, also an empty one: it holds the place of its column */
    private static function cells(string $line): array
    {
        return array_map(self::letters(...), explode("\t", trim($line, " \n\r\0\x0B")));
    }

    /**
     * What a line says: its letters and digits in one form, with every sign that can say something. The comma between thousands and a bullet are
     * none of them; a point in a number is, and a minus, and so is what stands between two numbers. Dots or a line to write on can be of any length.
     */
    private static function letters(string $line): string
    {
        return (string) preg_replace(
            ['/\.{2,}/u', '/([_=~*#])\1+/u', '/^[\p{Z}\p{Cf}\t]*[•·*]/u', '/(?<=\d)[,٬](?=\d{3}(?!\d))/u', '/(?<=\d)[.,٫](?=\d)/u', '/(?<![\p{L}\p{N}])[-−–](?=\p{Sc}?\d)/u', '/(?<=\d)['.self::SILENT.']+(?=\d)/u', '/['.self::SILENT.'\p{M}]+/u'],
            ['_', '$1', '', '', self::POINT, self::MINUS, self::APART, ''],
            strtr(Text::fold($line), ['٪' => '%']),
        );
    }
}
