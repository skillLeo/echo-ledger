<?php

declare(strict_types=1);

namespace App\Services\Storage;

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
            try {
                DB::transaction(function () use ($carrier, $session): void {
                    $live = CaptureSession::acrossPeople()->whereNull('audio_deleted_at')->select('id');
                    $heir = Recording::query()->where('stored_path', $carrier->stored_path)->where('capture_session_id', '!=', $session->id)
                        ->whereIn('capture_session_id', $live)->orderBy('created_at')->orderBy('id')->lockForUpdate()->first();
                    $fresh = Recording::query()->whereKey($carrier->id)->lockForUpdate()->first();
                    if ($heir === null || $fresh === null || (int) $fresh->stored_size_bytes <= 0) {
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
     * changed meanwhile). Safe to run again: a copy written by a run that stopped half-way is written over.
     */
    public function unshare(Recording $recording): bool
    {
        $old = (string) $recording->stored_path;
        if ($recording->shared_file_of === null || $old === '') {
            return false;
        }
        $own = ChunkedUploadService::storedPathFor($recording);
        $plain = RecordingFiles::tempPath('unshare');
        try {
            $this->files->decryptToFile($old, $plain, $recording->shared_file_of);
            $bytes = $this->files->encryptInto($plain, $own, $recording->id);
        } finally {
            @unlink($plain);
        }

        $moved = DB::transaction(function () use ($recording, $old, $own, $bytes): bool {
            $fresh = Recording::query()->whereKey($recording->id)->lockForUpdate()->first();
            if ($fresh === null || $fresh->shared_file_of === null || $fresh->stored_path !== $old) {
                return false;
            }
            $carried = (int) $fresh->stored_size_bytes > 0;
            $fresh->update(['stored_path' => $own, 'stored_size_bytes' => $bytes ?: null, 'shared_file_of' => null]);
            if ($carried && ! Recording::query()->where('stored_path', $old)->where('stored_size_bytes', '>', 0)->exists()) {
                $this->nextCarrier($old)?->update(['stored_size_bytes' => (int) $this->files->disk()->size($old)]);
            }

            return true;
        });
        if (! $moved) {
            // Deleted or changed while it was copied: the copy is nobody's.
            if (! Recording::query()->where('stored_path', $own)->exists()) {
                $this->files->erase($own);
            }

            return false;
        }
        if (! Recording::query()->where('stored_path', $old)->exists()) {
            $this->files->erase($old);
        }

        return true;
    }
}
