<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Health\DeployPreflight;
use App\Services\Health\ErrorAlerts;
use Illuminate\Console\Command;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;

/**
 * The deploy's check before it turns flags on (docs/ADMIN_GUIDE.md "Before turning on flags"): one plain line per check,
 * OK or what is missing, and exit 1 when anything is. It says whether a key is set, never the key.
 *
 * Since QA-H10 the scheduler also runs it every hour with --report, so a server that stops being ready (qpdf gone after
 * a hosting update, a worker that died, a migration left pending) is told off the server through the error alerts
 * (ERROR_ALERT_WEBHOOK_URL, ERROR_ALERT_EMAIL): at once when the failing checks change, once a day while the same ones
 * fail, and once when every check passes again. A check counts only when it still fails a minute later, and the alert
 * holds the failing lines only, which name no key either.
 */
final class Preflight extends Command
{
    /** What the last alert said was failing, and when (in the alerts' own cache, which works while the database does not). */
    public const TOLD = 'preflight:told';

    /** While the same checks fail, the alert comes again after this long. */
    public const REMIND_SECONDS = 86400;

    /** With --report, a failing check is checked again this much later before anything is told. */
    public const RECHECK_SECONDS = 60;

    protected $signature = 'echoledger:preflight
        {--report : Tell a failing check through the error alerts, and that it passes again (the hourly scheduled run)}';

    protected $description = 'Checks what the Call Assistant and its flags need on this server before a deploy turns them on';

    public function handle(DeployPreflight $preflight): int
    {
        $checks = $preflight->checks();
        if ($this->option('report') && ! DeployPreflight::passed($checks)) {
            // A worker starting after a deploy emptied the cache has no beat yet: only what still fails a minute later counts.
            Sleep::for(self::RECHECK_SECONDS)->seconds();
            $checks = $preflight->checks();
        }
        foreach ($checks as $check) {
            $this->line($check['line']);
        }
        $passed = DeployPreflight::passed($checks);
        $this->line($passed ? 'Ready: every check passed.' : 'Not ready: fix what is missing, then run php artisan echoledger:preflight again.');
        if ($this->option('report')) {
            $this->report($checks);
        }

        return $passed ? self::SUCCESS : self::FAILURE;
    }

    /** @param  list<array{check: string, ok: bool, line: string}>  $checks */
    private function report(array $checks): void
    {
        $cache = self::cache();
        $told = $cache->get(self::TOLD);
        $failing = array_values(array_filter($checks, fn (array $check): bool => ! $check['ok']));
        if ($failing === []) {
            if (is_array($told)) {
                $cache->forget(self::TOLD);
                ErrorAlerts::problem('preflight:passes', 'Preflight passes again', ['Every check passed: nothing to do.']);
            }

            return;
        }

        $names = array_column($failing, 'check');
        // The checks' names only: their lines are on the server for whoever runs it.
        Log::warning('Deploy preflight: checks failing', ['checks' => $names]);
        $set = sha1(implode("\n", $names));
        $same = is_array($told) && ($told['set'] ?? null) === $set
            && now()->getTimestamp() - (int) ($told['at'] ?? 0) < self::REMIND_SECONDS;
        if ($same || ! ErrorAlerts::enabled()) {
            return;
        }
        $title = count($failing) === 1 ? 'Preflight: 1 check failed' : 'Preflight: '.count($failing).' checks failed';
        $lines = array_map(fn (array $check): string => (string) preg_replace('/^MISSING\s+/', '', $check['line']), $failing);
        // Its own key each time: when it goes again is decided here (REMIND_SECONDS), not by the alerts' hourly repeat.
        ErrorAlerts::problem('preflight:'.$set.':'.now()->getTimestamp(), $title,
            [...$lines, 'On the server: php artisan echoledger:preflight shows every check.']);
        $cache->forever(self::TOLD, ['set' => $set, 'at' => now()->getTimestamp()]);
    }

    private static function cache(): Repository
    {
        return Cache::store((string) config('echoledger.alerts.cache_store', 'file'));
    }
}
