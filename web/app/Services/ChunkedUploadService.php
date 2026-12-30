<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\RecordingRole;
use App\Enums\SessionStatus;
use App\Enums\UploadStatus;
use App\Exceptions\ApiError;
use App\Exceptions\AssemblyDataFault;
use App\Exceptions\RecordingUndecryptable;
use App\Jobs\AssembleRecordingJob;
use App\Models\CaptureSession;
use App\Models\Device;
use App\Models\Recording;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Data\CompleteOutcome;
use App\Services\Storage\AudioBin;
use App\Services\Storage\RecordingFiles;
use App\Services\Storage\StorageAlerts;
use App\Services\Storage\WholeRecordings;
use App\Services\Workspaces\PlanLimits;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * Resumable raw-body chunk uploads (docs/API.md "Sessions, recordings, uploads", PLAN.md D4).
 */
final class ChunkedUploadService
{
    /** Resolved lazily so endpoints that never touch file contents work even before the key is configured. */
    private function cipher(): RecordingCipher
    {
        return app(RecordingCipher::class);
    }

    private function files(): RecordingFiles
    {
        return app(RecordingFiles::class);
    }

    /**
     * Safe chunk size for raw octet-stream bodies: only post_max_size applies (not upload_max_filesize).
     * Must be computed inside an HTTP request — CLI ini values differ.
     */
    public static function advertisedChunkSize(): int
    {
        $limit = static function (string $key): int {
            $value = ini_parse_quantity((string) ini_get($key));

            return $value > 0 ? $value : PHP_INT_MAX;
        };
        $raw = $limit('post_max_size') - 64 * 1024;
        $max = (int) config('echoledger.max_chunk_bytes', 5 * 1024 * 1024);
        $step = 256 * 1024;

        return max($step, min($max, intdiv($raw, $step) * $step));
    }

    /**
     * One start of a recording at a time for the person, until the caller's transaction ends: its first statement, so what it
     * reads next has every start before it. The workspace's row before the person's (docs/runbooks/DATABASE_LOCKS.md), only
     * shared: the new recording points at it, and other people's starts go on.
     */
    public static function holdStarts(int $workspaceId, int $userId): void
    {
        Workspace::query()->whereKey($workspaceId)->sharedLock()->value('id');
        User::query()->whereKey($userId)->lockForUpdate()->value('id');
    }

    /** @param array<string, mixed> $artifact validated artifact (docs/API.md) */
    public function createRecording(CaptureSession $session, array $artifact, int $chunkSize): Recording
    {
        $size = (int) $artifact['size_bytes'];
        if ($size > (int) config('echoledger.max_recording_bytes')) {
            throw ValidationException::withMessages(['artifacts' => 'Recording exceeds the maximum allowed size.']);
        }
        try {
            app(PlanLimits::class)->assertStorage($session->workspace_id, $size, $session->user_id);
        } catch (ApiError $e) {
            // Since STO-B a recording refused for a full account is told at once (once per file), whatever the hour.
            if ($e->apiCode() === 'storage_full') {
                app(StorageAlerts::class)->refused((int) $session->user_id, strtolower((string) ($artifact['sha256'] ?? $session->id)));
            }
            throw $e;
        }

        return $session->recordings()->create([
            'role' => $artifact['role'],
            'mime' => strtolower((string) $artifact['mime']),
            'codec' => $artifact['codec'] ?? null,
            'channels' => (int) ($artifact['channels'] ?? 1),
            'sample_rate' => $artifact['sample_rate'] ?? null,
            'duration_ms' => $artifact['duration_ms'] ?? null,
            'declared_size_bytes' => $size,
            'sha256' => strtolower((string) $artifact['sha256']),
            'chunk_size_bytes' => $chunkSize,
            'total_chunks' => max(1, (int) ceil($size / $chunkSize)),
            'received_chunks' => [],
            'upload_status' => UploadStatus::Pending,
            // Since 2.0.0-p: when this upload began (Needs you's "stuck" counts from it).
            'upload_started_at' => now(),
        ]);
    }

    /** A device may keep at most this many recordings waiting for chunks (docs/API.md `too_many_open_uploads`). */
    public const MAX_OPEN_UPLOADS = 50;

    /** Refuses new upload slots when the device already has too many unfinished ones. */
    public function assertOpenUploadCapacity(Device $device, int $adding): void
    {
        $open = Recording::query()
            ->whereIn('upload_status', [UploadStatus::Pending->value, UploadStatus::Uploading->value])
            ->whereHas('captureSession', fn ($q) => $q->where('device_id', $device->id))
            ->count();

        if ($open + $adding > self::MAX_OPEN_UPLOADS) {
            throw new ApiError(409, 'too_many_open_uploads', 'Too many unfinished uploads. Finish or delete some first.');
        }
    }

