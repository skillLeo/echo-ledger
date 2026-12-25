<?php

declare(strict_types=1);

namespace App\Services\Deletions;

use App\Models\CaptureSession;
use App\Models\EmailCode;
use App\Models\Recording;
use App\Services\Accounts\EverySignIn;
use App\Services\AuditLog;
use App\Services\Backup\Backups;
use App\Services\Workspaces\CurrentWorkspace;
use Closure;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Brings a database that came out of a backup up to date: what the list of deletions (DeletionList) says was deleted, ended
 * or taken back since is done again, with the app's own erasers (DeletedKinds), before anyone sees it.
 * `echoledger:after-restore` shows what due() finds and, only when it is told to, runs redo() and open().
 *
 * Only the row a line is about is touched: the database gives out numbers again that were used after the backup, so a row
 * with such a number must also have been made in the same second (isSame()).
 */
final class AfterRestore
{
    /** One deletion can make another possible (a workspace handed over, its old owner removed): so often it looks again. */
    private const ROUNDS = 3;

    private const CHUNK = 100;

    /** So many stored recordings are looked up on the server's disk. */
    private const SAMPLE = 20;

    /** Time zones differ by a multiple of this, in seconds, and by no more than the second. */
    private const ZONES = [900, 26 * 3600];

    public function __construct(
        private readonly DeletionList $list,
        private readonly DeletionCopies $copies,
        private readonly EverySignIn $signIns,
        private readonly AuditLog $audit,
    ) {}

    /**
     * The list, put together from this server's files and the off-site copy ([$folder] in its place: deletions/ downloaded
     * by hand, or with [$unsealed] the folder of another server's own list). [$keep] also writes to this server's list what
     * only that one has.
     */
    public function known(?string $folder = null, bool $unsealed = false, bool $keep = false): KnownDeletions
    {
        $sources = is_dir($this->list->folder()) ? [DeletionCopies::readFolder($this->list->folder(), unsealed: true)] : [];
        $problems = [];
        try {
            if ($folder !== null) {
                $sources[] = $away = DeletionCopies::readFolder($folder, $unsealed);
            } elseif (Backups::offsiteConfigured()) {
                $sources[] = $away = $this->copies->read();
            }
        } catch (Throwable $e) {
            $problems[] = 'The off-site copy of the list could not be read: '.mb_substr($e->getMessage(), 0, 160);
        }
        if (isset($away) && $away['files'] === [] && $away['problems'] === []) {
            $problems[] = $folder !== null ? 'There is no list in the folder given with --list.'
                : 'There is no list in the bucket. Are the BACKUP_* lines in .env those of the server that was lost?';
        }

        $written = $days = [];
        foreach ($sources as ['files' => $files, 'problems' => $unread]) {
            $problems = [...$problems, ...$unread];
            foreach ($files as $name => $content) {
                $days[] = substr($name, 0, 8);
                foreach (DeletionList::split($content) as $line) {
                    $written[$line] = true;
                }
            }
        }
        if ($keep) {
            foreach ($away['files'] ?? [] as $name => $content) {
                $this->list->merge(substr($name, 0, 8), $content);
            }
        }

        $lines = $unknown = [];
        $damaged = 0;
        $kinds = DeletedKinds::all();
        foreach (array_keys($written) as $json) {
            $line = DeletionLine::parse((string) $json);
            if ($line === null) {
                $damaged++;
            } elseif (! isset($kinds[$line->kind])) {
                $unknown[$line->kind] = ($unknown[$line->kind] ?? 0) + 1;
            } else {
                $lines[] = $line;
            }
        }
        if ($damaged > 0) {
            $problems[] = "Lines of the list that cannot be read: {$damaged}.";
        }
        foreach ($unknown as $kind => $count) {
            $problems[] = "Lines of a kind this version of the app does not know ({$kind}): {$count}. A newer version wrote them.";
        }
        // Stable: lines of the same second stay as they were written.
        usort($lines, static fn (DeletionLine $a, DeletionLine $b): int => $a->at <=> $b->at);
        $days = array_values(array_unique($days));
        sort($days, SORT_STRING);

        return new KnownDeletions($lines, $days, $problems);
    }

