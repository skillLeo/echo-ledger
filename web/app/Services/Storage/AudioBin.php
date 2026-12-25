<?php

declare(strict_types=1);

namespace App\Services\Storage;

use App\Exceptions\ApiError;
use App\Models\CaptureSession;
use App\Models\Recording;
use App\Services\Deletions\DeletionList;
use App\Services\ProviderCopyEraser;
use Illuminate\Database\Eloquent\Collection;

/**
 * A recording's audio in Trash on its own (docs/PLAN_STORAGE.md §1–§2): its transcript, notes and screens stay where
 * they are. `capture_sessions.audio_deleted_at` says when it went; the encrypted audio stays on disk, counted as Trash,
 * for Trash's hours (Admin › Settings › Storage, as a deleted recording), and can come back until then. Emptying Trash,
 * or the hourly run once the hours are over, erases it for good. A provider's copy goes at once, as for a delete.
 */
final class AudioBin
{
    /** The words of `409 audio_in_trash`. */
    public const IN_TRASH_MESSAGE = 'This recording\'s audio is in Trash. Restore it to play, export or transcribe it.';

    /** The words of `409 audio_gone`: its Trash hours are over, or Trash was emptied. */
    public const GONE_MESSAGE = 'This recording\'s audio was erased from Trash and cannot come back. Its transcript stays.';

    public function __construct(private readonly ProviderCopyEraser $providers, private readonly StorageMeter $meter, private readonly SharedFiles $shared) {}

    /**
     * Whether [$recording]'s audio is in Trash: while it is, nothing plays, exports, copies or transcribes it (it only
     * waits to be restored or erased). Read past every scope: the recording may be someone else's that was sent.
     */
    public static function binned(Recording $recording): bool
    {
        return CaptureSession::acrossPeople()->withTrashed()->whereKey($recording->capture_session_id)->whereNotNull('audio_deleted_at')->exists();
    }

    /** `409 audio_in_trash` when [$session]'s audio is in Trash. */
    public static function assertNotBinned(CaptureSession $session): void
    {
        if ($session->audio_deleted_at !== null) {
            throw new ApiError(409, 'audio_in_trash', self::IN_TRASH_MESSAGE);
        }
    }

    /** Sends the audio to Trash; again is nothing. */
    public function trash(CaptureSession $session): void
    {
        if ($session->audio_deleted_at !== null) {
            return;
        }
        $this->providers->eraseFor($session);
        // A real save: updated_at moves, so every device learns of it on its next sync.
        $session->forceFill(['audio_deleted_at' => now()])->save();
        // A file another recording still in use reads stays counted there, not as Trash (STO-E).
        $this->shared->handToLive($session);
        $this->meter->refresh((int) $session->user_id);
    }

    /** Takes the audio out of Trash while it is still there. False when it is gone already. */
    public function restore(CaptureSession $session): bool
    {
        if ($session->audio_deleted_at === null) {
            return true;
        }
        if (! $this->hasAudio($session)) {
            return false;
        }
        // restored_at (STO-A): retention leaves a recording that just came back alone for 7 days, then warns again first.
        $session->forceFill(['audio_deleted_at' => null, 'restored_at' => now(), 'retention_warned_at' => null])->save();
        $this->meter->refresh((int) $session->user_id);

        return true;
    }

    /** Erases audio in Trash for good, now. */
    public function purge(CaptureSession $session): void
    {
        if ($session->audio_deleted_at === null) {
            return;
        }
        $session->recordings()->get()->each(fn (Recording $r) => $r->delete());
        DeletionList::note('audio', $session);
    }

    /** The hourly run: audio whose Trash hours are over is erased. Returns how many recordings. */
    public function purgeExpired(): int
    {
        $erased = 0;
        CaptureSession::acrossPeople()->withTrashed()->whereNotNull('audio_deleted_at')
            ->where('audio_deleted_at', '<=', now()->subHours(CaptureSession::binHours()))
            ->whereHas('recordings')
            ->chunkById(100, function (Collection $sessions) use (&$erased): void {
                foreach ($sessions as $session) {
                    $this->purge($session);
                    $erased++;
                }
            });

        return $erased;
    }

    public function hasAudio(CaptureSession $session): bool
    {
        return $session->recordings()->whereNotNull('stored_path')->exists();
    }
}