    public function expectedChunkLength(Recording $recording, int $index): int
    {
        if ($index < $recording->total_chunks - 1) {
            return $recording->chunk_size_bytes;
        }

        return $recording->declared_size_bytes - $recording->chunk_size_bytes * ($recording->total_chunks - 1);
    }

    /**
     * Stores one chunk idempotently. The body is streamed to disk, hashed, size-checked, then atomically renamed.
     *
     * @param  resource  $body
     */
    public function storeChunk(Recording $recording, int $index, string $expectedSha256, $body): Recording
    {
        // A failed upload accepts chunks again: the client sends the whole file from chunk 0 (docs/API.md).
        if (in_array($recording->upload_status, [UploadStatus::Assembling, UploadStatus::Ready], true)) {
            throw new ConflictHttpException('Recording upload is already complete.');
        }
        if ($index < 0 || $index >= $recording->total_chunks) {
            throw ValidationException::withMessages(['index' => 'Chunk index out of range.']);
        }
        $expectedSha256 = strtolower(trim($expectedSha256));
        if (preg_match('/^[a-f0-9]{64}$/', $expectedSha256) !== 1) {
            throw ValidationException::withMessages(['sha256' => 'Upload-Chunk-Sha256 must be a hex SHA-256.']);
        }

        $files = $this->files();
        $relative = $recording->partsDirectory().'/'.$index.'.part';
        $tmp = $files->partWorkPath($relative);

        $limit = $this->expectedChunkLength($recording, $index);
        $out = fopen($tmp, 'wb');
        if ($out === false) {
            throw new RuntimeException('Cannot write upload chunk.');
        }
        $hash = hash_init('sha256');
        $length = 0;
        try {
            while (! feof($body)) {
                $buffer = fread($body, 1024 * 1024);
                if ($buffer === false || $buffer === '') {
                    break;
                }
                $length += strlen($buffer);
                if ($length > $limit) {
                    throw new HttpException(413, 'Chunk is larger than expected.');
                }
                hash_update($hash, $buffer);
                fwrite($out, $buffer);
            }
        } catch (Throwable $e) {
            fclose($out);
            @unlink($tmp);
            throw $e;
        }
        fclose($out);

        if ($length !== $limit) {
            @unlink($tmp);
            throw ValidationException::withMessages(['chunk' => "Chunk {$index} must be exactly {$limit} bytes (got {$length})."]);
        }
        if (! hash_equals($expectedSha256, hash_final($hash))) {
            @unlink($tmp);
            throw ValidationException::withMessages(['sha256' => 'Chunk checksum mismatch.']);
        }
        $files->finishPart($tmp, $relative);

        return DB::transaction(function () use ($recording, $index): Recording {
            // The recording's row first, as everything else that changes it does; one in Trash is `404`.
            $session = CaptureSession::acrossPeople()->lockForUpdate()->findOrFail($recording->capture_session_id);
            /** @var Recording $locked */
            $locked = Recording::query()->lockForUpdate()->findOrFail($recording->id);
            // Sent again and finished by the other request while this one was still storing its part: it stays finished.
            if (in_array($locked->upload_status, [UploadStatus::Assembling, UploadStatus::Ready], true)) {
                if ($locked->upload_status === UploadStatus::Ready) {
                    DB::afterRollBack(fn () => $this->files()->eraseFolder($locked->partsDirectory())); // The part just stored: nobody reads it any more.
                }
                throw new ConflictHttpException('Recording upload is already complete.');
            }
            $locked->setRelation('captureSession', $session);
            // The first chunk after a failure starts afresh: nothing received earlier is still on disk, and the upload's
            // clock starts again (Needs you's "stuck", since 2.0.0-p).
            $restart = $locked->upload_status === UploadStatus::Failed;
            $earlier = $restart ? [] : $locked->received_chunks;
            $received = array_values(array_unique([...$earlier, $index]));
            sort($received);
            $locked->update(['received_chunks' => $received, 'upload_status' => UploadStatus::Uploading, 'error' => null,
                ...($restart ? ['upload_started_at' => now()] : [])]);
            $session->update(['status' => SessionStatus::Uploading]);
            if ($restart) {
                // No longer failed: the other devices hear of it with the library's changes.
                $session->touch();
            }

            return $locked;
        });
    }

