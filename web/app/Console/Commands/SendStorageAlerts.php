<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Storage\StorageAlerts;
use Illuminate\Console\Command;

/**
 * Hourly (STO-B, docs/PLAN_STORAGE.md §3): each person's storage level told by push and email, within the admin's
 * counts and outside the quiet hours; the admin's alert when the server disk is filling up.
 */
final class SendStorageAlerts extends Command
{
    protected $signature = 'storage:alerts';

    protected $description = 'Tell people whose storage is filling up, within the counts and quiet hours of Admin › Storage alerts';

    public function handle(StorageAlerts $alerts): int
    {
        $sent = $alerts->run();
        $this->info("{$sent['people']} people checked, {$sent['push']} notifications and {$sent['email']} emails sent.");

        return self::SUCCESS;
    }
}
