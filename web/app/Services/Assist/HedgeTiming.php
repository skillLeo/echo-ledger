<?php

declare(strict_types=1);

namespace App\Services\Assist;

use App\Models\AssistUsage;
use App\Services\SettingsRepository;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * When the relay asks the answer's backup model too (`hedge_after_ms`, relay.toml [routes]): the answer model has said
 * nothing after this long, the backup is asked as well, the first to speak answers and both are paid for.
 *
 * Worked out at most once an hour from the newest answers of the last 7 days (assist_usage): the answer model's time
 * to its first word at the 95th percentile, so about one answer in twenty pays for both models, between FLOOR_MS and
 * CEILING_MS. An answer the backup won counts as slower than any (the answer model's own time is never seen); when
 * more than one in twenty were, the last value goes up by a quarter. With fewer than MIN_ANSWERS answers, the
 * configured value (assist.route_timing, 1200). Settings › Call Assistant connection › Ask the backup model after can
 * set it instead (empty: worked out; 0: never).
 */
final class HedgeTiming
{
    public const SETTING = 'assist.hedge_after_ms';

    public const FLOOR_MS = 800;

    public const CEILING_MS = 2200;

    public const MIN_ANSWERS = 200;

    public const PERCENTILE = 0.95;

    public const DAYS = 7;

    /** The most an override may be (the answer model's own first-word wait is a few seconds). */
    public const OVERRIDE_MAX_MS = 10_000;

    public const SOURCES = ['automatic' => 'Worked out', 'override' => 'Set in Settings', 'default' => 'Default'];

    /** The newest answers read: enough for a steady percentile, few enough to read once an hour. */
    private const NEWEST = 5000;

    private const CACHE = 'assist:hedge-after';

    /** The last value worked out, kept to step up from when too many answers were won by the backup. */
    private const LAST = 'assist:hedge-after:last';

    public function __construct(private readonly SettingsRepository $settings) {}

    /**
     * What the relay is told now and where it comes from; with an override, also what would be worked out.
     *
     * @return array{ms: int, source: 'automatic'|'override'|'default', answers: int, slow: int, measured_ms: int}
     */
    public function current(): array
    {
        try {
            /** @var array{ms: int, source: 'automatic'|'default', answers: int, slow: int} $measured */
            $measured = Cache::remember(self::CACHE, 3600, fn (): array => $this->measure());
        } catch (Throwable $e) {
            // The relay's catalog never fails on the cache: the configured value until the cache answers again.
            report($e);
            $measured = ['ms' => self::configured(), 'source' => 'default', 'answers' => 0, 'slow' => 0];
        }
        $override = $this->override();

        return [...$measured, 'measured_ms' => $measured['ms'], ...($override !== null ? ['ms' => $override, 'source' => 'override'] : [])];
    }

    /** The admin's value: 0 to OVERRIDE_MAX_MS, or null (empty, or anything else) to work it out. */
    public function override(): ?int
    {
        $value = $this->settings->get(self::SETTING);
        if (is_float($value) && floor($value) === $value) {
            $value = (int) $value;
        }

        return is_int($value) && $value >= 0 && $value <= self::OVERRIDE_MAX_MS ? $value : null;
    }

    /** The configured value (assist.route_timing): until enough answers are counted, and 0 turns hedging off. */
    private static function configured(): int
    {
        return max(0, (int) config('assist.route_timing.hedge_after_ms', 1200));
    }

    /** @return array{ms: int, source: 'automatic'|'default', answers: int, slow: int} */
    private function measure(): array
    {
        $default = self::configured();
        $model = AssistRoutes::model('answer', 'light');
        $times = [];
        $slow = 0;
        $rows = AssistUsage::query()->withoutGlobalScopes()->whereRaw(AssistStats::routeSql()." = 'answer'")
            ->where('occurred_at', '>=', now()->subDays(self::DAYS))
            ->orderByDesc('occurred_at')->limit(self::NEWEST)->toBase()->get(['model', 'fallback', 'latency']);
        foreach ($rows as $row) {
            if ((bool) $row->fallback) {
                $slow++;

                continue;
            }
            $latency = is_string($row->latency) ? json_decode($row->latency, true) : null;
            $ms = is_array($latency) ? ($latency['request_to_first_token_ms'] ?? null) : null;
            if ($row->model === $model && is_numeric($ms) && $ms >= 0) {
                $times[] = (float) $ms;
            }
        }
        $answers = count($times) + $slow;
        // Hedging turned off in the configuration stays off unless an admin sets a value.
        if ($default === 0 || $answers < self::MIN_ANSWERS) {
            return ['ms' => $default, 'source' => 'default', 'answers' => $answers, 'slow' => $slow];
        }
        sort($times);
        $rank = (int) ceil(self::PERCENTILE * $answers);
        $last = Cache::get(self::LAST);
        $at = $rank <= count($times) ? $times[$rank - 1] : (is_int($last) ? $last : $default) * 1.25;
        $ms = (int) max(self::FLOOR_MS, min(self::CEILING_MS, (int) ceil($at / 50) * 50));
        Cache::forever(self::LAST, $ms);

        return ['ms' => $ms, 'source' => 'automatic', 'answers' => $answers, 'slow' => $slow];
    }
}