    /** @return list<int> */
    public function missingChunks(Recording $recording): array
    {
        $stored = array_flip($this->files()->namesIn($recording->partsDirectory()));
        $missing = [];
        for ($i = 0; $i < $recording->total_chunks; $i++) {
            if (! in_array($i, $recording->received_chunks, true) || ! isset($stored[$i.'.part'])) {
                $missing[] = $i;
            }
        }

        return $missing;
    }

    /**
     * Recordings up to this size are assembled + transcribed inline on the `complete` request (seconds, not the
     * up-to-a-minute wait for the next scheduled queue run). ~15 min of stereo FLAC. Larger ones use the queue.
     */
    public const SYNC_ASSEMBLE_MAX_BYTES = 20 * 1024 * 1024;

    /** `upload.error` after the assembled file failed the size or SHA-256 check (docs/API.md `verification_failed`). */
    public const VERIFICATION_FAILED = 'The uploaded file did not match its checksum. Send it again.';

    /** `upload.error` when an interrupted assembly cannot be finished from what is left on disk. */
    public const NOT_FINISHED = 'Upload could not be finished. Send the file again.';

    /**
     * How long the parts are kept for another try after a fault of the server (W-INC-1124): until 48 hours after
     * `complete`, or 8 rounds of recordings:recover, whichever comes first. The rounds wait 15 minutes, then twice as
     * long each time up to 8 hours (15 m, 30 m, 1 h, 2 h, 4 h, 8 h, 8 h, 8 h: about 32 hours for all eight), so an
     * outage of hours is waited out, and a fault that never clears costs at most 8 tries before the device is asked
     * for the file again.
     */
    public const KEEP_PARTS_HOURS = 48;

    public const RECOVERY_ROUNDS = 8;

    public const FIRST_ROUND_MINUTES = 15;

    public const LONGEST_ROUND_MINUTES = 480;

    /**
     * Idempotent `complete`: a repeat while assembling or after a failure (before new chunks arrive) gives the same
     * answer again.
     */
    public function markComplete(Recording $recording): CompleteOutcome
    {
        $known = self::settledOutcome($recording);
        if ($known !== null) {
            return $known;
        }
        $missing = $this->missingChunks($recording);
        if ($missing !== []) {
            return CompleteOutcome::incomplete($missing);
        }
        $recording->update(['upload_status' => UploadStatus::Assembling, 'assembling_since' => now(), 'recovery_rounds' => 0]);

        $queued = true;
        if ($recording->declared_size_bytes <= self::SYNC_ASSEMBLE_MAX_BYTES) {
            try {
                Bus::dispatchNow(new AssembleRecordingJob($recording->id));
                $queued = false;
            } catch (Throwable $e) {
                report($e); // fall through to the queue so the recording still gets processed
            }
        }
        if ($queued) {
            AssembleRecordingJob::dispatch($recording->id);
        }

        return self::settledOutcome($recording->refresh()) ?? CompleteOutcome::assembling();
    }

    /** The answer for a recording that is past the chunk stage, or null while chunks are still expected. */
    private static function settledOutcome(Recording $recording): ?CompleteOutcome
    {
        return match (true) {
            $recording->upload_status === UploadStatus::Ready => CompleteOutcome::ready(),
            $recording->upload_status === UploadStatus::Assembling => CompleteOutcome::assembling(),
            $recording->upload_status === UploadStatus::Failed && $recording->received_chunks === [] => CompleteOutcome::failed(),
            default => null,
        };
    }

    /**
     * Marks the upload failed and discards its parts, so the client sends the whole file again from chunk 0
     * (`received_chunks` becomes empty).
     */
    public function discard(Recording $recording, string $error): void
    {
        $recording->update(['upload_status' => UploadStatus::Failed, 'error' => $error, 'received_chunks' => []]);
        $this->files()->eraseFolder($recording->partsDirectory());
    }

