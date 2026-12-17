<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Health\Uptime;
use Illuminate\Console\Command;

/**
 * The scheduler's heartbeat (QA-H10), every minute: /healthz says "scheduler: fail" once it is 10 minutes old, and with
 * HEALTHCHECK_PING_URL set the outside service hears from it every few minutes, so a dead cron raises an alert there.
 */
final class Heartbeat extends Command
{
    protected $signature = 'echoledger:heartbeat';

    protected $description = 'Marks the scheduler as alive for /healthz and pings the outside heartbeat URL when one is set';

    public function handle(Uptime $uptime): int
    {
        $pinged = $uptime->beat();
        if ($pinged === false) {
            $this->warn('The heartbeat URL did not answer.');
        }

        return self::SUCCESS;
    }
}
