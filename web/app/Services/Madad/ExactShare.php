<?php

declare(strict_types=1);

namespace App\Services\Madad;

/**
 * What a count of right and wrong facts proves, worked out exactly from the binomial distribution, as the test bench does
 * (tools/madad-bench/bench_score.py): the page and the gate must never say two things about the same count.
 */
final class ExactShare
{
    /** The gate: 95% sure that at most this share is wrong. */
    public const MOST_WRONG = 0.01;

    /**
     * Between which percentages the true share lies, 95 times in 100, when [$right] of [$all] were right (Clopper and
     * Pearson, two-sided); null with nothing counted.
     *
     * @return array{float, float}|null
     */
    public static function range(int $right, int $all): ?array
    {
        if ($all < 1 || $right < 0 || $right > $all) {
            return null;
        }

        return [
            $right === 0 ? 0.0 : 100 * self::where(static fn (float $p): bool => self::atLeast($right, $all, $p) >= 0.025),
            $right === $all ? 100.0 : 100 * self::where(static fn (float $p): bool => self::atMost($right, $all, $p) <= 0.025),
        ];
    }

    /** Whether [$wrong] of [$all] proves that at most 1 in 100 is wrong: 0 of 299 does, 1 of 473, 2 of 628; 1 of 350 does not. */
    public static function proven(int $wrong, int $all): bool
    {
        return $all > 0 && $wrong < $all && self::atMost($wrong, $all, self::MOST_WRONG) <= 0.05;
    }

    /** The highest percentage that may be wrong, 95% sure, when [$wrong] of [$all] were: at most 1 exactly when it is proven. */
    public static function mostWrong(int $wrong, int $all): ?float
    {
        return match (true) {
            $all < 1 || $wrong < 0 || $wrong > $all => null,
            $wrong === $all => 100.0,
            default => 100 * self::where(static fn (float $p): bool => self::atMost($wrong, $all, $p) <= 0.05),
        };
    }

    /** How likely [$k] or more of [$n] are, when each is with probability [$p]. */
    private static function atLeast(int $k, int $n, float $p): float
    {
        return $k <= 0 ? 1.0 : self::beta($p, $k, $n - $k + 1);
    }

    /** How likely [$k] or fewer of [$n] are. */
    private static function atMost(int $k, int $n, float $p): float
    {
        return $k >= $n ? 1.0 : 1 - self::beta($p, $k + 1, $n - $k);
    }

    /** The smallest share for which [$reached] is true; it turns from false to true once. */
    private static function where(callable $reached): float
    {
        [$low, $high] = [0.0, 1.0];
        for ($i = 0; $i < 50; $i++) {
            $middle = ($low + $high) / 2;
            $reached($middle) ? $high = $middle : $low = $middle;
        }

        return $high;
    }

    /** The regularised incomplete beta function, by its continued fraction (Lentz). */
    private static function beta(float $x, int $a, int $b): float
    {
        if ($x <= 0) {
            return 0.0;
        }
        if ($x >= 1) {
            return 1.0;
        }
        // The fraction is quick on one side of the middle only; the other side is its mirror.
        if ($x > ($a + 1) / ($a + $b + 2)) {
            return 1 - self::beta(1 - $x, $b, $a);
        }
        $tiny = 1e-300;
        $not0 = static fn (float $v): float => abs($v) < $tiny ? $tiny : $v;
        $c = 1.0;
        $d = 1 / $not0(1 - ($a + $b) * $x / ($a + 1));
        $sum = $d;
        for ($m = 1; $m <= 20_000; $m++) {
            foreach ([$m * ($b - $m) * $x / (($a + 2 * $m - 1) * ($a + 2 * $m)), -($a + $m) * ($a + $b + $m) * $x / (($a + 2 * $m) * ($a + 2 * $m + 1))] as $step) {
                $d = 1 / $not0(1 + $step * $d);
                $c = $not0(1 + $step / $c);
                $sum *= $c * $d;
            }
            if (abs($c * $d - 1) < 1e-13) {
                break;
            }
        }

        return $sum * exp(self::logGamma($a + $b) - self::logGamma($a) - self::logGamma($b) + $a * log($x) + $b * log(1 - $x)) / $a;
    }

    /** The logarithm of (n - 1)! (Stirling's series; small numbers are lifted first). */
    private static function logGamma(int $n): float
    {
        $lift = 0.0;
        for (; $n < 10; $n++) {
            $lift += log($n);
        }

        return ($n - 0.5) * log($n) - $n + 0.5 * log(2 * M_PI) + 1 / (12 * $n) - 1 / (360 * $n ** 3) + 1 / (1260 * $n ** 5) - $lift;
    }
}
