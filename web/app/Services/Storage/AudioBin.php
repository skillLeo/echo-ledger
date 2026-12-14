<?php

declare(strict_types=1);

namespace App\Services\Storage;

use App\Models\CaptureSession;
use App\Models\Recording;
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
    public function __construct(private readonly ProviderCopyEraser $providers, private readonly StorageMeter $meter) {}

    /** Sends the audio to Trash; again is nothing. */
    public function trash(CaptureSession $session): void
    {
        if ($session->audio_deleted_at !== null) {
            return;
        }
        $this->providers->eraseFor($session);
        // A real save: updated_at moves, so every device learns of it on its next sync.
        $session->forceFill(['audio_deleted_at' => now()])->save();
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
        $session->forceFill(['audio_deleted_at' => null])->save();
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
