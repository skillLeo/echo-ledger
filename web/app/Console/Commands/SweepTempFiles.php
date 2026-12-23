<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\TempFileSweeper;
use Illuminate\Console\Command;

/**
 * The temp-file sweep on its own schedule line (SW-14): uploads parked in livewire-tmp, plaintext audio and upload
 * parts left behind. `stt:reconcile` still runs it as its last step, but a step there that fails before it would skip
 * it; this keeps it running every 10 minutes whatever else happens.
 */
final class SweepTempFiles extends Command
{
    protected $signature = 'files:sweep-temp';

    protected $description = 'Remove temporary files and upload parts left behind';

    public function handle(TempFileSweeper $sweeper): int
    {
        $this->info('Removed '.$sweeper->sweep().' temporary file(s) or part folder(s).');

        return self::SUCCESS;
    }
}
