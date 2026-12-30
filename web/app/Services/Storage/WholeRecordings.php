<?php

declare(strict_types=1);

namespace App\Services\Storage;

use App\Enums\RecordingRole;
use App\Enums\UploadStatus;
use App\Models\CaptureSession;
use App\Models\Recording;
use Throwable;

/**
 * Whether a file is "already in your Library": the one rule for the apps' imports (POST /api/sessions with
 * `skip_duplicate`) and the website's Upload. People and apps let go of their own copy on that answer, so whenever it is
 * not sure that the server has the whole sound, the answer is no.
 */
final class WholeRecordings
{
    public function __construct(private readonly RecordingFiles $files) {}

    /**
     * The person's earliest recording in the workspace whose main file has this SHA-256 and is here whole: its upload
     * finished and checked, neither the recording nor its audio in Trash or erased, its file still stored. Null when there
     * is none, or when the storage does not answer. Asks the storage (on S3 a request), so never while rows are locked.
     */
    public function withSound(int $workspaceId, int $userId, string $sha256): ?Recording
    {
        // Not through the recording's own relation: that one reads recordings in Trash too.
        $live = CaptureSession::query()->where('workspace_id', $workspaceId)->where('user_id', $userId)
            ->whereNull('audio_deleted_at')->whereNull('media_erased_at')->select('id');
        $ready = Recording::query()
            ->where('role', RecordingRole::Primary->value)->where('sha256', strtolower($sha256))
            ->where('upload_status', UploadStatus::Ready->value)->whereNotNull('stored_path')->where('stored_path', '!=', '')
            ->whereIn('capture_session_id', $live)
            ->orderBy('created_at')->orderBy('id')->get();
        try {
            // Recordings of the same sound mostly read one file (STO-E), so this asks the storage once.
            return $ready->unique('stored_path')
                ->first(fn (Recording $recording): bool => $this->files->exists((string) $recording->stored_path));
        } catch (Throwable $e) {
            // The storage does not answer: not sure, so no. A second copy costs little, a lost one is gone.
            report($e);

            return null;
        }
    }
}
