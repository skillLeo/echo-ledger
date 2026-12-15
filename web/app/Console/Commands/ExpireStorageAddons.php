<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Storage\StorageAddons;
use Illuminate\Console\Command;

/**
 * Hourly (STO-D, docs/PLAN_STORAGE.md §5): people whose add-on ends within 3 days are told, with Renew; add-ons whose
 * period is over are marked ended and logged, the person is told, and their storage level is settled again. They
 * stopped counting at their end already; nothing stored is deleted.
 */
final class ExpireStorageAddons extends Command
{
    protected $signature = 'storage:expire-addons';

    protected $description = 'Remind people 3 days before a storage add-on ends, mark the ones whose period is over as ended, and tell them';

    public function handle(StorageAddons $addons): int
    {
        $this->info($addons->remind().' reminded, '.$addons->expire().' storage add-ons ended.');

        return self::SUCCESS;
    }
}
