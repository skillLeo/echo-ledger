<?php

declare(strict_types=1);

namespace App\Services\Deletions;

use App\Services\Health\AlarmKind;
use App\Services\Health\ErrorAlerts;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * The list of what was deleted for good, ended or taken back, kept outside the database: one file a day (UTC) in
 * echoledger.deletions.path, one line each (DeletionLine) with the kind (DeletedKinds), the row's id, when the row was
 * made and when it went. Never a name, an address or a title. A backup holds the database as it was when it was made;
 * after it is restored, this list says what has to go again before anyone sees it (AfterRestore). DeletionCopies sends
 * it off the server.
 *
 * A line is written once the database has kept the change, by the request or command that made it: a short local append,
 * never the network. One that cannot be written is told at once (the log and ErrorAlerts) and never stops the delete.
 */
final class DeletionList
{
    /** A day's file, `20261225.jsonl`; `20261225-501.jsonl` is a second one, by an account that may not write the first. */
    public const NAME = '/^\d{8}(?:-\d{1,10})?\.jsonl$/';

    /** Notes that [$row] went (or, with [$back], that it is there again or was called off), once this is saved. */
    public static function note(string $kind, Model $row, bool $back = false): void
    {
        // Read now: the row may be changed once this is saved. One loaded with a few columns only is asked for it.
        $made = array_key_exists('created_at', $row->getAttributes()) || ! $row->exists ? $row->getAttribute('created_at')
            : $row->newQueryWithoutScopes()->whereKey($row->getKey())->first(['created_at'])?->getAttribute('created_at');
        self::noteId($kind, (string) $row->getKey(), $made instanceof DateTimeInterface ? $made->getTimestamp() : null, $back);
    }

    /**
     * As note(), for a row that is not at hand as a model: its id and when it was made. Nothing while a restored copy is
     * brought up to date (Silence): it is on the list already, with the time it was done the first time.
     */
    public static function noteId(string $kind, string $id, ?int $made = null, bool $back = false): void
    {
        if (Silence::on()) {
            return;
        }
        DB::afterCommit(static fn () => app(self::class)->write(new DeletionLine($kind, $id, $made, now()->getTimestamp(), $back)));
    }

    /** Today's file, also while nothing was deleted: a day without one is then a day that is missing. */
    public function openDay(): void
    {
        if (! $this->hasToday()) {
            self::append($this->folder().'/'.self::day(now()->getTimestamp()).'.jsonl', '');
        }
    }

    public function hasToday(): bool
    {
        return array_filter(array_keys($this->files()), fn (string $name): bool => str_starts_with($name, self::day(now()->getTimestamp()))) !== [];
    }

    /** @return array<string, string> every file of the list, oldest day first: name => path */
    public function files(): array
    {
        $files = [];
        foreach (glob($this->folder().'/*.jsonl') ?: [] as $path) {
            if (preg_match(self::NAME, basename($path)) === 1) {
                $files[basename($path)] = $path;
            }
        }
        ksort($files, SORT_STRING);

        return $files;
    }

    /** A file's lines as they are now, never half a line someone is writing. */
    public function read(string $path): string
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('The list of deletions could not be read: '.basename($path).'.');
        }
        try {
            flock($handle, LOCK_SH);

            return (string) stream_get_contents($handle);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * Adds to [$day] (Ymd) the lines of [$content] this server does not have: after a restore, what the off-site copy
     * holds, so the list here is whole again.
     */
    public function merge(string $day, string $content): int
    {
        $have = [];
        foreach ($this->files() as $name => $path) {
            if (str_starts_with($name, $day)) {
                $have += array_fill_keys(self::split($this->read($path)), true);
            }
        }
        $new = array_values(array_filter(self::split($content), fn (string $line): bool => ! isset($have[$line])));
        self::append($this->folder().'/'.$day.'.jsonl', $new === [] ? '' : implode("\n", $new)."\n");

        return count($new);
    }

    /** Lets go of the days before [$day] (Ymd). */
    public function prune(string $day): void
    {
        foreach ($this->files() as $name => $path) {
            if (substr($name, 0, 8) < $day) {
                @unlink($path);
            }
        }
    }

    /** @return list<string> the lines of [$content], as they are written */
    public static function split(string $content): array
    {
        return array_values(array_filter(explode("\n", $content), fn (string $line): bool => trim($line) !== ''));
    }

    /** The day (UTC, Ymd) a line of [$at] is kept under. */
    public static function day(int $at): string
    {
        return gmdate('Ymd', $at);
    }

    public function folder(): string
    {
        return rtrim((string) config('echoledger.deletions.path'), '/');
    }

    private function write(DeletionLine $line): void
    {
        $day = $this->folder().'/'.self::day($line->at);
        $error = null;
        // The second file: the first may belong to another account of the server (a command run as root).
        foreach ([$day.'.jsonl', $day.'-'.(function_exists('posix_geteuid') ? posix_geteuid() : getmyuid()).'.jsonl'] as $file) {
            try {
                self::append($file, $line->json()."\n");

                return;
            } catch (Throwable $e) {
                $error = $e;
            }
        }
        // The delete itself stands. What the line would have said is in the log, so it can be added by hand.
        Log::critical('A deletion could not be written to the list kept for restores: '.$line->json().' ('.$error->getMessage().')');
        ErrorAlerts::problem('deletions-write', 'A deletion was not written to the list kept for restores', [
            'After a restore from a backup it would come back. See the log for the line, and check that '.$this->folder().' can be written.',
        ], AlarmKind::Deletions, now: false);
    }

    /** Appends [$text] whole, one writer at a time; a line an earlier crash cut off is ended first. */
    private static function append(string $file, string $text): void
    {
        $folder = dirname($file);
        if (! is_dir($folder) && ! @mkdir($folder, 0700, true) && ! is_dir($folder)) {
            throw new RuntimeException('the folder could not be made');
        }
        $new = ! file_exists($file);
        $handle = @fopen($file, 'c+b');
        if ($handle === false) {
            throw new RuntimeException('the file could not be opened');
        }
        try {
            if (! flock($handle, LOCK_EX)) {
                throw new RuntimeException('the file could not be locked');
            }
            if ($new) {
                @chmod($file, 0600);
            }
            if ($text === '') {
                return;
            }
            fseek($handle, 0, SEEK_END);
            if (ftell($handle) > 0) {
                fseek($handle, -1, SEEK_END);
                $text = fgetc($handle) === "\n" ? $text : "\n".$text;
                fseek($handle, 0, SEEK_END);
            }
            if (fwrite($handle, $text) !== strlen($text) || ! fflush($handle)) {
                throw new RuntimeException('the disk took only part of it (is it full?)');
            }
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
}
