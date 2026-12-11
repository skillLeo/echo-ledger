<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\SttProviderKey;
use App\Enums\TranscriptErrorCode;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Services\SettingsRepository;
use App\Support\UrduText;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Live or final transcript in the shared segment shape (docs/API.md "Segment").
 *
 * @property string $id
 * @property string $capture_session_id
 * @property TranscriptKind $kind
 * @property string $provider
 * @property TranscriptStatus $status
 * @property string|null $provider_job_id
 * @property string|null $provider_transcript_id
 * @property Carbon|null $provider_deleted_at
 * @property string|null $language
 * @property string|null $text
 * @property list<array<string, mixed>>|null $segments
 * @property array<string, mixed>|null $meta
 * @property string|null $error
 * @property string|null $error_code one of App\Enums\TranscriptErrorCode, set while the transcript is failed
 * @property int $attempts
 * @property Carbon|null $submitted_at
 * @property Carbon|null $completed_at
 * @property Carbon|null $attempt_started_at when the current run was started (since 2.0.0-p; null on older rows)
 * @property Carbon|null $edited_at set while the text differs from the provider's original
 * @property Carbon $created_at
 * @property string|null $search_text
 * @property-read CaptureSession $captureSession
 */
class Transcript extends Model
{
    use HasUlids, Prunable;

    /**
     * Adding, completing or failing a transcript bumps the session's updated_at, so `GET /api/library?since=` delivers
     * the change to the other devices (docs/API.md "Library & sync").
     *
     * @var list<string>
     */
    protected $touches = ['captureSession'];

    protected $fillable = [
        'capture_session_id', 'kind', 'provider', 'status', 'provider_job_id', 'provider_transcript_id',
        'provider_deleted_at', 'language', 'text', 'segments', 'meta', 'error', 'error_code', 'attempts', 'submitted_at', 'completed_at',
        'edited_at', 'attempt_started_at',
    ];

    /** Keeps the folded copy that search reads in step with the text (App\Support\UrduText). */
    protected static function booted(): void
    {
        static::saving(function (Transcript $transcript): void {
            if ($transcript->isDirty('text') || ($transcript->search_text === null && $transcript->text !== null)) {
                $transcript->search_text = $transcript->text === null ? null : UrduText::fold((string) $transcript->text);
            }
        });
    }

    /** @return BelongsTo<CaptureSession, $this> */
    public function captureSession(): BelongsTo
    {
        return $this->belongsTo(CaptureSession::class)->withTrashed();
    }

    /** @return HasMany<TranscriptRevision, $this> */
    public function revisions(): HasMany
    {
        return $this->hasMany(TranscriptRevision::class);
    }

    public function providerKey(): ?SttProviderKey
    {
        return SttProviderKey::tryFrom($this->provider);
    }

    /** Why it failed, in plain words for people (TranscriptErrorCode::plainWords); null unless it failed. */
    public function failureText(): ?string
    {
        return $this->status === TranscriptStatus::Failed ? TranscriptErrorCode::plainWords(TranscriptErrorCode::tryFrom((string) $this->error_code)) : null;
    }

    /**
     * The start of what was said for a Library row (LIST-07): nobody named when one person spoke, else each line starts
     * with the speaker's name where it is known ([$names], label => name, TranscriptEditor::speakerNames).
     *
     * @param  array<string, string>  $names
     */
    public function preview(int $length = 160, array $names = []): string
    {
        return self::previewOf((string) $this->text, $names, $length);
    }

    /** A speaker's label at the start of a stored line ("Speaker", "Speaker 2", "Speaker A", "Me", "Client"). */
    private const SPEAKER_LABEL = '/^(Speaker(?: [A-Za-z0-9]{1,3})?|Me|Client)$/';

    /**
     * preview() of a transcript's [$text] ("Label: words" lines, TranscriptNormalizer::plainText). Only a known label
     * or a named one at a line's start is a speaker; any other colon is words.
     *
     * @param  array<string, string>  $names
     */
    public static function previewOf(string $text, array $names = [], int $length = 160): string
    {
        $lines = [];
        foreach (preg_split('/\R/u', trim($text)) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $label = preg_match('/^([^:\n]{1,60}): (.*)$/u', $line, $m) === 1 && (preg_match(self::SPEAKER_LABEL, $m[1]) === 1 || array_key_exists($m[1], $names)) ? $m[1] : null;
            $lines[] = [$label, $label !== null ? trim($m[2]) : $line];
        }
        $speakers = count(array_unique(array_filter(array_column($lines, 0), fn (?string $l): bool => $l !== null)));
        $said = array_map(function (array $l) use ($speakers, $names): string {
            [$label, $words] = $l;
            if ($label === null || $speakers < 2) {
                return $words;
            }
            $name = trim((string) ($names[$label] ?? ''));

            return ($name !== '' ? $name : $label).': '.$words;
        }, $lines);

        return mb_strimwidth(trim(implode("\n", $said)), 0, $length, '…');
    }

    /** @return Builder<static> */
    public function prunable(): Builder
    {
        $days = app(SettingsRepository::class)->retentionDays();

        return static::query()->where('created_at', '<', now()->subDays($days));
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'kind' => TranscriptKind::class,
            'status' => TranscriptStatus::class,
            'segments' => 'array',
            'meta' => 'array',
            'attempts' => 'integer',
            'provider_deleted_at' => 'datetime',
            'submitted_at' => 'datetime',
            'completed_at' => 'datetime',
            'edited_at' => 'datetime',
            'attempt_started_at' => 'datetime',
        ];
    }
}
