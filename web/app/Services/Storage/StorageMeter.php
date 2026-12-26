<?php

declare(strict_types=1);

namespace App\Services\Storage;

use App\Models\CaptureSession;
use App\Models\ClientAgreementFile;
use App\Models\ClientFile;
use App\Models\Recording;
use App\Models\Screen;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * What each person's storage holds (STO-B, docs/PLAN_STORAGE.md §2): the stored audio of their recordings (imports
 * included), their screen moments, their project files, and Trash (deleted recordings whose audio and screens are not
 * erased yet, and audio sent to Trash on its own). A recording counts for the person who made it only: sharing it
 * copies nothing, and a copy someone saves is theirs.
 *
 * `users.used_bytes` is the counter: counted again for the person on every upload and delete (the model events below
 * and the bulk deletes that call touchSession()), so it is right at once and never adds a delete twice. The nightly
 * `storage:recount` counts every person again and logs any drift it corrects (no names, no content). Counted from the
 * rows' stored sizes, which are measured from the encrypted files when they are written.
 */
final class StorageMeter
{
    public const PARTS = ['audio', 'screens', 'files', 'trash'];

    /** How often a count starts again when the database asks for it (two that wait for each other). */
    private const ATTEMPTS = 3;

    /** Hooks the events. Called once at boot. */
    public static function listen(): void
    {
        $meter = fn (): self => app(self::class);
        Recording::created(fn (Recording $r) => $r->stored_path === null || $meter()->touchSession($r->capture_session_id));
        Recording::updated(fn (Recording $r) => ! $r->wasChanged(['stored_path', 'stored_size_bytes']) || $meter()->touchSession($r->capture_session_id));
        Recording::deleted(fn (Recording $r) => $meter()->touchSession($r->capture_session_id));
        Screen::created(fn (Screen $s) => $meter()->touchSession($s->capture_session_id));
        Screen::deleted(fn (Screen $s) => $meter()->touchSession($s->capture_session_id));
        ClientFile::created(fn (ClientFile $f) => $meter()->refresh((int) $f->user_id));
        ClientFile::updated(fn (ClientFile $f) => ! $f->wasChanged('size_bytes') || $meter()->refresh((int) $f->user_id));
        ClientFile::deleted(fn (ClientFile $f) => $meter()->refresh((int) $f->user_id));
        ClientAgreementFile::created(fn (ClientAgreementFile $f) => $meter()->refresh($f->user_id));
        ClientAgreementFile::deleted(fn (ClientAgreementFile $f) => $meter()->refresh($f->user_id));
        // A recording erased with its rows (the database removes them without events) or given to someone else.
        CaptureSession::forceDeleted(fn (CaptureSession $s) => $meter()->refresh((int) $s->user_id));
        // To Trash: a file another recording still in use reads is counted there, not as Trash (STO-E).
        CaptureSession::softDeleted(fn (CaptureSession $s) => app(SharedFiles::class)->handToLive($s));
        CaptureSession::updated(function (CaptureSession $s) use ($meter): void {
            if ($s->wasChanged('user_id')) {
                $meter()->refresh((int) $s->getOriginal('user_id'));
                $meter()->refresh((int) $s->user_id);
            }
        });
    }

