<?php

declare(strict_types=1);

namespace App\Services\Madad;

use App\Filament\Admin\Pages\CallNumbersPage;
use App\Services\Health\AlarmKind;
use App\Services\Health\Alarms;
use App\Services\Health\ErrorAlerts;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Tells the super admins when calls go wrong for a language (`calls:alarm`, every hour), from the weekly counts of
 * CallNumbers: more than 2 of 100 lines that were sent to be translated came back without a translation, or a clear fact was
 * wrong and had no mark. Each is one problem of its language (ErrorAlerts): one mail, and one when neither this week nor the
 * one before says so any more. Counts only, never a call or a person. It is an alarm: it switches nothing off.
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

    /** The key of a problem: this, the language, and what is wrong. */
    private const PROBLEM = 'calls:';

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
            // The week that is on is what the mail counts; the one before only where this one says nothing.
            $wrong = [...$this->alarms(now()->subWeek()), ...$this->alarms(now())];
            ErrorAlerts::safely(static fn (Alarms $alarms) => $alarms->overExcept(self::PROBLEM, array_keys($wrong)));
            $told = true;
            foreach ($wrong as $key => [$kind, $with]) {
                $told = ErrorAlerts::problem($key, $kind->words($with)['broken'], ['The numbers of the week: '.CallNumbersPage::getUrl(panel: 'admin')], $kind, $with) && $told;
            }

            return $told;
        } finally {
            $lock->release();
        }
    }

    /**
     * What is wrong in the week of [$at], by the key of its problem.
     *
     * @return array<string, array{0: AlarmKind, 1: array<string, scalar>}>
     */
    private function alarms(Carbon $at): array
    {
        $alarms = [];
        foreach (CallNumbers::report(CallNumbers::week($at)) as $language) {
            $lines = array_filter($language['lines'], static fn (array $line): bool => $line['job'] === config('madad.MA-13a.jobs.translation'));
            // `other` is a line that said something else by then, or whose call was over: nobody waited for it any more.
            $none = array_map(static fn (array $line): int => array_sum(array_diff_key($line['silent'], ['other' => 0])), $lines);
            [$lost, $sent] = [array_sum($none), array_sum(array_map(static fn (array $line): int => $line['tries'] - ($line['silent']['other'] ?? 0), $lines))];
            if ($lost >= self::LEAST_LOST && $lost * 100 > self::LOST_OF_100 * $sent) {
                $alarms[self::PROBLEM.$language['language'].':lost'] = [AlarmKind::CallsLost,
                    ['language' => $language['name'], 'lost' => number_format($lost), 'sent' => number_format($sent)]];
            }
            $wrong = $language['screen']['wrong'] ?? 0;
            if ($wrong > 0) {
                $alarms[self::PROBLEM.$language['language'].':unmarked'] = [AlarmKind::CallsUnmarked,
                    ['language' => $language['name'], 'wrong' => number_format($wrong), 'checked' => number_format($language['screen']['checked'])]];
            }
        }

        return $alarms;
    }
}
