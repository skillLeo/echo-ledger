<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Backup\BackupCipher;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Opens an encrypted database backup for a restore (QA-H01, docs/ADMIN_GUIDE.md "Restore"): `db-….sql.gz.enc` in,
 * `db-….sql.gz` out, with BACKUP_ENCRYPTION_KEY from .env (on another machine, put the same key in its .env first).
 */
final class DecryptBackup extends Command
{
    protected $signature = 'echoledger:backup-decrypt
        {file : The encrypted backup (db-….sql.gz.enc)}
        {output? : Where to write the opened file (default: the same name without .enc)}';

    protected $description = 'Opens an encrypted database backup with BACKUP_ENCRYPTION_KEY';

    public function handle(): int
    {
        $cipher = BackupCipher::configured();
        if ($cipher === null) {
            $this->error('Set BACKUP_ENCRYPTION_KEY in .env to the key the backup was made with.');

            return self::FAILURE;
        }
        $file = (string) $this->argument('file');
        $output = (string) ($this->argument('output') ?: preg_replace('/\.enc$/', '', $file));
        if ($output === $file || file_exists($output)) {
            $this->error("{$output} exists already: name another file.");

            return self::FAILURE;
        }
        try {
            $cipher->decryptFile($file, $output);
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->info("Opened: {$output}");

        return self::SUCCESS;
    }
}