    /**
     * The person's storage now, by part, from the rows.
     *
     * @return array{audio: int, screens: int, files: int, trash: int, total: int}
     */
    public function count(int $userId): array
    {
        $audio = DB::table('recordings as r')->join('capture_sessions as s', 's.id', '=', 'r.capture_session_id')
            ->where('s.user_id', $userId)->whereNotNull('r.stored_path')
            ->selectRaw('COALESCE(SUM(CASE WHEN s.deleted_at IS NULL AND s.audio_deleted_at IS NULL THEN COALESCE(r.stored_size_bytes, 0) ELSE 0 END), 0) AS live')
            ->selectRaw('COALESCE(SUM(CASE WHEN s.deleted_at IS NULL AND s.audio_deleted_at IS NULL THEN 0 ELSE COALESCE(r.stored_size_bytes, 0) END), 0) AS trash')
            ->first();
        $screens = DB::table('screens as c')->join('capture_sessions as s', 's.id', '=', 'c.capture_session_id')
            ->where('s.user_id', $userId)
            ->selectRaw('COALESCE(SUM(CASE WHEN s.deleted_at IS NULL THEN COALESCE(c.stored_bytes, c.bytes, 0) ELSE 0 END), 0) AS live')
            ->selectRaw('COALESCE(SUM(CASE WHEN s.deleted_at IS NULL THEN 0 ELSE COALESCE(c.stored_bytes, c.bytes, 0) END), 0) AS trash')
            ->first();
        // Project files, and since 1.9.0-t Get ready's stored originals (prep files and saved CVs; not yet there while
        // older migrations recount).
        $files = (int) DB::table('client_files')->where('user_id', $userId)->sum('size_bytes');
        // The newest of these tables: where it is, the others are too, and nothing more is asked than before there were pages after a call.
        $isWhole = Schema::hasTable('client_agreement_files');
        // Since 2.0.0-cc: files sent through the person's request links and kept with their submission (not yet filed,
        // or no project to file them in).
        if ($isWhole || Schema::hasTable('request_submissions')) {
            $files += (int) DB::table('request_uploads as u')->join('request_submissions as m', 'm.id', '=', 'u.request_submission_id')
                ->where('m.user_id', $userId)->whereNotNull('u.path')->sum('u.size_bytes');
        }
        // What the other person added to their changes on a page after a call, from the moment it begins to come.
        if ($isWhole) {
            $files += (int) DB::table('client_agreement_files')->where('user_id', $userId)->sum('size_bytes');
        }
        if ($isWhole || Schema::hasTable('assist_library_files')) {
            $files += (int) DB::table('assist_prep_items')->where('user_id', $userId)->whereNotNull('path')->sum('size_bytes')
                + (int) DB::table('assist_library_files')->where('user_id', $userId)->whereNotNull('path')->sum('size_bytes');
        }

        $parts = [
            'audio' => (int) ($audio->live ?? 0),
            'screens' => (int) ($screens->live ?? 0),
            'files' => $files,
            'trash' => (int) ($audio->trash ?? 0) + (int) ($screens->trash ?? 0),
        ];

        return [...$parts, 'total' => array_sum($parts)];
    }

    /**
     * Counts the person again and keeps the counter; a level that went down is cleared at once (StorageAlerts). Never
     * throws: an upload or a delete must not fail because counting did; the nightly recount catches up.
     *
     * Inside a transaction the count waits until that one is saved (the answer is 0 then): what it reads is as old as the
     * transaction, so the counter would lose what another upload or delete of the person has saved since.
     */
    public function refresh(int $userId): int
    {
        $total = 0;
        DB::afterCommit(function () use ($userId, &$total): void {
            try {
                // One count of a person after the other, each of what is saved by then: an older one never comes last.
                $total = DB::transaction(function () use ($userId): int {
                    DB::table('users')->where('id', $userId)->lockForUpdate()->value('id');
                    $total = $this->count($userId)['total'];
                    DB::table('users')->where('id', $userId)->update(['used_bytes' => $total, 'storage_counted_at' => now()]);

                    return $total;
                }, self::ATTEMPTS);
                if (app()->bound(StorageBanners::class)) {
                    app(StorageBanners::class)->forget();
                }
                app(StorageAlerts::class)->settle($userId);
            } catch (Throwable $e) {
                report($e);
            }
        });

        return $total;
    }

    /**
     * Brings the counter up to date now, for a limit checked in the caller's transaction: the person's row stays locked until
     * that one ends, so two that add files at once are checked one after the other, each with the other's files counted.
     * The caller has read nothing but locked rows before.
     */
    public function settleLocked(int $userId): void
    {
        DB::table('users')->where('id', $userId)->lockForUpdate()->value('id');
        DB::table('users')->where('id', $userId)->update(['used_bytes' => $this->count($userId)['total'], 'storage_counted_at' => now()]);
    }

