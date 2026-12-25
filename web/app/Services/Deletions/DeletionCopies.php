<?php

declare(strict_types=1);

namespace App\Services\Deletions;

use App\Services\Backup\BackupCipher;
use App\Services\Backup\Backups;
use App\Services\Storage\RecordingFiles;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * The list of deletions (DeletionList) off the server, in the backup bucket under deletions/: sealed with
 * BACKUP_ENCRYPTION_KEY, so whoever holds only the bucket can neither read a line nor add one, nor pass one day's file off
 * as another's. What is not sealed there is never used (open()). The scheduler asks due() every minute (this server's disk
 * only) and starts echoledger:send-deletions when something is new.
 *
 * A file is sent whole each time it grew, as a new object named by its day and what is in it
 * (`<day>.<bytes>.<checksum>.jsonl.enc`, the checksum made with the key). An older object goes only when every line of it is
 * in the one just sent: a server put back to an older disk never shortens the list, and two copies are the worst that can
 * happen. When the key or the bucket changes, everything is sealed and sent again.
 */
final class DeletionCopies
{
    /** What was sent, beside the list. */
    private const STATE = 'sent.json';

    /** Since when it could not be sent, beside the list; gone once it was. */
    private const FAILING = 'failing-since';

    private const NAME = '/^(\d{8}(?:-\d{1,10})?)\.(\d+)\.([0-9a-f]{16})\.jsonl\.enc$/';

    public function __construct(private readonly DeletionList $list, private readonly Backups $backups) {}

    /** Whether the minute's run has work: today's file is not there yet, or one grew since it was sent. Never throws. */
    public function due(): bool
    {
        try {
            return ! $this->list->hasToday() || (Backups::offsiteConfigured() && $this->waiting() !== []);
        } catch (Throwable) {
            return true; // the run says what is wrong
        }
    }

    /** Sends every file that grew since it was last sent. Returns how many went; throws when one could not. */
    public function send(): int
    {
        $sent = $this->sendWaiting();
        @unlink($this->list->folder().'/'.self::FAILING);

        return $sent;
    }

    /** After a send that failed: how many minutes it has been failing. Not to be written down here counts as long. */
    public function failingMinutes(): int
    {
        $file = $this->list->folder().'/'.self::FAILING;
        $since = (int) @file_get_contents($file);
        if ($since === 0) {
            $since = @file_put_contents($file, (string) now()->getTimestamp()) === false ? 0 : now()->getTimestamp();
        }

        return intdiv(max(0, now()->getTimestamp() - $since), 60);
    }

    private function sendWaiting(): int
    {
        $this->list->openDay();
        if (! Backups::offsiteConfigured() || ($waiting = $this->waiting()) === []) {
            return 0;
        }
        $cipher = BackupCipher::configured() ?? throw new RuntimeException('BACKUP_ENCRYPTION_KEY is not set (or is not 32 bytes in base64): the list leaves the server only encrypted.');
        $disk = $this->backups->offsite();
        $there = $disk->files(self::folder());
        [$sent, $went, $unread] = [$this->state(), 0, null];
        foreach ($waiting as $name => $path) {
            try {
                $content = $this->list->read($path);
            } catch (RuntimeException $e) {
                $unread = $e; // the other days still go

                continue;
            }
            $day = basename($name, '.jsonl');
            $object = self::folder().'/'.$day.'.'.strlen($content).'.'.self::sum($cipher, $day, $content).'.jsonl.enc';
            if (! $disk->put($object, self::seal($cipher, $content))) {
                throw new RuntimeException("{$name} could not be written off the server.");
            }
            foreach ($there as $older) {
                if ($older !== $object && str_starts_with(basename($older), substr($name, 0, 8)) && self::holds($content, $disk, $older, $cipher, $sent[$name] ?? null)) {
                    $disk->delete($older);
                }
            }
            $this->sent($name, $object, $content);
            $went++;
        }

        return $unread === null ? $went : throw $unread;
    }

    /**
     * What the off-site copy holds, opened with the key set now.
     *
     * @return array{files: array<string, string>, problems: list<string>} name => lines, and what was not used
     */
    public function read(): array
    {
        return self::open($this->backups->offsite(), self::folder(), unsealed: false);
    }

    /**
     * As read(), from a folder on this server: the bucket's deletions/ downloaded by hand. With [$unsealed] its files may
     * also be as a server writes them, not sealed: this server's own list, or another's when whoever runs it says so.
     *
     * @return array{files: array<string, string>, problems: list<string>}
     */
    public static function readFolder(string $folder, bool $unsealed = false): array
    {
        return self::open(Storage::build(['driver' => 'local', 'root' => $folder, 'throw' => true]), '', $unsealed);
    }

    /** Lets go of the days before [$day] (Ymd), here and off the server. */
    public function prune(string $day): void
    {
        $this->list->prune($day);
        if (! Backups::offsiteConfigured()) {
            return;
        }
        $disk = $this->backups->offsite();
        foreach ($disk->files(self::folder()) as $object) {
            if (preg_match(self::NAME, basename($object)) === 1 && substr(basename($object), 0, 8) < $day) {
                $disk->delete($object);
            }
        }
    }

