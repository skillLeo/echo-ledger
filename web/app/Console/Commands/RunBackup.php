<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Backup\Backups;
use App\Services\Health\AlarmKind;
use App\Services\Health\ErrorAlerts;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Number;

/**
 * The nightly backup (QA-H01): the database, and with an off-site target the stored recordings too (Backups). The
 * scheduler runs it at 02:00 Pakistan time. A run that fails exits 1, writes one critical log line and alerts
 * (ErrorAlerts); `--check` only tries the off-site target.
 */
final class RunBackup extends Command
{
    protected $signature = 'echoledger:backup
        {--database-only : Copy only the database, not the recordings}
        {--check : Only check that the off-site target takes, returns and removes a small file}
        {--allow-removals : Remove from the off-site copy every file erased here, even when that is many at once}';

    protected $description = 'Backs up the database and, to the off-site target, the stored recordings';

    public function handle(Backups $backups): int
    {
        if ($this->option('check')) {
            $problem = $backups->check();
            $problem === null ? $this->info('The off-site target works.') : $this->error($problem);

            return $problem === null ? self::SUCCESS : self::FAILURE;
        }
        if (! Backups::enabled()) {
            $this->warn('Backups are off: BACKUP_LOCAL_KEEP is 0 and no off-site target is set.');

            return self::SUCCESS;
        }
        if ($this->option('allow-removals')) {
            config(['echoledger.backup.allow_removals' => true]);
        }

        $report = $backups->run(! $this->option('database-only'));
        if ($report['database'] !== null) {
            $this->line('Database: '.$report['database'].' ('.Number::fileSize($report['database_bytes']).' before encryption'.($report['encrypted'] ? ', encrypted' : ', not encrypted').').');
        }
        if ($report['offsite']) {
            $this->line("Recordings: {$report['copied']} copied (".Number::fileSize($report['copied_bytes'])."), {$report['removed']} removed from the copy.");
        }
        foreach ($report['notes'] as $note) {
            $this->warn($note);
        }
        if ($report['ok']) {
            $this->info('Backup finished.');
            // A run of the database alone says nothing about the recordings, which may be what could not be copied.
            if (! $this->option('database-only')) {
                ErrorAlerts::over('backup');
            }

            return self::SUCCESS;
        }
        foreach ($report['errors'] as $error) {
            $this->error($error);
        }
        Log::critical('The backup did not finish: '.implode(' ', $report['errors']));
        ErrorAlerts::problem('backup', 'The backup did not finish', $report['errors'], AlarmKind::Backup);

        return self::FAILURE;
    }
}
