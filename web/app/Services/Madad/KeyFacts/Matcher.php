<?php

namespace App\Services\Madad\KeyFacts;

/**
 * Lines up two rows of words or letters, exactly as Python's difflib.SequenceMatcher without its junk rules, the one the
 * reference uses: the longest equal run first, of the longest the one that starts first.
 */
final class Matcher
{
    /** @var array<string, list<int>> where each word of the second row stands */
    private array $places = [];

    /**
     * @param  list<string>  $a
     * @param  list<string>  $b
     */
    public function __construct(private readonly array $a, private readonly array $b)
    {
        foreach ($b as $j => $word) {
            $this->places[$word][] = $j;
        }
    }

    /** How much of the two rows is the same, 0 to 1. */
    public function ratio(): float
    {
        $length = count($this->a) + count($this->b);

        return $length === 0 ? 1.0 : 2 * array_sum(array_column($this->blocks(), 2)) / $length;
    }

    /**
     * The two rows cut into runs that are equal and runs that are not: [equal, from and to in a, from and to in b].
     *
     * @return list<array{0: bool, 1: int, 2: int, 3: int, 4: int}>
     */
    public function runs(): array
    {
        $out = [];
        $i = $j = 0;
        foreach ([...$this->blocks(), [count($this->a), count($this->b), 0]] as [$x, $y, $size]) {
            if ($i < $x || $j < $y) {
                $out[] = [false, $i, $x, $j, $y];
            }
            if ($size > 0) {
                $out[] = [true, $x, $x + $size, $y, $y + $size];
            }
            [$i, $j] = [$x + $size, $y + $size];
        }

        return $out;
    }

    /** @return list<array{0: int, 1: int, 2: int}> the equal runs in order: where in a, where in b, how long */
    private function blocks(): array
    {
        $found = [];
        $open = [[0, count($this->a), 0, count($this->b)]];
        while ($open !== []) {
            [$fromA, $toA, $fromB, $toB] = array_pop($open);
            [$i, $j, $size] = $this->longest($fromA, $toA, $fromB, $toB);
            if ($size === 0) {
                continue;
            }
            $found[] = [$i, $j, $size];
            if ($fromA < $i && $fromB < $j) {
                $open[] = [$fromA, $i, $fromB, $j];
            }
            if ($i + $size < $toA && $j + $size < $toB) {
                $open[] = [$i + $size, $toA, $j + $size, $toB];
            }
        }
        sort($found);
        $out = [];
        foreach ($found as [$i, $j, $size]) {
            $last = array_key_last($out);
            if ($last !== null && $out[$last][0] + $out[$last][2] === $i && $out[$last][1] + $out[$last][2] === $j) {
                $out[$last][2] += $size; // two runs side by side are one
            } else {
                $out[] = [$i, $j, $size];
            }
        }

        return $out;
    }

    /** @return array{0: int, 1: int, 2: int} */
    private function longest(int $fromA, int $toA, int $fromB, int $toB): array
    {
        $best = [$fromA, $fromB, 0];
        $ending = []; // how long the equal run is that ends at each word of b
        for ($i = $fromA; $i < $toA; $i++) {
            $now = [];
            foreach ($this->places[$this->a[$i]] ?? [] as $j) {
                if ($j < $fromB) {
                    continue;
                }
                if ($j >= $toB) {
                    break;
                }
                $size = $now[$j] = ($ending[$j - 1] ?? 0) + 1;
                if ($size > $best[2]) {
                    $best = [$i + 1 - $size, $j + 1 - $size, $size];
                }
            }
            $ending = $now;
        }

        return $best;
    }
}
