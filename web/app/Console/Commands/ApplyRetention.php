<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\ActivityFeed;
use App\Services\RetentionPolicy;
use App\Services\Storage\AudioBin;
use Illuminate\Console\Command;

/**
 * Hourly (plan B17): recordings past their retention go to the undo bin, the bin erases what is 48 hours old, and old
 * activity notifications go (B18).
 */
final class ApplyRetention extends Command
{
    protected $signature = 'recordings:retention';

    protected $description = 'Move recordings past their retention to the undo bin and empty what has waited 48 hours';

    public function handle(RetentionPolicy $policy): int
    {
        $moved = $policy->applyRetention();
        $erased = $policy->emptyBin();
        // Since STO-B: audio sent to Trash on its own (Free up space) goes once Trash's hours are over.
        $erased += app(AudioBin::class)->purgeExpired();
        $notifications = ActivityFeed::prune();
        $this->info("{$moved} moved to the bin, {$erased} erased, {$notifications} old notifications removed.");

        return self::SUCCESS;
    }
}