    /**
     * Called by AssembleRecordingJob: concatenate → verify size + SHA-256 → encrypt → delete parts. A size or SHA-256
     * mismatch discards the parts here; a part that is missing or does not decrypt throws AssemblyDataFault (the job
     * discards them); anything else is the server's fault and leaves the parts for another try.
     *
     * @throws AssemblyDataFault
     */
    public function assemble(Recording $recording): void
    {
        $plainPath = $this->tempPath('assemble');
        $out = fopen($plainPath, 'wb');
        if ($out === false) {
            throw new RuntimeException('Cannot create assembly file.');
        }
        $hash = hash_init('sha256');
        $size = 0;
        try {
            try {
                for ($i = 0; $i < $recording->total_chunks; $i++) {
                    $this->files()->readPart($recording->partsDirectory().'/'.$i.'.part', static function ($part) use ($out, $hash, &$size): void {
                        while (! feof($part)) {
                            $buffer = (string) fread($part, 1024 * 1024);
                            $size += strlen($buffer);
                            hash_update($hash, $buffer);
                            fwrite($out, $buffer);
                        }
                    });
                }
            } catch (RecordingUndecryptable $e) {
                throw new AssemblyDataFault('A part of the upload does not decrypt.', 0, $e);
            } catch (Throwable $e) {
                // Only a part that is really gone is the upload's fault; a disk or bucket that fails is the server's.
                throw $this->partsGone($recording) ? new AssemblyDataFault('A part of the upload is missing.', 0, $e) : $e;
            }
            fclose($out);

            if ($size !== $recording->declared_size_bytes || ! hash_equals($recording->sha256, hash_final($hash))) {
                $this->discard($recording, self::VERIFICATION_FAILED);

                return;
            }
            // The bytes kept are a sound or video file, whatever chunk 0 looked like when it came.
            if (! ConsoleUploads::isMediaHead((string) file_get_contents($plainPath, length: ConsoleUploads::SNIFF_BYTES))) {
                $this->discard($recording, ConsoleUploads::notMediaMessage());

                return;
            }

            $this->storeOnce($recording, $plainPath);
            $this->files()->eraseFolder($recording->partsDirectory());
        } finally {
            if (is_resource($out)) {
                fclose($out);
            }
            @unlink($plainPath);
        }
    }

    /** Whether a recording kept after a fault of the server has had its tries (KEEP_PARTS_HOURS, RECOVERY_ROUNDS). */
    public function pastKeeping(Recording $recording): bool
    {
        return (int) $recording->recovery_rounds >= self::RECOVERY_ROUNDS
            || ($recording->assembling_since !== null && $recording->assembling_since->lt(now()->subHours(self::KEEP_PARTS_HOURS)));
    }

    /** How long recordings:recover waits since the last try before the next round: 15 minutes, doubling up to 8 hours. */
    public static function roundWaitMinutes(int $rounds): int
    {
        return min(self::LONGEST_ROUND_MINUTES, self::FIRST_ROUND_MINUTES * 2 ** min(max(0, $rounds), 6));
    }

