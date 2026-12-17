<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\RecordingRole;
use App\Enums\SessionStatus;
use App\Enums\UploadStatus;
use App\Services\SettingsRepository;
use App\Services\Storage\RecordingFiles;
use App\Services\Storage\SharedFiles;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * One uploaded audio artifact of a session (PLAN.md D5). Stored encrypted on the `recordings` disk.
 *
 * @property string $id
 * @property string $capture_session_id
 * @property RecordingRole $role
 * @property string $mime
 * @property string|null $codec
 * @property int $channels
 * @property int|null $sample_rate
 * @property int|null $duration_ms
 * @property int $declared_size_bytes
 * @property string $sha256
 * @property int $chunk_size_bytes
 * @property int $total_chunks
 * @property list<int> $received_chunks
 * @property UploadStatus $upload_status
 * @property string|null $stored_path
 * @property int|null $stored_size_bytes what this recording adds to storage: 0 while it reads another's file (STO-E)
 * @property string|null $shared_file_of the same person's recording whose stored file this one reads (STO-E); null: its own
 * @property string $key_id
 * @property Carbon|null $assembled_at
 * @property Carbon|null $upload_started_at when the current upload began (since 2.0.0-p; null on older rows)
 * @property Carbon|null $assembling_since when `complete` started the current assembly (W-INC-1124; null on older rows)
 * @property int $recovery_rounds times recordings:recover queued the current assembly again (W-INC-1124)
 * @property string|null $error
 * @property Carbon $created_at
 * @property-read CaptureSession $captureSession
 */
class Recording extends Model
{
    use HasUlids, Prunable;

    /** Days an unfinished upload is kept without a chunk at the least, whatever the retention setting. */
    public const ABANDONED_UPLOAD_MIN_DAYS = 7;

    /** @var list<string> */
    private const UNFINISHED_UPLOAD = [UploadStatus::Pending->value, UploadStatus::Uploading->value];

    /** @var list<string> */
    private const UNFINISHED_SESSION = [SessionStatus::Recording->value, SessionStatus::Uploading->value];

    protected $fillable = [
        'capture_session_id', 'role', 'mime', 'codec', 'channels', 'sample_rate', 'duration_ms',
        'declared_size_bytes', 'sha256', 'chunk_size_bytes', 'total_chunks', 'received_chunks', 'upload_status',
        'stored_path', 'stored_size_bytes', 'key_id', 'assembled_at', 'error', 'upload_started_at', 'assembling_since',
        'recovery_rounds', 'shared_file_of',
    ];

    /** @return BelongsTo<CaptureSession, $this> */
    public function captureSession(): BelongsTo
    {
        return $this->belongsTo(CaptureSession::class)->withTrashed();
    }

    /** Directory holding the raw upload parts (relative to the recordings disk). */
    public function partsDirectory(): string
    {
        return 'parts/'.$this->id;
    }

    public function isReady(): bool
    {
        return $this->upload_status === UploadStatus::Ready && $this->stored_path !== null;
    }

    /**
     * Never a recording in the library, however old: only what is left of a recording the person deleted and whose
     * media was erased, once the retention period is over, and an upload abandoned before it finished (its session
     * never finished either) that received no chunk for the retention period, and never less than a week: every chunk
     * moves updated_at, so a device that comes back online partway through keeps its upload.
     *
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        $idleSince = now()->subDays(max(app(SettingsRepository::class)->retentionDays(), self::ABANDONED_UPLOAD_MIN_DAYS));

        return static::query()->where(fn (Builder $query) => $query
            ->whereIn('capture_session_id', CaptureSession::erasedPastRetentionIds())
            ->orWhere(fn (Builder $abandoned) => $abandoned
                ->whereIn('upload_status', self::UNFINISHED_UPLOAD)
                ->where('updated_at', '<', $idleSince)
                ->whereIn('capture_session_id', DB::table('capture_sessions')->select('id')->whereIn('status', self::UNFINISHED_SESSION))));
    }

    /**
     * An abandoned upload that goes leaves its recording marked failed, so the library no longer shows it as uploading
     * (sessions:sweep-open only removes open sessions that never had a recording).
     */
    protected function pruning(): void
    {
        if (! in_array($this->upload_status->value, self::UNFINISHED_UPLOAD, true)) {
            return;
        }
        // withoutGlobalScopes() drops the workspace scope and SoftDeletes' own, so whereNull('deleted_at') keeps a session in Trash as it is.
        CaptureSession::query()->withoutGlobalScopes()->whereKey($this->capture_session_id)->whereNull('deleted_at')
            ->whereIn('status', self::UNFINISHED_SESSION)
            ->update(['status' => SessionStatus::Failed->value, 'updated_at' => now()]);
    }

    /**
     * The recording the stored file was encrypted for, which the file is bound to (RecordingCipher): this one, or since
     * STO-E the same person's earlier recording of the very same file, whose file it reads.
     */
    public function fileRecordingId(): string
    {
        return $this->shared_file_of ?? $this->id;
    }

    public function deleteFiles(): void
    {
        // Neither throws: missing files must never block deletion or pruning.
        $files = app(RecordingFiles::class);
        if ($this->stored_path !== null && $this->stored_path !== '') {
            $this->releaseStoredFile($files);
        }
        $files->eraseFolder($this->partsDirectory());
    }

    /**
     * The stored file goes only when no other recording reads it (STO-E: the same person's duplicate uploads share one
     * file). While one does, it keeps the file and, if this one carried its bytes, the next carries them from now on
     * (one still in use before one in Trash, SharedFiles::nextCarrier()), so the person's storage still counts the file
     * once. A failed check keeps the file: an orphan costs space, a file erased under another recording costs its audio.
     */
    private function releaseStoredFile(RecordingFiles $files): void
    {
        try {
            $path = (string) $this->stored_path;
            $heir = app(SharedFiles::class)->nextCarrier($path, $this->id);
            if ($heir === null) {
                $files->erase($path);

                return;
            }
            if ((int) $this->stored_size_bytes > 0 && ! static::query()->where('stored_path', $path)->where('stored_size_bytes', '>', 0)->exists()) {
                $heir->update(['stored_size_bytes' => $this->stored_size_bytes]);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    protected static function booted(): void
    {
        static::deleted(fn (Recording $recording) => $recording->deleteFiles());
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'role' => RecordingRole::class,
            'upload_status' => UploadStatus::class,
            'received_chunks' => 'array',
            'channels' => 'integer',
            'sample_rate' => 'integer',
            'duration_ms' => 'integer',
            'declared_size_bytes' => 'integer',
            'chunk_size_bytes' => 'integer',
            'total_chunks' => 'integer',
            'stored_size_bytes' => 'integer',
            'assembled_at' => 'datetime',
            'upload_started_at' => 'datetime',
            'assembling_since' => 'datetime',
            'recovery_rounds' => 'integer',
        ];
    }
}
