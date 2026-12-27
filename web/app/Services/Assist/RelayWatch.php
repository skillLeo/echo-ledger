<?php

declare(strict_types=1);

namespace App\Services\Assist;

use App\Services\Health\AlarmKind;
use App\Services\Health\ErrorAlerts;
use Illuminate\Support\Facades\Cache;

/**
 * This server watches the Call Assistant's server, which cannot say itself that it is down: three misses in a row
 * (assist:relay-check, every minute) are a problem, three answers in a row end it. That server watches this one in the same way
 * (deploy/vps/ops/website-watch.sh). When both are down nobody can say it (docs/runbooks/MONITORING.md).
 */
final class RelayWatch
{
    public const PROBLEM = 'relay';

    public const IN_A_ROW = 3;

    /** {ok, times}: the last answer and how often in a row, in the alarms' own files. */
    private const ROW = 'alarms:relay-row';

    /** One more look at it: [$ok] whether it answered. [$error] is the check's own sentence, never what the relay sent. */
    public function saw(bool $ok, ?string $error = null): void
    {
        $cache = Cache::store((string) config('echoledger.alerts.cache_store', 'alerts'));
        $row = $cache->get(self::ROW);
        $times = is_array($row) && ($row['ok'] ?? null) === $ok ? min(self::IN_A_ROW, (int) ($row['times'] ?? 0) + 1) : 1;
        $cache->put(self::ROW, ['ok' => $ok, 'times' => $times], now()->addMinutes(10));
        if ($times < self::IN_A_ROW) {
            return;
        }
        $ok ? ErrorAlerts::over(self::PROBLEM)
            : ErrorAlerts::problem(self::PROBLEM, 'The Call Assistant\'s relay does not answer', array_values(array_filter([$error])), AlarmKind::RelayDown);
    }

    /** No relay is set any more: there is nothing that could be down. */
    public function none(): void
    {
        Cache::store((string) config('echoledger.alerts.cache_store', 'alerts'))->forget(self::ROW);
        ErrorAlerts::over(self::PROBLEM);
    }
}
