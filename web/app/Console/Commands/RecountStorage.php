<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Storage\StorageMeter;
use Illuminate\Console\Command;

/**
 * Nightly (STO-B, docs/PLAN_STORAGE.md §2): every recording's size and every person's storage counted again from the
 * rows; a counter that drifted is corrected and logged (the person's id and the two numbers, nothing else).
 */
final class RecountStorage extends Command
{
    protected $signature = 'storage:recount';

    protected $description = 'Count every person\'s storage again and correct any drift of the counters';

    public function handle(StorageMeter $meter): int
    {
        $report = $meter->recountAll();
        $this->info("{$report['people']} people counted, {$report['corrected']} corrected.");

        return self::SUCCESS;
    }
}
