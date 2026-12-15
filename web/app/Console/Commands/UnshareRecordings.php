<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Recording;
use App\Services\Storage\SharedFileMissing;
use App\Services\Storage\SharedFiles;
use Illuminate\Console\Command;
use Throwable;

/**
 * Before rolling the code back past STO-E (docs/PLAN_STORAGE.md §2): every recording that reads another's stored copy
 * of the same file gets a file of its own again, encrypted under its own id, so code that knows nothing of shared
 * files can play it. A file nobody reads any more goes. Safe to run again: what has its own file is skipped, and a file
 * a stopped run left behind is erased. Sharing must be off first (ECHOLEDGER_DEDUPE_RECORDINGS=false), or new uploads
 * share again while it runs.
 *
 * A recording whose shared file is no longer stored (lost from the disk) cannot get a copy: the run stops and says so,
 * and `--forget-missing` marks such recordings as having no audio, so the rollback can go on.
 */
final class UnshareRecordings extends Command
{
    protected $signature = 'recordings:unshare
        {--forget-missing : Mark recordings whose shared file is no longer stored as having no audio}
        {--force : Run while sharing (ECHOLEDGER_DEDUPE_RECORDINGS) is still on}';

    protected $description = 'Give every recording that shares a stored file its own file again (run before rolling back past STO-E)';

    public function handle(SharedFiles $shared): int
    {
        if (config('echoledger.dedupe_recordings', true) && ! $this->option('force')) {
            $this->error('Sharing is still on: set ECHOLEDGER_DEDUPE_RECORDINGS=false first, or new uploads share again (or pass --force).');

            return self::FAILURE;
        }
        $forgetMissing = (bool) $this->option('forget-missing');
        $swept = $shared->sweepLeftovers();
        if ($swept > 0) {
            $this->info("{$swept} files an earlier run left behind erased.");
        }
        $done = 0;
        $failed = 0;
        $missing = 0;
        Recording::query()->whereNotNull('shared_file_of')->select('id')->chunkById(100, function ($rows) use ($shared, $forgetMissing, &$done, &$failed, &$missing): void {
            foreach ($rows as $row) {
                $recording = Recording::query()->find($row->id);
                if ($recording === null) {
                    continue;
                }
                try {
                    $done += $shared->unshare($recording, $forgetMissing) ? 1 : 0;
                } catch (SharedFileMissing $e) {
                    $missing++;
                    $this->warn($e->getMessage());
                } catch (Throwable $e) {
                    report($e);
                    $failed++;
                    $this->error("Recording {$recording->id}: {$e->getMessage()}");
                }
            }
        });
        $left = Recording::query()->whereNotNull('shared_file_of')->count();
        $this->info("{$done} recordings given their own file; {$left} still share one.");
        if ($missing > 0) {
            $this->warn("{$missing} recordings read a file that is no longer stored, so their audio is lost already. Run `php artisan recordings:unshare --forget-missing` to mark them as having no audio, then roll back.");
        }

        return $failed === 0 && $left === 0 ? self::SUCCESS : self::FAILURE;
    }
}
