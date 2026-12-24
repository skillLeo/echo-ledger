<?php

declare(strict_types=1);

namespace App\Support;

use Closure;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * Limits that count a try before they compare: RateLimiter's increment is atomic in the stores the counts live in
 * (database, redis; config/cache.php keeps them out of the file store), so tries sent at the same moment each get their
 * own number and only those within the limit pass. Asking tooManyAttempts() and counting afterwards lets a burst
 * through, as every try in it reads the same count. A try refused gives back what it took, so it does not count.
 */
final class Limits
{
    /** Takes a place in [$key]'s count of at most [$max], each kept [$decaySeconds]; false, with nothing taken, when it is full. */
    public static function take(string $key, int $max, int $decaySeconds): bool
    {
        return self::takeAll([[$key, $max, $decaySeconds]]);
    }

    /**
     * A place in each [key, most, seconds] count, or in none: false, with nothing taken, when one of them is full.
     *
     * @param  list<array{0: string, 1: int, 2: int}>  $limits
     */
    public static function takeAll(array $limits): bool
    {
        // Full already: refused without counting.
        foreach ($limits as [$key, $max]) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                return false;
            }
        }
        $taken = [];
        foreach ($limits as [$key, $max, $decay]) {
            $taken[] = [$key, $decay];
            if (RateLimiter::hit($key, $decay) > $max) {
                foreach ($taken as [$back, $backDecay]) {
                    RateLimiter::decrement($back, $backDecay);
                }

                return false;
            }
        }

        return true;
    }

    /**
     * RateLimiter::attempt() counted first: [$callback]'s result (true for none), or false, with [$callback] not run,
     * when [$key] is full. A callback that throws gives its place back, as nothing was done. Unlike
     * RateLimiter::attempt(), a callback's own false comes back as false, the same answer as a full count: the callers
     * return nothing.
     */
    public static function attempt(string $key, int $max, Closure $callback, int $decaySeconds = 60): mixed
    {
        if (! self::take($key, $max, $decaySeconds)) {
            return false;
        }
        try {
            return $callback() ?? true;
        } catch (Throwable $e) {
            RateLimiter::decrement($key, $decaySeconds);

            throw $e;
        }
    }
}