    /**
     * What the lines ask of this database, in the order it was done the first time. Of several lines about one row that say
     * the same kind of thing only the last counts (in Trash, out again, then gone).
     *
     * @param  list<DeletionLine>  $lines  oldest first
     * @return list<DueDeletion>
     */
    public function due(array $lines): array
    {
        return CurrentWorkspace::bypass(static fn (): array => self::compare($lines));
    }

    /**
     * @param  list<DeletionLine>  $lines
     * @return list<DueDeletion>
     */
    private static function compare(array $lines): array
    {
        $kinds = DeletedKinds::all();
        $numbered = array_map(static fn (DeletedKind $kind): bool => (new $kind->model)->getIncrementing(), $kinds);
        $last = [];
        foreach ($lines as $i => $line) {
            $kind = $kinds[$line->kind];
            $last[($kind->group ?? $kind->key).' '.$line->id.($numbered[$line->kind] ? ' '.$line->made : '')] = $i;
        }
        $byKind = [];
        foreach ($last as $i) {
            $byKind[$lines[$i]->kind][$i] = $lines[$i];
        }

        $due = [];
        foreach ($byKind as $key => $some) {
            foreach (array_chunk($some, self::CHUNK, true) as $chunk) {
                $rows = (new $kinds[$key]->model)->newQueryWithoutScopes()
                    ->whereKey(array_values(array_unique(array_map(static fn (DeletionLine $line): string => $line->id, $chunk))))->get()->keyBy(static fn (Model $row): string => (string) $row->getKey());
                foreach ($chunk as $i => $line) {
                    $row = $rows->get($line->id);
                    $step = $kinds[$key]->step($line);
                    if ($row !== null && $step !== null && self::isSame($row, $line) && $step->isDue($row, $line)) {
                        $due[$i] = new DueDeletion($kinds[$key], $line, $step);
                    }
                }
            }
        }
        ksort($due);

        return array_values($due);
    }

    /**
     * Does them again, oldest first: a workspace handed over and then its old owner's account deleted end as they did the
     * first time. Nobody is written to meanwhile (Silence).
     *
     * @param  list<DeletionLine>  $lines  oldest first
     * @return array{done: array<string, int>, left: list<DueDeletion>, errors: int} how many of each, and what is still there
     */
    public function redo(array $lines): array
    {
        return $this->quietly(function () use ($lines): array {
            [$done, $errors] = [[], 0];
            for ($round = 1; $round <= self::ROUNDS; $round++) {
                $before = array_sum($done);
                foreach ($this->due($lines) as $due) {
                    try {
                        // Read again: what went before may have changed it, or taken it with it.
                        $row = (new $due->kind->model)->newQueryWithoutScopes()->find($due->line->id);
                        if ($row !== null && self::isSame($row, $due->line) && $due->step->isDue($row, $due->line)) {
                            $due->step->run($row, $due->line);
                            $done[$due->step->label] = ($done[$due->step->label] ?? 0) + 1;
                        }
                    } catch (Throwable $e) {
                        report($e);
                        $errors++;
                    }
                }
                if (array_sum($done) === $before) {
                    break;
                }
            }

            return ['done' => $done, 'errors' => $errors, 'left' => $this->due($lines)];
        });
    }

    /**
     * How many rows have a number of the list, and were made at another time than it says by as much as time zones differ:
     * the copy comes from a database server with another one, and no line finds its row. 0 as soon as one fits. A number
     * that was only given out again does not count.
     *
     * @param  list<DeletionLine>  $lines
     */
    public function shifted(array $lines): int
    {
        return CurrentWorkspace::bypass(static function () use ($lines): int {
            $kinds = array_filter(DeletedKinds::all(), static fn (DeletedKind $kind): bool => (new $kind->model)->getIncrementing());
            [$made, $shifted] = [[], 0];
            foreach ($lines as $line) {
                if ($line->made !== null && isset($kinds[$line->kind])) {
                    $made[$line->kind][$line->id][] = $line->made;
                }
            }
            foreach ($made as $kind => $numbers) {
                foreach (array_chunk($numbers, self::CHUNK, true) as $some) {
                    foreach ((new $kinds[$kind]->model)->newQueryWithoutScopes()->whereKey(array_keys($some))->get() as $row) {
                        $at = $row->getAttribute('created_at');
                        $apart = $at instanceof DateTimeInterface ? array_map(static fn (int $line): int => abs($at->getTimestamp() - $line), $some[$row->getKey()]) : [];
                        if (in_array(0, $apart, true)) {
                            return 0;
                        }
                        $shifted += array_filter($apart, static fn (int $by): bool => $by % self::ZONES[0] === 0 && $by <= self::ZONES[1]) === [] ? 0 : 1;
                    }
                }
            }

            return $shifted;
        });
    }

