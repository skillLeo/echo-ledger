<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Usage\SttGrants;
use Illuminate\Console\Command;

/**
 * Since launch (2.3): a live session whose app never sent its usage report counts at its full length once it ran out
 * (App\Services\Usage\SttGrants::chargeExpired): its longest session on each channel, or a Live Translate key's
 * lifetime, at its price, in the month it was given. The scheduler runs it every five minutes; each grant is charged
 * once. With the charge turned off (Admin › Settings › Monthly limit) such sessions are closed with nothing on them.
 */
final class ChargeUnreportedStreaming extends Command
{
    protected $signature = 'stt:charge-unreported';

    protected $description = 'Counts live sessions that never sent their usage report at their full length, once they ran out';

    public function handle(SttGrants $grants): int
    {
        $charged = $grants->chargeExpired();
        $this->line($charged === 1 ? '1 live session counted at its full length.' : $charged.' live sessions counted at their full length.');

        return self::SUCCESS;
    }
}
