<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\SttProviderKey;
use App\Enums\TranscriptErrorCode;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Services\RiyalWords;
use App\Support\UnsureMarkers;
use App\Support\UrduText;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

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

    /**
     * A finished English text gets its riyals back at the moment it is finished, however it came in (App\Services\RiyalWords).
     * Keeps the folded copy that search reads in step with the text (App\Support\UrduText).
     */
    protected static function booted(): void
    {
        static::saving(function (Transcript $transcript): void {
            if ($transcript->isDirty('status') && $transcript->status === TranscriptStatus::Completed) {
                // The words the engine wrote are always saved: a mistake in here costs only the mended word.
                rescue(fn () => RiyalWords::mend($transcript));
            }
            if ($transcript->isDirty('text') || ($transcript->search_text === null && $transcript->text !== null)) {
                $transcript->search_text = $transcript->text === null ? null : UrduText::fold($transcript->searchable());
            }
        });
    }

    /** What a search reads of the transcript itself: its text without marks, then what the engine wrote where a price was mended (RiyalWords). */
    public function searchable(): string
    {
        return implode("\n", [UnsureMarkers::restyle((string) $this->text, 'off'), ...array_filter(array_map(RiyalWords::heardLine(...), $this->segments ?? []))]);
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

    /**
     * Whether somebody else went on with this run since it was read: [$now], its row under a lock, is finished now, or
     * runs on another engine or as another job. A job number that came in meanwhile is this run's own, and one that was
     * only marked failed meanwhile still takes its words when they come after all.
     */
    public function wentOn(self $now): bool
    {
        $job = $this->getOriginal('provider_job_id');

        return ($now->status === TranscriptStatus::Completed && $this->getOriginal('status') !== TranscriptStatus::Completed)
            || $now->provider !== $this->getOriginal('provider') || ($job !== null && $now->provider_job_id !== $job);
    }

    /**
     * Changes the notes kept beside the words (`meta`) as they are now, read under the row's lock: two saves at the same
     * moment follow each other, and both stay. Nothing happens when the transcript is gone.
     *
     * @param  Closure(array<string, mixed>, self): array<string, mixed>  $change  gets the notes and the fresh transcript
     */
    public function changeMeta(Closure $change): void
    {
        DB::transaction(function () use ($change): void {
            $now = self::query()->whereKey($this->getKey())->lockForUpdate()->first();
            if ($now === null) {
                return;
            }
            $meta = $now->meta ?? [];
            $changed = $change($meta, $now);
            if ($changed !== $meta) {
                $now->forceFill(['meta' => $changed])->save();
            }
            $this->setRawAttributes($now->getAttributes(), true);
        });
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
     * How much of a transcript's text a Library row reads (characters): the console's Library loads only this much
     * (CaptureSessionsTable), so the API reads the same start and both count the same speakers.
     */
    public const PREVIEW_HEAD_CHARS = 600;

    /**
     * preview() of a transcript's [$text] ("Label: words" lines, TranscriptEditor::plainText). Only a known label or a
     * named one at a line's start is a speaker; any other colon is words.
     *
     * @param  array<string, string>  $names
     */
    public static function previewOf(string $text, array $names = [], int $length = 160): string
    {
        $head = self::speakerLines($text, $names);
        $said = [];
        foreach ($head['lines'] as [$label, $words]) {
            if ($words !== '') {
                $said[] = self::spokenBy($label, $words, $head['speakers'], $names);
            }
        }

        return UnsureMarkers::cut(trim(implode("\n", $said)), $length);
    }

    /**
     * The start of [$text] (its first PREVIEW_HEAD_CHARS characters) as one [label, words] a stored line, in order, so
     * line i is the transcript's line i (a view's line i too); the label is null where no speaker starts the line. And
     * how many speakers those lines name: a row names nobody when one spoke.
     *
     * @param  array<string, string>  $names
     * @return array{lines: list<array{0: string|null, 1: string}>, speakers: int}
     */
    public static function speakerLines(string $text, array $names = []): array
    {
        $lines = [];
        $head = mb_substr($text, 0, self::PREVIEW_HEAD_CHARS);
        foreach (preg_split('/\R/u', mb_strlen($head) < self::PREVIEW_HEAD_CHARS ? $head : UnsureMarkers::closed($head)) ?: [] as $line) {
            $line = ltrim($line); // "Speaker: " of which the rest is cut names the speaker, and is no words
            $label = preg_match('/^([^:\n]{1,60}): (.*)$/u', $line, $m) === 1 && (preg_match(self::SPEAKER_LABEL, $m[1]) === 1 || array_key_exists($m[1], $names)) ? $m[1] : null;
            $lines[] = [$label, trim($label !== null ? $m[2] : $line)];
        }

        return ['lines' => $lines, 'speakers' => count(array_unique(array_filter(array_column($lines, 0), fn (?string $l): bool => $l !== null)))];
    }

    /**
     * One line of a row's preview: the words alone when one person spoke or the line names nobody, else "Name: words"
     * with the speaker's name where known ([$names]), or the label.
     *
     * @param  array<string, string>  $names
     */
    public static function spokenBy(?string $label, string $words, int $speakers, array $names = []): string
    {
        if ($label === null || $speakers < 2) {
            return $words;
        }
        $name = trim((string) ($names[$label] ?? ''));

        return ($name !== '' ? $name : $label).': '.$words;
    }

    /**
     * Never a transcript of a recording in the library, however old: only what is left of a recording the person
     * deleted and whose media was erased, once the retention period is over.
     *
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        return static::query()->whereIn('capture_session_id', CaptureSession::erasedPastRetentionIds());
    }

    /**
     * The runs an engine took of this transcript, over every start of it: `attempts` begins at 0 again when the language
     * is forced, the heard language has another engine or somebody presses Retry, so the runs before that are kept in
     * `meta.earlier_runs` (BW-114). The usage ledger names a run by it where the engine gives no job id.
     */
    public function runNumber(): int
    {
        return $this->earlierRunCount() + (int) $this->attempts;
    }

    public function earlierRunCount(): int
    {
        return (int) (($this->meta ?? [])['earlier_runs'] ?? 0);
    }

    /** @return array{earlier_runs?: int} for `meta` when `attempts` begins at 0 again; nothing before the first run */
    public function earlierRuns(): array
    {
        $runs = $this->runNumber();

        return $runs > 0 ? ['earlier_runs' => $runs] : [];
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