    /** Whether a part is missing, as one listing says; a listing that fails says nothing, so it answers false. */
    private function partsGone(Recording $recording): bool
    {
        try {
            return $this->missingChunks($recording) !== [];
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Stores a verified upload once per person (STO-E, docs/PLAN_STORAGE.md §2): when the same person already has the
     * very same file (same SHA-256 and size) stored for a recording in the same workspace that is not in Trash, the new
     * recording reads that file and adds nothing to their storage; otherwise it is encrypted as its own file. So it is
     * when the stored file is damaged: that file and the recordings that read it stay as they are. Never across people or
     * workspaces. Off (`echoledger.dedupe_recordings`): every upload stores its own file.
     *
     * Two identical uploads finishing at the same moment may both find no stored copy: then each keeps its own file and
     * both count. Nothing is lost; the next identical upload reads the earlier of the two.
     */
    public function storeOnce(Recording $recording, string $plainPath): void
    {
        if (! config('echoledger.dedupe_recordings', true) || ! $this->reuseStoredFile($recording)) {
            $this->storeEncrypted($recording, $plainPath);
        }
    }

    /**
     * Points [$recording] at the same person's stored copy of its file in the same workspace: the earliest whose file is
     * whole (WholeRecordings), since the upload itself is thrown away afterwards. The files are looked at first (on S3 a
     * request, never made while rows are locked); then the copy's row is locked and read again, so a delete running at
     * the same time either sees this recording using the file (and keeps it) or has already removed the row (and this
     * recording keeps its own file).
     */
    private function reuseStoredFile(Recording $recording): bool
    {
        $owner = CaptureSession::acrossPeople()->withTrashed()->whereKey($recording->capture_session_id)->first(['user_id', 'workspace_id']);
        if ($owner === null) {
            return false;
        }
        $copies = function () use ($recording, $owner) {
            // Within one workspace only: each workspace's storage counts its own files, and leaving or deleting one
            // never moves another's totals.
            $live = CaptureSession::acrossPeople()->where('user_id', $owner->user_id)->where('workspace_id', $owner->workspace_id)
                ->whereNull('audio_deleted_at')->whereNull('media_erased_at')->select('id');

            return Recording::query()->whereKeyNot($recording->id)
                ->where('sha256', $recording->sha256)->where('declared_size_bytes', $recording->declared_size_bytes)
                ->where('upload_status', UploadStatus::Ready->value)->whereNotNull('stored_path')->where('stored_path', '!=', '')
                ->whereIn('capture_session_id', $live)->orderBy('created_at')->orderBy('id');
        };
        $candidate = app(WholeRecordings::class)->firstWhole($copies()->get());
        if ($candidate === null) {
            return false;
        }

        return DB::transaction(function () use ($recording, $copies, $candidate): bool {
            $copy = $copies()->whereKey($candidate->id)->where('stored_path', $candidate->stored_path)->lockForUpdate()->first();
            if ($copy === null) {
                return false;
            }
            $recording->update([
                'stored_path' => $copy->stored_path,
                'stored_size_bytes' => 0,
                'shared_file_of' => $copy->fileRecordingId(),
                'key_id' => $copy->key_id,
                'upload_status' => UploadStatus::Ready,
                'assembled_at' => now(),
                'error' => null,
            ]);

            return true;
        });
    }

    /** Encrypts a verified plaintext file into the recordings disk and marks the recording ready. */
    public function storeEncrypted(Recording $recording, string $plainPath): void
    {
        $relative = self::storedPathFor($recording);
        $bytes = $this->files()->encryptInto($plainPath, $relative, $recording->id);

        $recording->update([
            'stored_path' => $relative,
            'stored_size_bytes' => $bytes ?: null,
            'upload_status' => UploadStatus::Ready,
            'assembled_at' => now(),
            'error' => null,
        ]);
    }

    /**
     * Finishes an interrupted assembly from the encrypted file it already wrote (`recordings:recover`, the parts are
     * gone). The file is decrypted as a stream and kept only when its size and SHA-256 match the declaration.
     *
     * @return bool|null true: adopted, the recording is ready; false: the file did not verify and was deleted;
     *                   null: there is no such file
     */
    public function adoptStoredFile(Recording $recording): ?bool
    {
        $disk = Storage::disk('recordings');
        $relative = $recording->stored_path ?? self::storedPathFor($recording);
        if (! $disk->exists($relative)) {
            return null;
        }
        $cipher = $this->cipher(); // a missing key must stop here, not count as a bad file

        // A download that fails throws out of here: only a file that was read and does not decrypt counts as bad.
        $valid = $this->files()->withLocalCopy($relative, function (string $path) use ($cipher, $recording): bool {
            try {
                $digest = $cipher->digest($path, $recording->id);

                return $digest['size'] === $recording->declared_size_bytes && hash_equals($recording->sha256, $digest['sha256']);
            } catch (RuntimeException) {
                return false; // cut short or damaged while it was being written
            }
        });
        if (! $valid) {
            $disk->delete($relative);

            return false;
        }

        $recording->update([
            'stored_path' => $relative,
            'stored_size_bytes' => ((int) $disk->size($relative)) ?: null,
            'upload_status' => UploadStatus::Ready,
            'assembled_at' => now(),
            'error' => null,
        ]);
        $this->files()->eraseFolder($recording->partsDirectory());

        return true;
    }

    /** Where the encrypted file of a recording lives on the recordings disk (known before `stored_path` is saved). */
    public static function storedPathFor(Recording $recording): string
    {
        return 'files/'.$recording->created_at->format('Y/m').'/'.$recording->id.'.elr';
    }

    /** Decrypts a ready recording to a private temp file. The caller MUST unlink it in `finally`. */
    /** Whether a ready recording's file is stored (since v1.8.1); a storage fault throws instead of answering no. */
    public function storedFileExists(Recording $recording): bool
    {
        return $recording->stored_path !== null && $recording->stored_path !== '' && $this->files()->exists((string) $recording->stored_path);
    }

    public function decryptToTemp(Recording $recording): string
    {
        if (! $recording->isReady()) {
            throw new RuntimeException("Recording {$recording->id} is not ready.");
        }
        // Since STO-B nothing transcribes, copies or packs audio that is in Trash.
        if (AudioBin::binned($recording)) {
            throw new ApiError(409, 'audio_in_trash', AudioBin::IN_TRASH_MESSAGE);
        }
        $path = $this->tempPath($recording->role === RecordingRole::Primary ? 'primary' : $recording->role->value);
        $this->files()->decryptToFile((string) $recording->stored_path, $path, $recording->fileRecordingId());

        return $path;
    }

    public function tempPath(string $label): string
    {
        return RecordingFiles::tempPath($label);
    }
}
