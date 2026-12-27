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
    /** What a reader writes in the place of what it cannot read for certain (PageWords). */
    public const UNREAD = '[?]';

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

    /** @var array<int, array<int, array<string, true>>> by line and by part of the second reading: how it stands there */
    private array $found = [];

    /** @var array<int, true> the lines that one part has and another part, which shows them too, has not the same */
    private array $spoken = [];

    /** @param  list<string|null>|null  $again  a text for each part of the page; null: nobody could read it a second time */
    public function __construct(string $text, ?array $again)
    {
        $this->written = explode("\n", $text);
        $this->lines = array_map(self::letters(...), $this->written);
        foreach ($this->lines as $at => $line) {
            if ($line !== '') {
                $this->alike[implode("\t", self::cells($this->written[$at]))][] = $at;
            }
        }
        foreach (array_values($again ?? []) as $part => $said) {
            $this->look($part, array_values(array_filter(explode("\n", $said ?? ''), static fn (string $line): bool => self::letters($line) !== '')));
        }
    }

    /**
     * Whether line [$number], counted from 1, is in doubt. One without a letter or a number says nothing.
     *
     * @param  int|null  $head  the line with the heads of its columns: a number stands under the same one in both readings, or it is in doubt
     */
    public function differ(int $number, ?int $head = null): bool
    {
        $at = $number - 1;
        if (($this->lines[$at] ?? '') === '') {
            return false;
        }
        if (isset($this->spoken[$at]) || str_contains($this->written[$at], self::UNREAD)) {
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
     * Where the lines of the first reading stand in one part of the second one, and which of them it has in another way. Lines that say
     * the same are looked for once: a page can be full of them.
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
        foreach ($this->alike as $key => $of) {
            $cells = explode("\t", (string) $key);
            $how = [];
            if (count($cells) > 1) {
                foreach ([self::TURNED => array_reverse($cells), self::SAME => $cells] as $side => $order) {
                    foreach ($rows[implode("\t", $order)] ?? [] as $n) {
                        $how[$side] = true;
                        $known[$n][$key] = $n;
                    }
                }
            }
            // With an empty cell only its tabs say in which column a number stands.
            foreach (count($cells) > 1 && in_array('', $cells, true) ? [] : self::places($this->lines[$of[0]], $letters) as [$from, $to]) {
                $how[self::SAME] = true;
                for ($n = $from; $n < $to; $n++) {
                    $known[$n][$key] ??= $from;
                }
            }
            foreach ($how === [] ? [] : $of as $at) {
                $this->found[$at][$part] = $how;
            }
        }
        $this->compare($known);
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
     * What this part says that the first reading does not have stands for the lines between those that both have. The other half may agree
     * with the first reading there: two of three is no proof. A line that stands here behind one that the first reading has after it is no
     * agreement either: "Website, 500, Logo, 700" and "Website, 700, Logo, 500" have the same lines. All between the two places wait.
     *
     * @param  array<int, array<array-key, int>>  $known  for each line of this part the lines of the first reading that it is (`alike`), and with
     *                                                    which line of this part they begin
     */
    private function compare(array $known): void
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
            // The rest of a line that this reading has broken is where its beginning is.
            $keys = array_keys(array_filter($keys, static fn (int $from): bool => $from === $n));
            if ($keys === []) {
                continue;
            }
            $here = min(array_map(fn (int|string $key): int => $this->next($this->alike[$key], $place, $last), $keys));
            if ($here < $last) {
                $this->doubt($lines, $here, $last + 1);
            } elseif ($others > 0) {
                $this->doubt($lines, $last < 0 ? $here - $others : $last + 1, $here);
            }
            [$last, $others] = [$here, 0];
        }
        if ($others > 0 && $last >= 0) {
            $this->doubt($lines, $last + 1, $last + 1 + $others);
        }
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
     * What a line says: its letters and digits in one form, with the signs that change a number. The comma between thousands is
     * none of them; a point is, and a minus, and so is what stands between two numbers.
     */
    private static function letters(string $line): string
    {
        $signs = self::POINT.self::MINUS;

        return (string) preg_replace(
            ['/(?<=\d)[,٬](?=\d{3}(?!\d))/u', '/(?<=\d)[.,٫](?=\d)/u', '/(?<![\p{L}\p{N}])[-−–](?=\p{Sc}?\d)/u', '/(?<=\d)[^\p{L}\p{M}\d%\p{Sc}'.$signs.']+(?=\d)/u', '/[^\p{L}\d%\p{Sc}'.$signs.self::APART.']+/u'],
            ['', self::POINT, self::MINUS, self::APART, ''],
            strtr(Text::fold($line), ['٪' => '%']),
        );
    }
}
