<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Entitlements\Trials;
use Illuminate\Console\Command;

/**
 * Free trials (since PR-H06): a trial past its end is closed and its person told that they are on Free again (their
 * recordings stay). The trial's plan already stops applying at its end (Entitlements::plan()); this keeps the record
 * and sends the word. Runs hourly.
 */
final class EndTrials extends Command
{
    protected $signature = 'echoledger:end-trials';

    protected $description = 'Closes free trials that have ended and tells their people';

    public function handle(Trials $trials): int
    {
        $ended = $trials->endDue();
        $this->info("{$ended} trial(s) ended.");

        return self::SUCCESS;
    }
}
