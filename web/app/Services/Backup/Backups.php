<?php

declare(strict_types=1);

namespace App\Services\Backup;

use App\Models\ClientAgreementFile;
use App\Models\RequestUpload;
use App\Services\Deletions\DeletionCopies;
use App\Services\Madad\PageFiles;
use App\Services\SettingsRepository;
use App\Services\Storage\RecordingFiles;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemOperator;
use RuntimeException;
use Throwable;

/**
 * The nightly backup (QA-H01, `echoledger:backup`, docs/ADMIN_GUIDE.md "Backups"):
 *
 * - the database, gzipped (encrypted with BACKUP_ENCRYPTION_KEY when set), kept on this server under BACKUP_LOCAL_PATH
 *   (the newest BACKUP_LOCAL_KEEP, 7 unless changed; 0 turns the local copy off);
 * - off the server, when a target is set (BACKUP_S3_* for any S3-compatible bucket: Cloudflare R2, Backblaze B2,
 *   Wasabi, Amazon S3; or BACKUP_DISK, a disk of config/filesystems.php): the same database file, which must be
 *   encrypted to go there, kept ECHOLEDGER_BACKUP_DAYS (30), and a copy of every stored file of the recordings disk
 *   (recordings, screens, project files, payment receipts), which are encrypted already: only the folders known to
 *   hold sealed files, never upload parts (plaintext until the file is whole), exports or temp files. Each run
 *   copies only what is new or changed; what was erased here moves in the copy to removed/<date>/ and goes after
 *   the backup days, so an erased recording leaves the backup within 30 days, and one erased by mistake can still be
 *   brought back until then.
 *
 * No target set: only the local database copy. A run that fails says why, is logged, and alerts (ErrorAlerts).
 *
 * What is deleted after a backup is kept in a list of its own (Deletions\DeletionList), beside the database and in the same
 * bucket: a finished run lets go of the days older than every backup file.
 */
final class Backups
{
    /**
     * Only these folders are copied, and in them only sealed files (.elr, RecordingCipher): recordings, screens,
     * project files, payment receipts, profile pictures, the Call Assistant's saved documents (assist-library/) and
     * prep files (assist-prep/), what a request message keeps itself (HELD), and what somebody added to their answer on a
     * page after a call (page-files/). Anything else on the disk (upload parts
     * of the apps and of request links, plaintext until the whole file is in; account exports; temp files; a folder a
     * later version adds) stays here.
     */
    private const ENCRYPTED_FOLDERS = ['files/', 'screens/', 'client-files/', 'payment-proofs/', 'avatars/', 'assist-library/', 'assist-prep/', self::HELD, PageFiles::FOLDER];

    /**
     * The files of request messages that are in no project. Copied once the message is sent: one that its sender picked
     * and never sent is erased within a day and does not leave the server.
     */
    private const HELD = 'request-held/';

    /** A run removes no more than this share of the copy (and at least this many files) at once: a listing that came back short never empties the backup. */
    private const MAX_REMOVE_SHARE = 0.2;

    private const MAX_REMOVE_FLOOR = 50;

    public function __construct(private readonly DatabaseDumper $dumper) {}

    public static function enabled(): bool
    {
        return (int) config('echoledger.backup.local_keep', 7) > 0 || self::offsiteConfigured();
    }

    public static function offsiteConfigured(): bool
    {
        return filled(config('echoledger.backup.disk')) || filled(config('echoledger.backup.s3.bucket'));
    }

    /**
     * One run. [$recordings] false copies only the database.
     *
     * @return array{ok: bool, ran_at: string, database: string|null, database_bytes: int, encrypted: bool, offsite: bool,
     *     copied: int, copied_bytes: int, removed: int, kept_back: int, errors: list<string>, notes: list<string>}
     */
    public function run(bool $recordings = true): array
    {
        $report = ['ok' => false, 'ran_at' => now()->toIso8601String(), 'database' => null, 'database_bytes' => 0, 'encrypted' => false,
            'offsite' => self::offsiteConfigured(), 'copied' => 0, 'copied_bytes' => 0, 'removed' => 0, 'kept_back' => 0, 'errors' => [], 'notes' => []];
        $offsite = null;
        if ($report['offsite']) {
            try {
                $offsite = $this->offsite();
            } catch (Throwable $e) {
                $report['errors'][] = 'The off-site target could not be opened: '.self::short($e);
            }
        }

        $this->database($report, $offsite);
        if ($recordings && $offsite !== null) {
            $this->files($report, $offsite, self::prefix());
        }
        if ($recordings && (bool) config('echoledger.backup.local_recordings', false) && (int) config('echoledger.backup.local_keep', 7) > 0) {
            $this->files($report, $this->local(), '');
        }
        if (! $report['offsite']) {
            $report['notes'][] = 'No off-site target is set: the database copy stays on this server only.';
        }

        $report['ok'] = $report['errors'] === [];
        if ($report['ok']) {
            $this->pruneDeletions($report, $offsite);
        }
        BackupStatus::write($report);

        return $report;
    }

