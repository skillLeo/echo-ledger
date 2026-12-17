<?php

declare(strict_types=1);

namespace App\Services\Backup;

/**
 * The last backup run (QA-H01), in a small file beside the app's storage (not in the cache, which a deploy clears):
 * when it ran, whether it finished, and what it copied. /healthz reads it: "ok" within 36 hours of a finished run,
 * "waiting" before the first one, "fail" when the last finished run is older or none ever finished.
 */
final class BackupStatus
{
    public const FRESH_HOURS = 36;

    public static function path(): string
    {
        return (string) (config('echoledger.backup.status_file') ?: storage_path('app/backup-status.json'));
    }

    /** @return array<string, mixed> */
    public static function read(): array
    {
        $json = is_file(self::path()) ? json_decode((string) file_get_contents(self::path()), true) : null;

        return is_array($json) ? $json : [];
    }

    /** @param  array<string, mixed>  $run */
    public static function write(array $run): void
    {
        $previous = self::read();
        $status = [...$run, 'last_ok_at' => ($run['ok'] ?? false) ? $run['ran_at'] : ($previous['last_ok_at'] ?? null)];
        file_put_contents(self::path(), (string) json_encode($status, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX);
        @chmod(self::path(), 0600);
    }

    /** For /healthz: ok, waiting (never ran yet), fail, or off (backups turned off). */
    public static function health(): string
    {
        if (! Backups::enabled()) {
            return 'off';
        }
        $status = self::read();
        if ($status === []) {
            return 'waiting';
        }
        $ok = is_string($status['last_ok_at'] ?? null) ? strtotime($status['last_ok_at']) : false;

        return $ok !== false && now()->getTimestamp() - $ok <= self::FRESH_HOURS * 3600 ? 'ok' : 'fail';
    }
}
