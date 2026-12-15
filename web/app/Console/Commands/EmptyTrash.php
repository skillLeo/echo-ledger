<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\RetentionPolicy;
use App\Services\Storage\AudioBin;
use Illuminate\Console\Command;

/**
 * Hourly, as before STO-A: Trash lets go of what has waited its time, whole recordings and audio alone (AudioBin).
 * Retention itself (recordings:retention) runs once a day at 03:00 PKT; Trash's hours stay hours.
 */
final class EmptyTrash extends Command
{
    protected $signature = 'recordings:empty-trash';

    protected $description = 'Erase what Trash has kept its time: deleted recordings and audio sent to Trash on its own';

    public function handle(RetentionPolicy $policy, AudioBin $audio): int
    {
        $erased = $policy->emptyBin() + $audio->purgeExpired();
        $this->info("{$erased} erased from Trash.");

        return self::SUCCESS;
    }
}