    /**
     * Writes, reads and removes a small file on the off-site target, for `echoledger:backup --check`.
     *
     * @return string|null what went wrong, or null when the target works
     */
    public function check(): ?string
    {
        if (! self::offsiteConfigured()) {
            return 'No off-site target is set (BACKUP_S3_BUCKET or BACKUP_DISK).';
        }
        try {
            $disk = $this->offsite();
            $path = self::prefix().'check/'.bin2hex(random_bytes(8)).'.txt';
            $disk->put($path, 'echoledger backup check');
            $read = $disk->get($path);
            $disk->delete($path);

            return $read === 'echoledger backup check' ? null : 'The file read back was different.';
        } catch (Throwable $e) {
            return self::short($e);
        }
    }

    /** @param  array<string, mixed>  $report */
    private function database(array &$report, ?Filesystem $offsite): void
    {
        $dir = (string) config('echoledger.tmp_dir');
        if (! is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        $plain = RecordingFiles::tempPath('db-backup');
        $sealed = $plain.'.enc';
        try {
            if (app(SettingsRepository::class)->restoredCopy()) {
                // Its own mark would be in the middle of the new file, and say the import is whole before it is.
                throw new RuntimeException('this database was restored from a backup and is not open yet. Run `php artisan echoledger:after-restore` first.');
            }
            // The time in its name is the time before it: the copy holds the database as it was then, or a little later.
            $started = now()->utc();
            $report['database_bytes'] = $this->dumper->dump($plain);
            $cipher = BackupCipher::configured();
            $name = 'db-'.$started->format('Ymd-His').'.sql.gz';
            $file = $plain;
            if ($cipher !== null) {
                $cipher->encryptFile($plain, $sealed);
                $name .= '.enc';
                $file = $sealed;
                $report['encrypted'] = true;
            } elseif (filled(config('echoledger.backup.key'))) {
                $report['errors'][] = 'BACKUP_ENCRYPTION_KEY is not 32 bytes in base64: the database copy was not encrypted.';
            }
            $report['database'] = $name;

            if ((int) config('echoledger.backup.local_keep', 7) > 0) {
                $local = $this->local();
                self::upload($local, $file, 'db/'.$name);
                // Readable by the server's own user only, like .env.
                @chmod(rtrim((string) config('echoledger.backup.local_path'), '/').'/db/'.$name, 0600);
                $this->keepNewest($local, 'db/', (int) config('echoledger.backup.local_keep', 7));
            }
            if ($offsite !== null) {
                if ($cipher === null) {
                    // The database has every account's details: it never leaves the server unencrypted.
                    $report['errors'][] = 'Set BACKUP_ENCRYPTION_KEY: the database is copied off the server only encrypted.';
                } else {
                    self::upload($offsite, $file, self::prefix().'db/'.$name);
                    $this->keepDays($offsite, self::prefix().'db/', max(1, (int) config('echoledger.backup.keep_days', 30)));
                }
            }
        } catch (Throwable $e) {
            $report['errors'][] = 'The database backup failed: '.self::short($e);
        } finally {
            @unlink($plain);
            @unlink($sealed);
        }
    }

    /**
     * Copies every stored file that the target lacks or holds at another size into [$base]recordings/, then moves what
     * is no longer stored here to [$base]removed/<date>/recordings/. [$base] is the target's own folder: BACKUP_PREFIX
     * in the bucket, none on this server's backup path.
     *
     * @param  array<string, mixed>  $report
     */
    private function files(array &$report, Filesystem $target, string $base): void
    {
        $prefix = $base.'recordings/';
        $source = app(RecordingFiles::class)->disk();
        try {
            $have = [];
            foreach (self::driver($target)->listContents(rtrim($prefix, '/'), true) as $item) {
                if ($item instanceof FileAttributes) {
                    $have[substr($item->path(), strlen($prefix))] = (int) $item->fileSize();
                }
            }
            $seen = [];
            $sent = $answered = null;
            foreach (self::driver($source)->listContents('', true) as $item) {
                if (! $item instanceof FileAttributes || self::skipped($item->path())) {
                    continue;
                }
                $path = $item->path();
                if (str_starts_with($path, self::HELD)) {
                    $sent ??= RequestUpload::query()->whereNotNull('request_submission_id')->whereNotNull('path')->pluck('path')->flip();
                    if (! $sent->has($path)) {
                        continue;
                    }
                }
                // The same for a file on a page after a call: one that was picked and never sent stays here.
                if (str_starts_with($path, PageFiles::FOLDER)) {
                    $answered ??= ClientAgreementFile::acrossPeople()->whereNotNull('press')->whereNotNull('path')->pluck('path')->flip();
                    if (! $answered->has($path)) {
                        continue;
                    }
                }
                $seen[$path] = true;
                if (($have[$path] ?? null) === (int) $item->fileSize()) {
                    continue;
                }
                $stream = $source->readStream($path);
                if (! is_resource($stream)) {
                    throw new RuntimeException("{$path} could not be read.");
                }
                // Neither the server's disk nor the bucket closes the stream it reads: it is closed here.
                try {
                    $target->writeStream($prefix.$path, $stream);
                } finally {
                    fclose($stream);
                }
                $report['copied']++;
                $report['copied_bytes'] += (int) $item->fileSize();
            }

            $gone = array_keys(array_diff_key($have, $seen));
            $limit = max(self::MAX_REMOVE_FLOOR, (int) floor(count($have) * self::MAX_REMOVE_SHARE));
            if ($gone !== [] && ($seen === [] || count($gone) > $limit)) {
                $report['kept_back'] += count($gone);
                $report['errors'][] = count($gone).' files are in the backup but no longer here: more than a run removes at once, so they were kept. If they were really erased, run `php artisan echoledger:backup --allow-removals` once.';

                if (! (bool) config('echoledger.backup.allow_removals', false)) {
                    return;
                }
                array_pop($report['errors']);
                $report['kept_back'] -= count($gone);
            }
            // Not deleted at once: kept under removed/<date>/ for the backup days, so a file erased here by mistake
            // (a bad command, a fault) can still be brought back, on storage with or without versions.
            $removed = $base.'removed/'.now()->utc()->format('Ymd').'/recordings/';
            foreach ($gone as $path) {
                $target->move($prefix.$path, $removed.$path);
                $report['removed']++;
            }
            $this->pruneRemoved($target, $base);
        } catch (Throwable $e) {
            $report['errors'][] = 'Copying the stored files failed: '.self::short($e);
        }
    }

    /** Lets go of the files kept under removed/<date>/ once their date is older than the backup days. */
    private function pruneRemoved(Filesystem $target, string $base): void
    {
        $cutoff = now()->utc()->subDays(max(1, (int) config('echoledger.backup.keep_days', 30)))->format('Ymd');
        foreach ($target->directories($base.'removed') as $folder) {
            if (preg_match('/^\d{8}$/', basename($folder)) === 1 && basename($folder) < $cutoff) {
                $target->deleteDirectory($folder);
            }
        }
    }

    /**
     * Lets go of the days of the list of deletions (Deletions\DeletionList) that no backup needs any more: past their own
     * days, and older than every database file still here or off the server.
     *
     * @param  array<string, mixed>  $report
     */
    private function pruneDeletions(array &$report, ?Filesystem $offsite): void
    {
        try {
            $oldest = [now()->utc()->subDays(max(1, (int) config('echoledger.deletions.keep_days', 60)))->format('Ymd')];
            $here = is_dir((string) config('echoledger.backup.local_path')) ? $this->local() : null;
            foreach ([[$here, 'db'], [$offsite, self::prefix().'db']] as [$disk, $folder]) {
                foreach ($disk?->files($folder) ?? [] as $file) {
                    if (preg_match('/^db-(\d{8})-\d{6}\./', basename($file), $m) === 1) {
                        // The day before too: what was deleted minutes before a backup may still be in it.
                        $oldest[] = Carbon::createFromFormat('!Ymd', $m[1], 'UTC')->subDay()->format('Ymd');
                    }
                }
            }
            app(DeletionCopies::class)->prune(min($oldest));
        } catch (Throwable $e) {
            // Nothing is lost: the days are kept longer than they need to be, and the next run lets go of them.
            $report['notes'][] = 'The old days of the list of deletions could not be removed: '.self::short($e);
        }
    }

    private static function skipped(string $path): bool
    {
        if (! str_ends_with($path, '.elr')) {
            return true;
        }
        foreach (self::ENCRYPTED_FOLDERS as $folder) {
            if (str_starts_with($path, $folder)) {
                return false;
            }
        }

        return true;
    }

    private static function upload(Filesystem $disk, string $file, string $path): void
    {
        $stream = fopen($file, 'rb');
        if ($stream === false) {
            throw new RuntimeException('The backup file could not be read.');
        }
        try {
            if (! $disk->writeStream($path, $stream)) {
                throw new RuntimeException("{$path} could not be written.");
            }
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    /** Keeps the newest [$keep] database files under [$folder] (their names sort by time). */
    private function keepNewest(Filesystem $disk, string $folder, int $keep): void
    {
        $files = array_values(array_filter($disk->files(rtrim($folder, '/')), fn (string $f): bool => str_starts_with(basename($f), 'db-')));
        rsort($files);
        foreach (array_slice($files, $keep) as $old) {
            $disk->delete($old);
        }
    }

    /** Removes database files under [$folder] older than [$days] days (by the time in their names), always keeping the newest. */
    private function keepDays(Filesystem $disk, string $folder, int $days): void
    {
        $files = array_values(array_filter($disk->files(rtrim($folder, '/')), fn (string $f): bool => str_starts_with(basename($f), 'db-')));
        rsort($files);
        $cutoff = now()->utc()->subDays($days)->format('Ymd-His');
        foreach (array_slice($files, 1) as $file) {
            if (preg_match('/^db-(\d{8}-\d{6})\./', basename($file), $m) === 1 && $m[1] < $cutoff) {
                $disk->delete($file);
            }
        }
    }

    private function local(): Filesystem
    {
        $root = (string) config('echoledger.backup.local_path');
        if (! is_dir($root)) {
            mkdir($root, 0700, true);
        }

        return Storage::build(['driver' => 'local', 'root' => $root, 'throw' => true,
            'permissions' => ['file' => ['public' => 0600, 'private' => 0600], 'dir' => ['public' => 0700, 'private' => 0700]]]);
    }

    /** The off-site target. Throws when it is not set up. */
    public function offsite(): Filesystem
    {
        $disk = trim((string) config('echoledger.backup.disk'));
        if ($disk !== '') {
            return Storage::disk($disk);
        }
        $s3 = (array) config('echoledger.backup.s3');
        foreach (['bucket', 'key', 'secret'] as $name) {
            if (trim((string) ($s3[$name] ?? '')) === '') {
                throw new RuntimeException('BACKUP_S3_'.strtoupper($name).' is not set.');
            }
        }

        return Storage::build(['driver' => 's3-compatible', 'bucket' => $s3['bucket'], 'key' => $s3['key'], 'secret' => $s3['secret'],
            'region' => filled($s3['region'] ?? null) ? $s3['region'] : 'auto', 'endpoint' => $s3['endpoint'] ?? null,
            'path_style' => (bool) ($s3['path_style'] ?? false), 'throw' => true, 'report' => false]);
    }

    /** BACKUP_PREFIX: a folder inside the bucket, so one bucket can hold more than one server's backups. */
    public static function prefix(): string
    {
        $prefix = trim((string) config('echoledger.backup.prefix'), '/');

        return $prefix === '' ? '' : $prefix.'/';
    }

    private static function driver(Filesystem $disk): FilesystemOperator
    {
        if (! $disk instanceof FilesystemAdapter) {
            throw new RuntimeException('The backup target is not a filesystem disk.');
        }

        return $disk->getDriver();
    }

    /** An error's message for the report and the alert: no address with its credentials, short. */
    private static function short(Throwable $e): string
    {
        $message = (string) preg_replace('#https?://\S+#i', '[address]', $e->getMessage());

        return mb_substr(trim($message), 0, 300) ?: $e::class;
    }
}
