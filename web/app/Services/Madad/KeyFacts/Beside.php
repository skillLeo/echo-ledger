<?php

namespace App\Services\Madad\KeyFacts;

/** Which words of two texts stand beside each other. */
final class Beside
{
    /** @var list<array{same: bool, equal: bool, a: array{0: int, 1: int}, b: array{0: int, 1: int}}> */
    public readonly array $blocks;

    /** @var array<int, int> the block of each word of the first text */
    private array $ofA = [];

    /** @var array<int, int> */
    private array $ofB = [];

    /**
     * @param  list<Token>  $a
     * @param  list<Token>  $b
     */
    public function __construct(array $a, array $b)
    {
        $x = array_column($a, 'word');
        $y = array_column($b, 'word');
        $blocks = [];
        foreach ((new Matcher($x, $y))->runs() as [$equal, $a1, $a2, $b1, $b2]) {
            // The same letters written apart (سبعت آلاف, سبعتآلاف); "20 5" and "205" are two numbers.
            $letters = implode('', array_slice($x, $a1, $a2 - $a1));
            $same = $equal || ($letters === implode('', array_slice($y, $b1, $b2 - $b1)) && preg_match('/[^0-9]/', $letters));
            for ($i = $a1; $i < $a2; $i++) {
                $this->ofA[$i] = count($blocks);
            }
            for ($j = $b1; $j < $b2; $j++) {
                $this->ofB[$j] = count($blocks);
            }
            $blocks[] = ['same' => $same, 'equal' => $equal, 'a' => [$a1, $a2], 'b' => [$b1, $b2]];
        }
        $this->blocks = $blocks;
    }

    /** The block word [$i] of the first or the second text stands in. */
    public function block(bool $first, int $i): int
    {
        return $first ? $this->ofA[$i] : $this->ofB[$i];
    }

    /**
     * The words of the other text beside word [$i]: from and to.
     *
     * @return array{0: int, 1: int}
     */
    public function other(bool $first, int $i): array
    {
        $block = $this->blocks[$this->block($first, $i)];
        [$own, $other] = $first ? [$block['a'], $block['b']] : [$block['b'], $block['a']];
        if (! $block['equal']) {
            return $other;
        }

        return [$other[0] + $i - $own[0], $other[0] + $i - $own[0] + 1];
    }

    /**
     * Some of these words of the first text stand beside some of those of the second.
     *
     * @param  array{0: int, 1: int}  $a
     * @param  array{0: int, 1: int}  $b
     */
    public function touch(array $a, array $b): bool
    {
        for ($i = $a[0]; $i < $a[1]; $i++) {
            [$from, $to] = $this->other(true, $i);
            if ($from < $b[1] && $b[0] < $to) {
                return true;
            }
        }

        return false;
    }
}
