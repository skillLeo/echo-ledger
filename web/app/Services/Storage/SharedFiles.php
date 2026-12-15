<?php

declare(strict_types=1);

namespace App\Services\Storage;

use App\Enums\UploadStatus;
use App\Models\CaptureSession;
use App\Models\Recording;
use App\Services\ChunkedUploadService;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Stored files several of one person's recordings read (STO-E, docs/PLAN_STORAGE.md §2): the same file uploaded twice
 * is stored once. Exactly one of the rows reading a file carries its size (`stored_size_bytes`), the others 0, so the
 * person's storage counts it once. That row is one still in use when there is one: a file the person still plays is
 * not Trash.
 */
final class SharedFiles
{
    /** Where `recordings:unshare` notes the files it may leave behind (on the recordings disk, beside the files). */
    private const LEFTOVERS = 'unshare-leftovers';

    /** A note younger than this may be a run still going on. */
    private const LEFTOVER_WAIT_SECONDS = 3600;

    public function __construct(private readonly RecordingFiles $files) {}

    /**
     * The row that should carry [$path]'s size from now on, leaving out [$exceptId]: the earliest one whose recording
     * is in use (not in Trash, audio not in Trash), else the earliest of the rest. Null: nobody else reads it.
     */
    public function nextCarrier(string $path, ?string $exceptId = null, ?string $exceptSessionId = null): ?Recording
    {
        $readers = fn () => Recording::query()->where('stored_path', $path)
            ->when($exceptId !== null, fn ($q) => $q->whereKeyNot($exceptId))
            ->when($exceptSessionId !== null, fn ($q) => $q->where('capture_session_id', '!=', $exceptSessionId))
            ->orderBy('created_at')->orderBy('id');
        $live = CaptureSession::acrossPeople()->whereNull('audio_deleted_at')->select('id');

        return $readers()->whereIn('capture_session_id', $live)->first() ?? $readers()->first();
    }

    /**
     * [$session] went to Trash (as a whole, or its audio): a file it carries that a recording still in use also reads
     * is carried by that one from now on. Never throws; the nightly recount catches up.
     */
    public function handToLive(CaptureSession $session): void
    {
        $carriers = Recording::query()->where('capture_session_id', $session->id)->whereNotNull('stored_path')->where('stored_size_bytes', '>', 0)->get();
        foreach ($carriers as $carrier) {
            $this->handOver($carrier);
        }
    }

