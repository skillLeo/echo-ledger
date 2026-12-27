<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Models\Concerns\BelongsToWorkspace;
use App\Models\Scopes\WorkspaceScope;
use Illuminate\Database\Eloquent\Casts\Attribute;

/**
 * A comparison run that stands beside another version of its engine (Compare engines, Accuracy Lab). `transcripts` holds one
 * run for each recording and engine, so a finished run moves here before the next version of its engine starts, and a
 * version picked while another one runs waits here for its turn, still without words (App\Services\Accuracy\EngineRuns).
 *
 * It reads as the comparison transcript it was (kind `trial`), so it is listed, scored and chosen like one, and it keeps its
 * id, so its rows in the usage ledger stay its own. It is never the recording's transcript, searched, shared or synced; it is
 * in the person's own "Export my data". Nothing searches its words, so unlike a transcript's they are encrypted; they go
 * with the recording.
 *
 * @property int $workspace_id
 * @property string $version the model it runs, by the name it is picked by (EnginePick); '' for one that has none
 */
class EngineRun extends Transcript
{
    use BelongsToWorkspace;

    protected $table = 'engine_runs';

    /** The other devices never see a run, so nothing of the recording changes for them. */
    protected $touches = [];

    /** No folded copy for search, which a transcript keeps. */
    protected static function booted(): void {}

    /**
     * The transcript [$id], wherever it is now: a comparison run keeps its id when it moves here. For the jobs that work on
     * a transcript by id, in any workspace.
     */
    public static function transcript(string $id): ?Transcript
    {
        return Transcript::query()->find($id) ?? self::query()->withoutGlobalScope(WorkspaceScope::class)->find($id);
    }

    /** It has not started: another version of its engine runs first. */
    public function waits(): bool
    {
        return $this->status === TranscriptStatus::Pending;
    }

    /** @return Attribute<TranscriptKind::Trial, never> */
    protected function kind(): Attribute
    {
        return Attribute::get(fn (): TranscriptKind => TranscriptKind::Trial);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        $casts = parent::casts();
        unset($casts['kind']);

        return [...$casts, 'text' => 'encrypted', 'segments' => 'encrypted:array', 'meta' => 'encrypted:array', 'error' => 'encrypted'];
    }
}
