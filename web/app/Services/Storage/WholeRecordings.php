<?php

declare(strict_types=1);

namespace App\Services\Storage;

use App\Enums\RecordingRole;
use App\Enums\UploadStatus;
use App\Models\CaptureSession;
use App\Models\Recording;
use App\Services\RecordingCipher;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Whether a file is "already in your Library": the one rule for the apps' imports (POST /api/sessions with
 * `skip_duplicate`) and the website's Upload. People and apps let go of their own copy on that answer, so whenever it is
 * not sure that the server has the whole sound, the answer is no. An upload that would be stored a second time
 * (ChunkedUploadService::storeOnce()) goes by the same look at the stored file.
 */
final class WholeRecordings
{
    public function __construct(private readonly RecordingFiles $files) {}

    /**
     * The person's earliest recording in the workspace whose main file has this SHA-256 and is here whole: its upload
     * finished and checked, neither the recording nor its audio in Trash or erased, its file still stored in full. Null
     * when there is none, or when the storage does not answer. Asks the storage, so never while rows are locked.
     */
    public function withSound(int $workspaceId, int $userId, string $sha256): ?Recording
    {
        return $this->firstWhole($this->sent($workspaceId, $userId, $sha256)->orderBy('created_at')->orderBy('id')->get());
    }

    /**
     * The ids of the recordings withSound() looks at, without a word to the storage, so also while rows are locked: an id
     * that was not there before the look is an upload that has finished since.
     *
     * @return list<string>
     */
    public function sentIds(int $workspaceId, int $userId, string $sha256): array
    {
        return array_values($this->sent($workspaceId, $userId, $sha256)->pluck('id')->all());
    }

    /** @return Builder<Recording> the person's recordings of this sound in use, sent to the end and checked */
    private function sent(int $workspaceId, int $userId, string $sha256): Builder
    {
        // Not through the recording's own relation: that one reads recordings in Trash too.
        $live = CaptureSession::query()->where('workspace_id', $workspaceId)->where('user_id', $userId)
            ->whereNull('audio_deleted_at')->whereNull('media_erased_at')->select('id');

        return Recording::query()
            ->where('role', RecordingRole::Primary->value)->where('sha256', strtolower($sha256))
            ->where('upload_status', UploadStatus::Ready->value)->whereNotNull('stored_path')->where('stored_path', '!=', '')
            ->whereIn('capture_session_id', $live);
    }

    /**
     * The first of these recordings whose stored file is whole. Null when none is, or when the storage does not answer.
     * One look (on S3 a request) per stored file until one is whole; recordings of the same sound mostly read one file
     * (STO-E). Never while rows are locked.
     *
     * @param  Collection<int, Recording>  $recordings
     */
    public function firstWhole(Collection $recordings): ?Recording
    {
        try {
            return $recordings->unique('stored_path')->first(fn (Recording $recording): bool => $this->fileIsWhole($recording));
        } catch (Throwable $e) {
            // The storage does not answer: not sure, so no. A second copy costs little, a lost one is gone.
            report($e);

            return null;
        }
    }

    /**
     * Whether the file has the size it was written with. That size stands in one of the recordings that read it, maybe
     * one in Trash, and is not known for some old ones. It must also be the size this sound takes encrypted: for a file
     * whose size no recording carried any more, StorageMeter wrote down what lay on the disk, damaged or not. Bytes
     * changed without a change of size are not seen; that would take reading the whole file.
     */
    private function fileIsWhole(Recording $recording): bool
    {
        $path = (string) $recording->stored_path;
        $written = (int) Recording::query()->where('stored_path', $path)->max('stored_size_bytes');

        return $written > 0
            && $written === RecordingCipher::encryptedSize((int) $recording->declared_size_bytes)
            && $this->files->size($path) === $written;
    }
}
