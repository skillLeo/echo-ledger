<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use App\Services\ActivityFeed;
use App\Services\RetentionPolicy;
use App\Services\Storage\AudioBin;
use Illuminate\Console\Command;

/**
 * Daily at 03:00 PKT since STO-A (plan B17 before, hourly): recordings past their retention go to Trash (their audio
 * only, unless the person chose everything) once their owner was told 3 days before, Trash erases what has waited its time, and old
 * activity notifications go (B18). Until an admin turns real deletion on it is a dry run: it logs what it would move
 * (counts and ids, never content), moves nothing and warns nobody, so turning real deletion on warns first and moves
 * 3 days later. Stopped part-way, the next run carries on.
 */
final class ApplyRetention extends Command
{
    protected $signature = 'recordings:retention {--dry-run : Only log what would move, whatever the admin setting says}';

    protected $description = 'Move recordings past their retention to Trash, warn 3 days before, and empty what Trash has kept its time';

    public function handle(RetentionPolicy $policy, ActivityFeed $feed): int
    {
        $dry = $this->option('dry-run') === true || $policy->dryRun();
        $moved = $policy->applyRetention($dry);
        $warned = 0;
        if (! $dry) {
            foreach ($policy->warnedLastRun() as $userId => $ids) {
                $user = User::query()->find($userId);
                if ($user instanceof User && $feed->retentionWarning($user, count($ids))) {
                    $warned++;
                }
            }
        }
        $erased = $policy->emptyBin();
        // Since STO-B: audio sent to Trash on its own (Free up space) goes once Trash's hours are over.
        $erased += app(AudioBin::class)->purgeExpired();
        $notifications = ActivityFeed::prune();
        $this->info($dry
            ? "Dry run: {$moved} would move to Trash (logged, nothing moved), {$erased} erased from Trash, {$notifications} old notifications removed."
            : "{$moved} moved to Trash, {$warned} people warned, {$erased} erased, {$notifications} old notifications removed.");

        return self::SUCCESS;
    }
}
