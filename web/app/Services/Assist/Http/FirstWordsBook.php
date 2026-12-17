<?php

declare(strict_types=1);

namespace App\Services\Assist\Http;

use Illuminate\Support\Facades\Cache;

/**
 * The time from a model request to the first words on the card, per model and thinking level, as the relay keeps it
 * (services/assist-relay/src/latency.rs): the latest `assist.thinking.window` answers, and their median once there are
 * `assist.thinking.min_samples`. Kept in the cache, so every HTTP-mode session on this server shares it.
 */
final class FirstWordsBook
{
    public function record(string $model, string $level, int $ms): void
    {
        $key = self::key($model, $level);
        $window = max(1, (int) config('assist.thinking.window', 50));
        $times = array_slice([...self::times($key), max(0, $ms)], -$window);
        Cache::forever($key, $times);
    }

    /** The median in milliseconds, or null while fewer than `min_samples` answers were timed. */
    public function median(string $model, string $level): ?int
    {
        $times = self::times(self::key($model, $level));
        if (count($times) < max(1, (int) config('assist.thinking.min_samples', 5))) {
            return null;
        }
        sort($times);
        $middle = intdiv(count($times), 2);

        return count($times) % 2 === 1 ? $times[$middle] : intdiv($times[$middle - 1] + $times[$middle], 2);
    }

    /** @return list<int> */
    private static function times(string $key): array
    {
        $kept = Cache::get($key);

        return is_array($kept) ? array_values(array_filter($kept, 'is_int')) : [];
    }

    private static function key(string $model, string $level): string
    {
        return 'assist:first_words:'.$level.':'.sha1($model);
    }
}
