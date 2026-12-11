<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\RetranscribeStatus;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One Improve (re-transcribe) of a recording (since 2.1, RTX-01): what was asked, where it is and how it ended. The run
 * itself is [transcript_id]; [previous_transcript_id] is the transcript the recording had when it started.
 *
 * @property string $id
 * @property string $capture_session_id
 * @property int|null $user_id
 * @property string|null $transcript_id
 * @property string|null $previous_transcript_id
 * @property RetranscribeStatus $status
 * @property int $progress
 * @property string|null $language null = Auto
 * @property int|null $speakers null = Auto, 2, or 3 for three or more
 * @property int|null $minutes the plan minutes it was estimated to use when it started; null when it bills nothing
 * @property string|null $error_code
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 * @property Carbon $created_at
 * @property-read CaptureSession $captureSession
 */
class RetranscribeJob extends Model
{
    use HasUlids;

    protected $fillable = [
        'capture_session_id', 'user_id', 'transcript_id', 'previous_transcript_id', 'status', 'progress', 'language',
        'speakers', 'minutes', 'error_code', 'started_at', 'finished_at',
    ];

    /** @return BelongsTo<CaptureSession, $this> */
    public function captureSession(): BelongsTo
    {
        return $this->belongsTo(CaptureSession::class);
    }

    /**
     * The job as the apps read it (docs/API.md "Improve a transcript").
     *
     * @return array<string, mixed>
     */
    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'session_id' => $this->capture_session_id,
            'status' => $this->status->value,
            'progress' => $this->progress,
            'language' => $this->language,
            'speakers' => $this->speakers,
            'minutes' => $this->minutes,
            'transcript_id' => $this->transcript_id,
            'previous_transcript_id' => $this->previous_transcript_id,
            'error_code' => $this->error_code,
            'started_at' => $this->started_at?->copy()->utc()->toAtomString(),
            'finished_at' => $this->finished_at?->copy()->utc()->toAtomString(),
        ];
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'status' => RetranscribeStatus::class,
            'progress' => 'integer',
            'speakers' => 'integer',
            'minutes' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }
}