    /**
     * A file that is not sealed could have been written by anyone, and a restore deletes what the list names: it counts
     * only where [$unsealed] says that it comes from a server's own disk.
     *
     * @return array{files: array<string, string>, problems: list<string>}
     */
    private static function open(Filesystem $disk, string $folder, bool $unsealed): array
    {
        $found = ['files' => [], 'problems' => []];
        $cipher = BackupCipher::configured();
        foreach ($disk->files($folder) as $path) {
            $name = basename($path);
            if (! str_contains($name, '.jsonl')) {
                continue;
            }
            $sealed = preg_match(self::NAME, $name, $m) === 1;
            try {
                if (! $sealed && preg_match(DeletionList::NAME, $name) !== 1) {
                    throw new RuntimeException('it is not named as the list names its files.');
                }
                if (! $sealed && ! $unsealed) {
                    throw new RuntimeException('it is not sealed, so it can be from anyone.');
                }
                $content = (string) $disk->get($path);
                if ($sealed) {
                    $cipher ??= throw new RuntimeException('BACKUP_ENCRYPTION_KEY is not set.');
                    $content = self::unseal($cipher, $content);
                    if (strlen($content) !== (int) $m[2] || ! hash_equals(self::sum($cipher, $m[1], $content), $m[3])) {
                        throw new RuntimeException('it does not hold what its name says.');
                    }
                }
                $found['files'][$name] = $content;
            } catch (Throwable $e) {
                $found['problems'][] = "{$name} was not used: ".mb_substr($e->getMessage(), 0, 160);
            }
        }

        return $found;
    }

    /**
     * Whether every line of the object [$older] is in [$content]: it is what this server sent of the same file before
     * ([$before]; so nothing has to be opened, also after the key changed), or opening it says so.
     *
     * @param  array{target: string, object: string, bytes: int, hash: string}|null  $before
     */
    private static function holds(string $content, Filesystem $disk, string $older, BackupCipher $cipher, ?array $before): bool
    {
        if (preg_match(self::NAME, basename($older)) !== 1) {
            return false;
        }
        if ($before !== null && $before['object'] === $older && $before['hash'] === hash('sha256', substr($content, 0, $before['bytes']))) {
            return true;
        }
        try {
            return array_diff(DeletionList::split(self::unseal($cipher, (string) $disk->get($older))), DeletionList::split($content)) === [];
        } catch (Throwable) {
            return false; // it stays: sealed with another key, or not to be read just now
        }
    }

    /** @return array<string, string> the files not off the server as they are now: name => path */
    private function waiting(): array
    {
        [$sent, $target] = [$this->state(), self::target()];

        return array_filter($this->list->files(), function (string $path, string $name) use ($sent, $target): bool {
            clearstatcache(true, $path);

            return ! isset($sent[$name]) || $sent[$name]['target'] !== $target || $sent[$name]['bytes'] !== @filesize($path);
        }, ARRAY_FILTER_USE_BOTH);
    }

    /** @return array<string, array{target: string, object: string, bytes: int, hash: string}> what was last sent of each file, and with which key to which bucket */
    private function state(): array
    {
        $state = json_decode((string) @file_get_contents($this->list->folder().'/'.self::STATE), true);

        return array_filter(is_array($state) ? $state : [], static fn (mixed $sent): bool => is_array($sent) && is_string($sent['target'] ?? null)
            && is_string($sent['object'] ?? null) && is_int($sent['bytes'] ?? null) && is_string($sent['hash'] ?? null));
    }

    private function sent(string $name, string $object, string $content): void
    {
        $file = $this->list->folder().'/'.self::STATE;
        $now = ['target' => self::target(), 'object' => $object, 'bytes' => strlen($content), 'hash' => hash('sha256', $content)];
        // Only files that are still there: a day pruned from the list is not remembered for ever.
        file_put_contents($file.'.new', json_encode(array_intersect_key([...$this->state(), $name => $now], $this->list->files())));
        @chmod($file.'.new', 0600);
        rename($file.'.new', $file);
    }

    /** The bucket and the key as one fingerprint: when either changes, nothing counts as sent. */
    private static function target(): string
    {
        return hash_hmac('sha256', json_encode([config('echoledger.backup.disk'), config('echoledger.backup.s3.endpoint'), config('echoledger.backup.s3.bucket'), Backups::prefix()]) ?: '',
            (string) config('echoledger.backup.key'));
    }

    private static function folder(): string
    {
        return Backups::prefix().'deletions';
    }

    /** Made with the key: it ties a file to its day, and tells whoever holds only the bucket nothing about what is in it. */
    private static function sum(BackupCipher $cipher, string $day, string $content): string
    {
        return substr($cipher->sum($day."\n".$content), 0, 16);
    }

    private static function seal(BackupCipher $cipher, string $content): string
    {
        return self::through($content, $cipher->encryptFile(...));
    }

    private static function unseal(BackupCipher $cipher, string $sealed): string
    {
        return self::through($sealed, $cipher->decryptFile(...));
    }

    /** @param  callable(string, string): void  $work  from one file into another, as BackupCipher works */
    private static function through(string $content, callable $work): string
    {
        [$from, $to] = [RecordingFiles::tempPath('deletions'), RecordingFiles::tempPath('deletions')];
        try {
            file_put_contents($from, $content);
            $work($from, $to);

            return (string) file_get_contents($to);
        } finally {
            @unlink($from);
            @unlink($to);
        }
    }
}
