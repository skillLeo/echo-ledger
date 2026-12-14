<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\TranscriptImprover;
use Illuminate\Console\Command;

/**
 * Earlier versions of transcripts (since 2.1, RTX-01): the transcript an Improve replaced is kept 30 days, then removed
 * with the engine's copy. Runs daily.
 */
final class PruneTranscriptVersions extends Command
{
    protected $signature = 'transcripts:prune-versions';

    protected $description = 'Removes the earlier transcript versions an Improve kept, 30 days after it replaced them';

    public function handle(TranscriptImprover $improver): int
    {
        $removed = $improver->prune();
        $this->info("{$removed} earlier version(s) removed.");

        return self::SUCCESS;
    }
}
