<?php

namespace App\Services\Madad\KeyFacts;

use Closure;

/** Two rows of facts side by side: the longest row of equal ones, and what is left between them. */
final class Pairs
{
    /** @var list<array{0: int, 1: int}> places of the equal facts */
    public readonly array $same;

    /** @var list<array{0: int|null, 1: int|null}> places of the others, paired where they belong together */
    public readonly array $left;

    /**
     * @param  list<Fact>  $a
     * @param  list<Fact>  $b
     * @param  Closure(int, int): bool  $touch  the two stand at the same place
     */
    public function __construct(private readonly array $a, private readonly array $b, private readonly Closure $touch)
    {
        [$n, $m] = [count($a), count($b)];
        $worth = [];
        $best = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));
        for ($i = $n - 1; $i >= 0; $i--) {
            for ($j = $m - 1; $j >= 0; $j--) {
                $best[$i][$j] = max($best[$i + 1][$j], $best[$i][$j + 1]);
                if (KeyFacts::same($a[$i], $b[$j])) {
                    $strong = ($a[$i]->weak ? 0 : 1) + ($b[$j]->weak ? 0 : 1);
                    $worth[$i][$j] = [10, 1000, 2000][$strong] + ($touch($i, $j) ? 1 : 0);
                    $best[$i][$j] = max($best[$i][$j], $best[$i + 1][$j + 1] + $worth[$i][$j]);
                }
            }
        }
        $same = [];
        $left = [];
        $i = $j = $fromA = $fromB = 0;
        while ($i < $n || $j < $m) {
            if (isset($worth[$i][$j]) && $best[$i][$j] === $best[$i + 1][$j + 1] + $worth[$i][$j]) {
                array_push($left, ...$this->between($fromA, $i, $fromB, $j));
                $same[] = [$i++, $j++];
                [$fromA, $fromB] = [$i, $j];
            } elseif ($j >= $m || ($i < $n && $best[$i + 1][$j] >= $best[$i][$j + 1])) {
                $i++;
            } else {
                $j++;
            }
        }
        array_push($left, ...$this->between($fromA, $n, $fromB, $m));
        $this->same = $same;
        $this->left = $left;
    }

    /**
     * Pairs what is left between two equal facts, with as few doubts as possible. A weak or soft fact counts only beside
     * another one at the same place; alone it is no doubt.
     *
     * @return list<array{0: int|null, 1: int|null}>
     */
    private function between(int $fromA, int $toA, int $fromB, int $toB): array
    {
        $alone = static fn (Fact $f): int => $f->weak || $f->soft ? 0 : 10;
        $best = [];
        for ($i = $toA; $i >= $fromA; $i--) {
            for ($j = $toB; $j >= $fromB; $j--) {
                $ways = $i === $toA && $j === $toB ? [0] : [];
                if ($i < $toA) {
                    $ways[] = $best[$i + 1][$j] + $alone($this->a[$i]);
                }
                if ($j < $toB) {
                    $ways[] = $best[$i][$j + 1] + $alone($this->b[$j]);
                }
                $cost = $i < $toA && $j < $toB ? $this->cost($i, $j) : null;
                if ($cost !== null) {
                    $ways[] = $best[$i + 1][$j + 1] + $cost;
                }
                $best[$i][$j] = min($ways);
            }
        }
        $out = [];
        [$i, $j] = [$fromA, $fromB];
        while ($i < $toA || $j < $toB) {
            $cost = $i < $toA && $j < $toB ? $this->cost($i, $j) : null;
            if ($cost !== null && $best[$i][$j] === $best[$i + 1][$j + 1] + $cost) {
                $out[] = [$i++, $j++];
            } elseif ($i < $toA && $best[$i][$j] === $best[$i + 1][$j] + $alone($this->a[$i])) {
                $out[] = [$i++, null];
            } else {
                $out[] = [null, $j++];
            }
        }

        return $out;
    }

    /** What it costs to show these two as one doubt; null: they do not belong together. */
    private function cost(int $i, int $j): ?int
    {
        [$x, $y] = [$this->a[$i], $this->b[$j]];
        $near = ($this->touch)($i, $j);
        $kind = $x->kind === $y->kind ? 1 : 0;
        $light = ($x->weak || $x->soft ? 1 : 0) + ($y->weak || $y->soft ? 1 : 0);

        return match (true) {
            $light === 0 => 10 - ($near ? 3 : 0) - $kind,
            ! $near => null,
            $light === 2 => -1,
            default => 7 - $kind,
        };
    }
}
