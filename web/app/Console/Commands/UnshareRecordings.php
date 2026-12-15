<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Recording;
use App\Services\Storage\SharedFiles;
use Illuminate\Console\Command;
use Throwable;

/**
 * Before rolling the code back past STO-E (docs/PLAN_STORAGE.md §2): every recording that reads another's stored copy
 * of the same file gets a file of its own again, encrypted under its own id, so code that knows nothing of shared
 * files can play it. A file nobody reads any more goes. Safe to run again: what has its own file is skipped. Turn
 * sharing off first (ECHOLEDGER_DEDUPE_RECORDINGS=false), or new uploads may share again while it runs.
 */
final class UnshareRecordings extends Command
{
    protected $signature = 'recordings:unshare';

    protected $description = 'Give every recording that shares a stored file its own file again (run before rolling back past STO-E)';

    public function handle(SharedFiles $shared): int
    {
        $done = 0;
        $failed = 0;
        Recording::query()->whereNotNull('shared_file_of')->select('id')->chunkById(100, function ($rows) use ($shared, &$done, &$failed): void {
            foreach ($rows as $row) {
                $recording = Recording::query()->find($row->id);
                if ($recording === null) {
                    continue;
                }
                try {
                    $done += $shared->unshare($recording) ? 1 : 0;
                } catch (Throwable $e) {
                    report($e);
                    $failed++;
                    $this->error("Recording {$recording->id}: {$e->getMessage()}");
                }
            }
        });
        $left = Recording::query()->whereNotNull('shared_file_of')->count();
        $this->info("{$done} recordings given their own file; {$left} still share one.");

        return $failed === 0 && $left === 0 ? self::SUCCESS : self::FAILURE;
    }
}
