<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Usage\SttGrants;
use Illuminate\Console\Command;

/**
 * Since launch (2.3): a live session whose app never sent its usage report counts once it ran out
 * (App\Services\Usage\SttGrants::chargeExpired): since 2.0.0-bx only from an app that reports every session, at most
 * 10 minutes on each channel (a Live Translate key: its lifetime, if shorter), at its price, in the month it was given.
 * The scheduler runs it every five minutes; each grant is charged once. Older apps' sessions, and all of them with the
 * charge turned off (Admin › Settings › Monthly limit), are closed with nothing on them.
 */
final class ChargeUnreportedStreaming extends Command
{
    protected $signature = 'stt:charge-unreported';

    protected $description = 'Counts live sessions that never sent their usage report (at most 10 minutes each), once they ran out';

    public function handle(SttGrants $grants): int
    {
        $charged = $grants->chargeExpired();
        $this->line($charged === 1 ? '1 live session with no usage report counted.' : $charged.' live sessions with no usage report counted.');

        return self::SUCCESS;
    }
}