    /**
     * Opens the site: everyone signs in again (the copy knows sign-ins that were ended since, and links and codes that were
     * used since; some codes are in the cache, which can be a table of the copy), what waited in the copy's queue is dropped
     * (it was sent or done the first time), and the mark goes. Returns what was signed out.
     */
    public function open(string $summary): string
    {
        return $this->quietly(function () use ($summary): string {
            $signedOut = $this->signIns->end();
            DB::table((string) config('auth.passwords.users.table'))->delete();
            DB::table((new EmailCode)->getTable())->delete();
            foreach (array_filter((array) config('queue.connections'), static fn (mixed $queue): bool => is_array($queue) && ($queue['driver'] ?? null) === 'database') as $queue) {
                DB::connection($queue['connection'] ?? null)->table((string) $queue['table'])->delete();
            }
            Cache::flush();
            $this->audit->record('restored_backup_opened', null, null, $summary);
            RestoredCopy::clear();

            return $signedOut;
        });
    }

    /**
     * On the running site: what the list says is gone and is in the database all the same. It was brought back by hand
     * from a backup; keepBroughtBack() notes that, so a later restore does not delete it again.
     *
     * @return list<DueDeletion>
     */
    public function broughtBack(KnownDeletions $known): array
    {
        return array_values(array_filter($this->due($known->lines),
            static fn (DueDeletion $due): bool => ! $due->line->back && $due->kind->gone));
    }

    /** @param  list<DueDeletion>  $there */
    public function keepBroughtBack(array $there): void
    {
        foreach ($there as $due) {
            DeletionList::noteId($due->kind->key, $due->line->id, $due->line->made, back: true);
        }
    }

    /**
     * Looks up some of the recordings that stay on the server's disk: the files have to be back before anything is deleted,
     * or those of a deleted recording would come after it and stay.
     *
     * @param  list<DueDeletion>  $due
     * @return array{looked: int, missing: int}
     */
    public function files(array $due): array
    {
        $ids = static fn (string ...$kinds): array => array_map(static fn (DueDeletion $d): string => $d->line->id,
            array_values(array_filter($due, static fn (DueDeletion $d): bool => in_array($d->kind->key, $kinds, true))));
        $paths = Recording::query()->whereNotNull('stored_path')->whereIn('capture_session_id', CaptureSession::acrossPeople()->withTrashed()
            ->whereNull('media_erased_at')->whereNotIn('id', $ids('recording', 'audio'))
            ->whereNotIn('user_id', $ids('account'))->whereNotIn('workspace_id', $ids('workspace'))->select('id'))
            ->inRandomOrder()->limit(self::SAMPLE)->pluck('stored_path');

        return ['looked' => $paths->count(), 'missing' => $paths->reject(static fn (string $path): bool => Storage::disk('recordings')->exists($path))->count()];
    }

    /** Whether [$row] is the one [$line] was written about. An id made of letters and digits (ULID) is never given out twice. */
    private static function isSame(Model $row, DeletionLine $line): bool
    {
        if (! $row->getIncrementing()) {
            return true;
        }
        $made = $row->getAttribute('created_at');
        $made = $made instanceof DateTimeInterface ? $made->getTimestamp() : null;

        return $line->made !== null ? $made === $line->made : ($made === null || $made <= $line->at);
    }

    /**
     * For everyone's rows, and without a word to anyone.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    private function quietly(Closure $work): mixed
    {
        return Silence::during(static fn (): mixed => CurrentWorkspace::bypass($work));
    }
}
