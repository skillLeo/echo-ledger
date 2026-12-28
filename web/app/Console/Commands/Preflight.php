<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Health\AlarmKind;
use App\Services\Health\Alarms;
use App\Services\Health\DeployPreflight;
use App\Services\Health\ErrorAlerts;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;

/**
 * The deploy's check before it turns flags on (docs/ADMIN_GUIDE.md "Before turning on flags"): one plain line per check,
 * OK or what is missing, and exit 1 when anything is. It says whether a key is set, never the key.
 *
 * Since QA-H10 the scheduler also runs it every hour with --report, so a server that stops being ready (qpdf gone after
 * a hosting update, a worker that died, a migration left pending) is told off the server through the error alerts
 * (ERROR_ALERT_WEBHOOK_URL, ERROR_ALERT_EMAIL): one mail, one more when another check fails later, and one when they pass
 * again. A check counts only when it still fails a minute later, and the webhook gets the failing lines only, which name no
 * key either.
 */
final class Preflight extends Command
{
    /** The key of a problem: this, and the names of its checks. */
    private const PROBLEM = 'preflight:';

    private const BETWEEN = ' | ';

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

    /**
     * The checks that fail for the first time now are one problem together (often they have one cause): one mail. It is over
     * when none of them fails any more. A check that fails later is a problem of its own.
     *
     * @param  list<array{check: string, ok: bool, line: string}>  $checks
     */
    private function report(array $checks): void
    {
        $failing = array_values(array_filter($checks, fn (array $check): bool => ! $check['ok']));
        $names = array_column($failing, 'check');
        if ($names !== []) {
            // The checks' names only: their lines are on the server for whoever runs it.
            Log::warning('Deploy preflight: checks failing', ['checks' => $names]);
        }
        ErrorAlerts::safely(function (Alarms $alarms) use ($failing, $names): void {
            $known = [];
            $still = [];
            foreach (array_keys($alarms->open()) as $key) {
                if (! str_starts_with($key, self::PROBLEM)) {
                    continue;
                }
                $of = explode(self::BETWEEN, substr($key, strlen(self::PROBLEM)));
                $known = [...$known, ...$of];
                if (array_intersect($of, $names) !== []) {
                    $still[] = $key;
                    $alarms->raise($key, AlarmKind::NotReady);
                }
            }
            $alarms->overExcept(self::PROBLEM, $still);
            $new = array_values(array_filter($failing, fn (array $check): bool => ! in_array($check['check'], $known, true)));
            if ($new === []) {
                return;
            }
            $alarms->raise(self::PROBLEM.implode(self::BETWEEN, array_column($new, 'check')), AlarmKind::NotReady, [],
                (count($new) === 1 ? 'Preflight: 1 check failed' : 'Preflight: '.count($new).' checks failed').' on '.ErrorAlerts::host(),
                [...array_map(fn (array $check): string => (string) preg_replace('/^MISSING\s+/', '', $check['line']), $new),
                    'On the server: php artisan echoledger:preflight shows every check.']);
        });
    }
}