    /** A recording's audio or screens changed: its size, then its maker's counter; after the commit, as refresh(). */
    public function touchSession(string $sessionId): void
    {
        DB::afterCommit(function () use ($sessionId): void {
            try {
                $userId = DB::transaction(function () use ($sessionId): ?int {
                    $userId = DB::table('capture_sessions')->where('id', $sessionId)->lockForUpdate()->value('user_id');
                    if ($userId === null) {
                        return null;
                    }
                    $size = (int) DB::table('recordings')->where('capture_session_id', $sessionId)->whereNotNull('stored_path')->sum(DB::raw('COALESCE(stored_size_bytes, 0)'))
                        + (int) DB::table('screens')->where('capture_session_id', $sessionId)->sum(DB::raw('COALESCE(stored_bytes, bytes, 0)'));
                    DB::table('capture_sessions')->where('id', $sessionId)->update(['size_bytes' => $size]);

                    return (int) $userId;
                }, self::ATTEMPTS);
                if ($userId !== null) {
                    $this->refresh($userId);
                }
            } catch (Throwable $e) {
                report($e);
            }
        });
    }

    /**
     * The nightly recount: every recording's size and every person's counter from the rows, correcting and logging what
     * drifted (the person's id and the two numbers only). A person who looks drifted is counted once more on their own
     * and written only if the counter is still what was read: an upload or delete landing meanwhile has counted them
     * already, and is never overwritten. [$log] false (the first count, when the counter is new) logs nothing.
     *
     * @return array{people: int, corrected: int, drift: list<array{user_id: int, was: int, now: int}>}
     */
    public function recountAll(bool $log = true): array
    {
        // Not there yet while the older migration that adds the counters makes the first count.
        if (Schema::hasColumn('recordings', 'shared_file_of')) {
            $this->recarrySharedFiles();
            $this->handSharedFilesToLive();
        }
        $this->recountSessions();
        $totals = $this->totalsByPerson();
        $people = 0;
        $drift = [];
        DB::table('users')->orderBy('id')->select(['id', 'used_bytes'])->chunkById(500, function ($users) use ($totals, &$people, &$drift): void {
            foreach ($users as $user) {
                $people++;
                $was = (int) $user->used_bytes;
                if ($was === ($totals[(int) $user->id] ?? 0)) {
                    continue;
                }
                $now = $this->count((int) $user->id)['total'];
                if ($now !== $was && DB::table('users')->where('id', $user->id)->where('used_bytes', $was)->update(['used_bytes' => $now]) === 1) {
                    $drift[] = ['user_id' => (int) $user->id, 'was' => $was, 'now' => $now];
                }
            }
        });
        DB::table('users')->update(['storage_counted_at' => now()]);
        if ($log) {
            foreach ($drift as $row) {
                Log::warning('Storage counter drifted and was corrected', $row);
            }
        }

        return ['people' => $people, 'corrected' => count($drift), 'drift' => $drift];
    }

    /**
     * A stored file several of the person's recordings read (STO-E) counts once, in the row that carries its size. When
     * that row went without its events (removed by the database with its recording), no row carries it: the next one
     * (SharedFiles::nextCarrier()) carries it from now on, at the file's size on the disk. One grouped query finds such
     * files, 500 at a time in the order of their paths.
     */
    private function recarrySharedFiles(): void
    {
        $shared = DB::table('recordings')->whereNotNull('shared_file_of')->whereNotNull('stored_path')->select('stored_path');
        $after = '';
        do {
            $paths = DB::table('recordings')->whereIn('stored_path', $shared)->where('stored_path', '>', $after)
                ->groupBy('stored_path')->havingRaw('MAX(COALESCE(stored_size_bytes, 0)) = 0')
                ->orderBy('stored_path')->limit(500)->pluck('stored_path');
            foreach ($paths as $path) {
                try {
                    $files = app(RecordingFiles::class);
                    if ($files->exists((string) $path)) {
                        app(SharedFiles::class)->nextCarrier((string) $path)?->update(['stored_size_bytes' => (int) $files->disk()->size((string) $path)]);
                    }
                } catch (Throwable $e) {
                    report($e);
                }
            }
            $after = (string) $paths->last();
        } while ($paths->count() === 500);
    }

