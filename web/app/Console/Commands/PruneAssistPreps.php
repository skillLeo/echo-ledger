<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\AssistPrep;
use App\Services\Assist\AssistPrepWork;
use Illuminate\Console\Command;

/**
 * Get ready's retention (V23-14): a prep is deleted, with its bubbles, their originals and its preparation, 180 days
 * after its meeting (after its last change without one) unless the person kept it. Daily (routes/console.php).
 */
final class PruneAssistPreps extends Command
{
    protected $signature = 'assist:prune-preps';

    protected $description = 'Delete Get ready preps past their retention date, with their items and files';

    public function handle(AssistPrepWork $work): int
    {
        $count = 0;
        AssistPrep::query()->withoutGlobalScopes()->withTrashed()->where('keep', false)->whereNotNull('delete_after')->where('delete_after', '<', now())
            ->chunkById(100, function ($preps) use ($work, &$count): void {
                foreach ($preps as $prep) {
                    $work->eraseItems($prep);
                    $prep->documents()->detach();
                    $prep->forceDelete();
                    $count++;
                }
            });
        $this->info("{$count} preps deleted.");

        return self::SUCCESS;
    }
}
