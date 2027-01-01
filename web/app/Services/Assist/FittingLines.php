<?php

declare(strict_types=1);

namespace App\Services\Assist;

/** Which lines of a call an AI reads when it cannot read all of them. */
final class FittingLines
{
    /**
     * All lines while they fit; else the start and the end of the call, each in half of the room: what it was about, and
     * how it ended. Whoever uses it says what was left out (App\Support\NotRead).
     *
     * @param  list<list<int|float>>  $sizes  how large each line is, by one measure or more (letters, tokens)
     * @param  list<int|float>  $room  the most there may be of each measure
     * @return list<bool> whether each line is read
     */
    public static function read(array $sizes, array $room): array
    {
        $fits = static function (array $used, float $share) use ($room): bool {
            foreach ($room as $n => $most) {
                if ($used[$n] > $most * $share) {
                    return false;
                }
            }

            return true;
        };
        $add = static fn (array $used, array $size): array => array_map(static fn (int|float $a, int|float $b): int|float => $a + $b, $used, $size);
        $none = array_fill(0, count($room), 0);
        if ($fits(array_reduce($sizes, $add, $none), 1.0)) {
            return array_fill(0, count($sizes), true);
        }
        $read = array_fill(0, count($sizes), false);
        foreach ([array_keys($sizes), array_reverse(array_keys($sizes))] as $order) {
            $used = $none;
            foreach ($order as $i) {
                $used = $add($used, $sizes[$i]);
                if (! $fits($used, 0.5)) {
                    break;
                }
                $read[$i] = true;
            }
        }

        return $read;
    }
}