    /**
     * A shared file carried by a row in Trash while a recording still in use reads it (moved there without its events,
     * by a query): the one in use carries it from now on (SharedFiles::handOver()), so it counts as in use, not Trash.
     * 500 rows at a time in the order of their ids.
     */
    private function handSharedFilesToLive(): void
    {
        $shared = DB::table('recordings')->whereNotNull('shared_file_of')->whereNotNull('stored_path')->select('stored_path');
        $after = '';
        do {
            $ids = DB::table('recordings as r')->join('capture_sessions as s', 's.id', '=', 'r.capture_session_id')
                ->whereIn('r.stored_path', $shared)->where('r.stored_size_bytes', '>', 0)->where('r.id', '>', $after)
                ->where(fn ($q) => $q->whereNotNull('s.deleted_at')->orWhereNotNull('s.audio_deleted_at'))
                ->whereExists(fn ($q) => $q->selectRaw('1')->from('recordings as o')->join('capture_sessions as os', 'os.id', '=', 'o.capture_session_id')
                    ->whereColumn('o.stored_path', 'r.stored_path')->whereNull('os.deleted_at')->whereNull('os.audio_deleted_at'))
                ->orderBy('r.id')->limit(500)->pluck('r.id');
            foreach (Recording::query()->whereIn('id', $ids)->get() as $carrier) {
                app(SharedFiles::class)->handOver($carrier);
            }
            $after = (string) $ids->last();
        } while ($ids->count() === 500);
    }

    /** Every recording's size_bytes from its stored audio and screens. */
    private function recountSessions(): void
    {
        $audio = DB::table('recordings')->whereColumn('recordings.capture_session_id', 'capture_sessions.id')->whereNotNull('stored_path')
            ->selectRaw('COALESCE(SUM(COALESCE(stored_size_bytes, 0)), 0)');
        $screens = DB::table('screens')->whereColumn('screens.capture_session_id', 'capture_sessions.id')
            ->selectRaw('COALESCE(SUM(COALESCE(stored_bytes, bytes, 0)), 0)');
        DB::table('capture_sessions')->update(['size_bytes' => DB::raw('('.self::sql($audio).') + ('.self::sql($screens).')')]);
    }

    /** @return array<int, int> every person's total, by id */
    private function totalsByPerson(): array
    {
        $totals = [];
        $add = function (iterable $rows) use (&$totals): void {
            foreach ($rows as $row) {
                $totals[(int) $row->user_id] = ($totals[(int) $row->user_id] ?? 0) + (int) $row->bytes;
            }
        };
        $add(DB::table('recordings as r')->join('capture_sessions as s', 's.id', '=', 'r.capture_session_id')->whereNotNull('r.stored_path')
            ->groupBy('s.user_id')->selectRaw('s.user_id AS user_id, COALESCE(SUM(COALESCE(r.stored_size_bytes, 0)), 0) AS bytes')->get());
        $add(DB::table('screens as c')->join('capture_sessions as s', 's.id', '=', 'c.capture_session_id')
            ->groupBy('s.user_id')->selectRaw('s.user_id AS user_id, COALESCE(SUM(COALESCE(c.stored_bytes, c.bytes, 0)), 0) AS bytes')->get());
        $add(DB::table('client_files')->groupBy('user_id')->selectRaw('user_id, COALESCE(SUM(size_bytes), 0) AS bytes')->get());
        if (Schema::hasTable('request_submissions')) {
            $add(DB::table('request_uploads as u')->join('request_submissions as m', 'm.id', '=', 'u.request_submission_id')->whereNotNull('u.path')
                ->groupBy('m.user_id')->selectRaw('m.user_id AS user_id, COALESCE(SUM(u.size_bytes), 0) AS bytes')->get());
        }
        if (Schema::hasTable('client_agreement_files')) {
            $add(DB::table('client_agreement_files')->groupBy('user_id')->selectRaw('user_id, COALESCE(SUM(size_bytes), 0) AS bytes')->get());
        }

        return $totals;
    }

    /** A subquery's SQL with its bindings in place (they are column names and constants only here). */
    private static function sql(Builder $query): string
    {
        $sql = $query->toSql();
        foreach ($query->getBindings() as $binding) {
            $sql = preg_replace('/\?/', is_numeric($binding) ? (string) $binding : DB::getPdo()->quote((string) $binding), $sql, 1) ?? $sql;
        }

        return $sql;
    }
}
