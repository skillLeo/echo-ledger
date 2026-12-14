<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\URL;

/**
 * A For AI export of a large recording (AIX-01, since 2.1, docs/API.md "For AI, with screens"): made by a queued job,
 * stored encrypted on the recordings disk under `path` and deleted 24 hours after it is ready.
 *
 * @property string $id
 * @property int $user_id
 * @property int $workspace_id
 * @property string $capture_session_id
 * @property string $transcript_id
 * @property string $format ai_zip | ai_pdf
 * @property string $status making | ready | failed
 * @property string $filename
 * @property string|null $path
 * @property int|null $bytes
 * @property string|null $error
 * @property Carbon|null $expires_at
 * @property Carbon|null $completed_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class AiExport extends Model
{
    use HasUlids;

    public const HOURS = 24;

    /** A download link works this long at most (a fresh one each time the status is asked for). */
    public const LINK_MINUTES = 15;

    /** What a failed export says, the same words in every app. */
    public const FAILED = 'The export for AI could not be made. Try again.';

    /** What an export still being made after this long says (STALE in AiExports gives it up later). */
    public const SLOW_MINUTES = 15;

    public const SLOW = 'The export for AI is taking too long. Try again in a few minutes.';

    protected $fillable = ['user_id', 'workspace_id', 'capture_session_id', 'transcript_id', 'format', 'status', 'filename', 'path', 'bytes', 'error', 'expires_at', 'completed_at'];

    public function downloadable(): bool
    {
        return $this->status === 'ready' && $this->path !== null && $this->expires_at !== null && $this->expires_at->isFuture();
    }

    /** A signed link (no token needed) that works for 15 minutes, or until the export expires when that is sooner. */
    public function downloadUrl(): ?string
    {
        return $this->downloadable() && $this->expires_at !== null
            ? URL::temporarySignedRoute('ai-exports.download', $this->expires_at->copy()->min(now()->addMinutes(self::LINK_MINUTES)), ['export' => $this->id])
            : null;
    }

    /** Still being made after SLOW_MINUTES. */
    public function slow(): bool
    {
        return $this->status === 'making' && $this->created_at->lt(now()->subMinutes(self::SLOW_MINUTES));
    }

    public function mime(): string
    {
        return $this->format === 'ai_pdf' ? 'application/pdf' : 'application/zip';
    }

    /** @return array{id: string, status: string, url: string|null, filename: string, expires_at: string|null, error?: string} */
    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status,
            'url' => $this->downloadUrl(),
            'filename' => $this->filename,
            'expires_at' => $this->status === 'ready' ? $this->expires_at?->toAtomString() : null,
            ...($this->status === 'failed' ? ['error' => (string) ($this->error ?? self::FAILED)] : []),
        ];
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['bytes' => 'integer', 'workspace_id' => 'integer', 'expires_at' => 'datetime', 'completed_at' => 'datetime'];
    }
}
