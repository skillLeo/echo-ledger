<?php

declare(strict_types=1);

namespace App\Services\Madad;

use App\Filament\Admin\Pages\CallNumbersPage;
use App\Mail\CallAlarmMail;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Tells the super admins by email when calls go wrong for a language (`calls:alarm`, every hour), from the weekly counts of
 * CallNumbers: more than 2 of 100 lines that were sent to be translated came back without a translation, or a clear fact was
 * wrong and had no mark. Counts only, never a call or a person. It is an alarm: it switches nothing off.
 *
 * What it cannot see, because nobody counts it: how many calls lost the live translation, and how long that took. The relay
 * waits 3 seconds for a line it has translated itself, so a slow one is a lost one here.
 */
final class CallAlarms
{
    /** More than so many of 100 lines without a translation. */
    private const LOST_OF_100 = 2;

    /** Fewer lost lines than this can be chance, and say nothing. */
    private const LEAST_LOST = 3;

    /** How long what was told is remembered: until its week is no longer looked at. */
    private const REMEMBERED_DAYS = 15;

    /** Looks at this week and the one before, whose last calls are counted after it is over. False when a mail could not go. */
    public function check(): bool
    {
        if (config('madad.open') !== true) {
            return true;
        }
        $lock = Cache::lock('call-alarms', 300);
        if (! $lock->get()) {
            return true; // Another run is at it.
        }
        try {
            $new = array_filter([...$this->alarms(now()->subWeek(), ', the week before'), ...$this->alarms(now(), '')], $this->isNew(...), ARRAY_FILTER_USE_BOTH);

            return $new === [] || $this->tell($new);
        } finally {
            $lock->release();
        }
    }

    /**
     * What is wrong in the week of [$at], by a key that stays the same as long as it is about the same thing.
     *
     * @return array<string, array{count: int, line: string}>
     */
    private function alarms(Carbon $at, string $when): array
    {
        $week = CallNumbers::week($at);
        $alarms = [];
        foreach (CallNumbers::report($week) as $language) {
            $lines = array_filter($language['lines'], static fn (array $line): bool => $line['job'] === config('madad.MA-13a.jobs.translation'));
            // `other` is a line that said something else by then, or whose call was over: nobody waited for it any more.
            $none = array_map(static fn (array $line): int => array_sum(array_diff_key($line['silent'], ['other' => 0])), $lines);
            [$lost, $sent] = [array_sum($none), array_sum(array_map(static fn (array $line): int => $line['tries'] - ($line['silent']['other'] ?? 0), $lines))];
            if ($lost >= self::LEAST_LOST && $lost * 100 > self::LOST_OF_100 * $sent) {
                $late = array_sum(array_map(static fn (array $line): int => $line['silent']['timeout'] ?? 0, $lines));
                $alarms["{$week}:{$language['language']}:lost"] = ['count' => $lost, 'line' => sprintf('%s%s: %s of %s lines that were sent to be translated got no translation (%s%%). The most is %d of 100.%s',
                    $language['name'], $when, number_format($lost), number_format($sent), number_format(100 * $lost / $sent, 1), self::LOST_OF_100,
                    $late > 0 ? sprintf(' %s of the %s took longer than 3 seconds.', number_format($late), number_format($lost)) : '')];
            }
            $wrong = $language['screen']['wrong'] ?? 0;
            if ($wrong > 0) {
                $alarms["{$week}:{$language['language']}:unmarked"] = ['count' => $wrong, 'line' => sprintf('%s%s: %s of %s clear facts that were checked after the call %s wrong and had no mark.',
                    $language['name'], $when, number_format($wrong), number_format($language['screen']['checked']), $wrong === 1 ? 'was' : 'were')];
            }
        }

        return $alarms;
    }

    /**
     * Not told yet, or told more than a day ago and there is more of it now.
     *
     * @param  array{count: int, line: string}  $alarm
     */
    private function isNew(array $alarm, string $key): bool
    {
        $told = Cache::get("call-alarm:{$key}");

        return ! is_array($told) || ($alarm['count'] > $told['count'] && $told['at'] <= now()->subDay()->getTimestamp());
    }

    /**
     * One mail with all of it to every super admin. It counts as told only when each got it: the next run tries again, for a
     * second mail is better than none.
     *
     * @param  array<string, array{count: int, line: string}>  $alarms
     */
    private function tell(array $alarms): bool
    {
        $admins = User::query()->where('is_super_admin', true)->whereNull('suspended_at')->pluck('email');
        $mail = new CallAlarmMail(array_column($alarms, 'line'), CallNumbersPage::getUrl(panel: 'admin'));
        try {
            foreach ($admins as $email) {
                Mail::to($email)->queue(clone $mail);
            }
        } catch (Throwable $e) {
            report($e);

            return false;
        }
        foreach ($admins->isEmpty() ? [] : $alarms as $key => $alarm) {
            Cache::put("call-alarm:{$key}", ['count' => $alarm['count'], 'at' => now()->getTimestamp()], now()->addDays(self::REMEMBERED_DAYS));
        }

        return true;
    }
}
