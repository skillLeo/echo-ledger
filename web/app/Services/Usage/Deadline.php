<?php

declare(strict_types=1);

namespace App\Services\Usage;

use Closure;
use Illuminate\Support\Carbon;

/**
 * One limit of time for everything that is done for one answer: an app waits a minute and then drops the line, and an
 * answer that comes later is paid and lost. Whoever makes the answer opens it (within()); whoever asks a company for a step
 * of it takes no more than what is left.
 */
final class Deadline
{
    /** @var int|null when it ends, in ms; null while nothing is limited */
    private static ?int $until = null;

    /**
     * Runs [$run] with [$seconds] for all of it; inside another limit never longer than that one.
     *
     * @template T
     *
     * @param  Closure(): T  $run
     * @return T
     */
    public static function within(float $seconds, Closure $run): mixed
    {
        $was = self::$until;
        $until = Carbon::now()->getTimestampMs() + (int) round($seconds * 1000);
        self::$until = $was === null ? $until : min($was, $until);
        try {
            return $run();
        } finally {
            self::$until = $was;
        }
    }

    /** The seconds that are left, never below 0; null while nothing is limited. */
    public static function left(): ?float
    {
        return self::$until === null ? null : max(0, self::$until - Carbon::now()->getTimestampMs()) / 1000;
    }

    /** Whether there are [$seconds] left. */
    public static function allows(float $seconds): bool
    {
        return self::$until === null || self::left() >= $seconds;
    }
}