    /**
     * [$carrier] carries a file but is in Trash: the earliest recording still in use that reads the same file carries it
     * from now on. Nothing when none does. Never throws.
     */
    public function handOver(Recording $carrier): void
    {
        try {
            DB::transaction(function () use ($carrier): void {
                $live = CaptureSession::acrossPeople()->whereNull('audio_deleted_at')->select('id');
                $heir = Recording::query()->where('stored_path', $carrier->stored_path)->where('capture_session_id', '!=', $carrier->capture_session_id)
                    ->whereIn('capture_session_id', $live)->orderBy('created_at')->orderBy('id')->lockForUpdate()->first();
                $fresh = Recording::query()->whereKey($carrier->id)->lockForUpdate()->first();
                if ($heir === null || $fresh === null || (int) $fresh->stored_size_bytes <= 0 || $fresh->stored_path !== $carrier->stored_path) {
                    return;
                }
                $bytes = (int) $fresh->stored_size_bytes;
                $fresh->update(['stored_size_bytes' => 0]);
                $heir->update(['stored_size_bytes' => $bytes]);
            });
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * The sum of [$sessionIds]' stored audio that sending them to Trash would move out of use: a file one of them
     * carries that a recording outside them, still in use, also reads stays in use (handToLive()), so it is left out.
     *
     * @param  list<string>  $sessionIds
     */
    public function bytesLeavingUse(array $sessionIds): int
    {
        $bytes = 0;
        $leaving = array_flip($sessionIds);
        foreach (array_chunk($sessionIds, 500) as $chunk) {
            $rows = DB::table('recordings')->whereIn('capture_session_id', $chunk)->whereNotNull('stored_path')->where('stored_size_bytes', '>', 0)
                ->get(['stored_path', 'stored_size_bytes']);
            $shared = DB::table('recordings')->whereIn('stored_path', $rows->pluck('stored_path')->unique()->all())->whereNotNull('shared_file_of')
                ->distinct()->pluck('stored_path')->flip();
            foreach ($rows as $row) {
                if ($shared->has($row->stored_path) && $this->usedOutside((string) $row->stored_path, $leaving)) {
                    continue;
                }
                $bytes += (int) $row->stored_size_bytes;
            }
        }

        return $bytes;
    }

    /** @param  array<string, int>  $leaving  session ids as keys */
    private function usedOutside(string $path, array $leaving): bool
    {
        $live = CaptureSession::acrossPeople()->whereNull('audio_deleted_at')->select('id');
        $sessions = DB::table('recordings')->where('stored_path', $path)->whereIn('capture_session_id', $live)->distinct()->pluck('capture_session_id');

        return $sessions->contains(fn ($id): bool => ! isset($leaving[(string) $id]));
    }

    /**
     * Gives [$recording] its own file again (`recordings:unshare`, before rolling back past STO-E): the file it reads
     * is decrypted with the id it was encrypted for and encrypted again under its own id, at its own path. The file it
     * read goes when nobody reads it any more. False when there is nothing to do (it already has its own file, or it
     * changed meanwhile). Safe to run again: a copy written by a run that stopped half-way is written over, and a file
     * it left with nobody reading it is erased by a later run (sweepLeftovers()).
     *
     * The file it reads may be gone already (lost from the disk): that throws SharedFileMissing, unless [$forgetMissing],
     * when the recording is marked as having no audio any more (what it is: nothing can bring it back).
     */
    public function unshare(Recording $recording, bool $forgetMissing = false): bool
    {
        $old = (string) $recording->stored_path;
        if ($recording->shared_file_of === null || $old === '') {
            return false;
        }
        if (! $this->files->exists($old)) {
            if (! $forgetMissing) {
                throw new SharedFileMissing("Recording {$recording->id} reads {$old}, which is no longer stored.");
            }

            return $this->forgetMissing($recording, $old);
        }
        $own = ChunkedUploadService::storedPathFor($recording);
        $leftover = $this->noteLeftovers($recording, [$own, $old]);
        $plain = RecordingFiles::tempPath('unshare');
        try {
            $this->files->decryptToFile($old, $plain, $recording->shared_file_of);
            $bytes = $this->files->encryptInto($plain, $own, $recording->id);
        } finally {
            @unlink($plain);
        }
        // Read before any row is locked (on S3, a request).
        $oldBytes = (int) $this->files->disk()->size($old);

        $moved = DB::transaction(function () use ($recording, $old, $own, $bytes, $oldBytes): bool {
            $fresh = Recording::query()->whereKey($recording->id)->lockForUpdate()->first();
            if ($fresh === null || $fresh->shared_file_of === null || $fresh->stored_path !== $old) {
                return false;
            }
            $carried = (int) $fresh->stored_size_bytes > 0;
            $fresh->update(['stored_path' => $own, 'stored_size_bytes' => $bytes ?: null, 'shared_file_of' => null]);
            if ($carried && ! Recording::query()->where('stored_path', $old)->where('stored_size_bytes', '>', 0)->exists()) {
                $this->nextCarrier($old)?->update(['stored_size_bytes' => $oldBytes]);
            }

            return true;
        });
        if (! $moved) {
            // Deleted or changed while it was copied: the copy is nobody's.
            $this->eraseUnread($own);
        } else {
            $this->eraseUnread($old);
        }
        $this->files->disk()->delete($leftover);

        return $moved;
    }

    /**
     * Erases what a run of `recordings:unshare` that stopped (the process ended between its steps) left with nobody
     * reading it: each copy notes the files it may leave behind before it starts, and the note goes when it is done.
     * A note younger than an hour may be a run still going on, so it waits. Returns how many files went.
     */
    public function sweepLeftovers(): int
    {
        $disk = $this->files->disk();
        $erased = 0;
        foreach ($disk->files(self::LEFTOVERS) as $note) {
            $read = json_decode((string) $disk->get($note), true);
            $at = is_array($read) && is_int($read['at'] ?? null) ? $read['at'] : 0;
            if (now()->getTimestamp() - $at < self::LEFTOVER_WAIT_SECONDS) {
                continue;
            }
            foreach ((array) ($read['paths'] ?? []) as $path) {
                if (is_string($path) && $path !== '' && $this->files->exists($path) && $this->eraseUnread($path)) {
                    $erased++;
                }
            }
            $disk->delete($note);
        }

        return $erased;
    }

    /**
     * @param  list<string>  $paths
     * @return string the note
     */
    private function noteLeftovers(Recording $recording, array $paths): string
    {
        $note = self::LEFTOVERS.'/'.$recording->id.'.json';
        $this->files->disk()->put($note, (string) json_encode(['at' => now()->getTimestamp(), 'paths' => $paths]));

        return $note;
    }

    /** Erases [$path] when no recording reads it; whether it did. */
    private function eraseUnread(string $path): bool
    {
        if (Recording::query()->where('stored_path', $path)->exists()) {
            return false;
        }
        $this->files->erase($path);

        return true;
    }

    /** The file [$recording] shares is lost: it has no audio any more, and shares nothing. */
    private function forgetMissing(Recording $recording, string $old): bool
    {
        return DB::transaction(function () use ($recording, $old): bool {
            $fresh = Recording::query()->whereKey($recording->id)->lockForUpdate()->first();
            if ($fresh === null || $fresh->shared_file_of === null || $fresh->stored_path !== $old) {
                return false;
            }
            $fresh->update([
                'stored_path' => null,
                'stored_size_bytes' => null,
                'shared_file_of' => null,
                'upload_status' => UploadStatus::Failed,
                'error' => 'The stored audio file is missing.',
            ]);

            return true;
        });
    }
}
