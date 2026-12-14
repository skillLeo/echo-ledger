<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Storage\StorageAddons;
use Illuminate\Console\Command;

/**
 * Hourly (STO-D, docs/PLAN_STORAGE.md §5): storage add-ons whose period is over are marked ended and logged, and each
 * person's storage level is settled again. They stopped counting at their end already; nothing stored is deleted.
 */
final class ExpireStorageAddons extends Command
{
    protected $signature = 'storage:expire-addons';

    protected $description = 'Mark storage add-ons whose period is over as ended, and settle their people\'s storage level';

    public function handle(StorageAddons $addons): int
    {
        $this->info($addons->expire().' storage add-ons ended.');

        return self::SUCCESS;
    }
}
