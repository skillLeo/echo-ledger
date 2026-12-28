<?php

declare(strict_types=1);

namespace App\Services\Accuracy;

use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Http\Resources\TranscriptResource;
use App\Jobs\ScoreAccuracyJob;
use App\Jobs\TranscribeFinalJob;
use App\Models\CaptureSession;
use App\Models\EngineRun;
use App\Models\Scopes\WorkspaceScope;
use App\Models\Transcript;
use App\Models\TranscriptRevision;
use App\Services\ProviderCopyEraser;
use App\Support\UrduText;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The comparison runs of a recording, several versions of one engine among them. A run is made as a `trial` transcript, of
 * which a recording holds one per engine; EngineRun holds the others: those that finished before another version started,
 * and those that wait for their turn.
 *
 * Every change of the runs of a recording happens with its row locked, so a version that waits starts once, whoever asks:
 * the run before it that ended (afterRun), Compare engines, or stt:reconcile, which finds what the others missed.
 */
final class EngineRuns
{
    /** stt:reconcile leaves a run that ended this short a while ago to its own job, which still finishes with it. */
    private const QUIET_MINUTES = 2;

    public function __construct(private readonly ProviderCopyEraser $eraser) {}

    /**
     * Every run of [$session], in the order they started; the ones that wait stand last.
     *
     * @return Collection<int, Transcript>
     */
    public function of(CaptureSession $session): Collection
    {
        return $session->engineRuns()->get()->toBase()->concat($session->trials()->get())
            ->sortBy(fn (Transcript $run): array => [$run instanceof EngineRun && $run->waits(), $run->created_at->getTimestamp(), $run->id])->values();
    }

    public function find(CaptureSession $session, string $id): ?Transcript
    {
        return $session->trials()->find($id) ?? $session->engineRuns()->find($id);
    }

    /** The run [$id] where it is now, taken for this transaction; null when it is gone or no run any more. Within lock(). */
    public function take(CaptureSession $session, string $id): ?Transcript
    {
        return $session->trials()->lockForUpdate()->find($id) ?? $session->engineRuns()->lockForUpdate()->find($id);
    }

    public function any(CaptureSession $session): bool
    {
        return $session->trials()->exists() || $session->engineRuns()->exists();
    }

    /**
     * The version of its engine a run is: the model it was started with, else the one the engine said it ran, so far as it
     * can be picked by name; '' for any other.
     */
    public static function version(Transcript $run): string
    {
        if ($run instanceof EngineRun) {
            return $run->version;
        }
        $engine = $run->providerKey();

        return $engine === null ? '' : (string) EnginePick::of($engine, EnginePick::choiceOf($run) ?? TranscriptResource::model($run))->model;
    }

    /**
     * Its engine has it, or has heard it once and is asked again (in another language): it is paid for, so it stays when its
     * version is asked for again. A run that was not sent yet costs nothing and gives way.
     */
    public static function atEngine(Transcript $run): bool
    {
        return ! $run->status->isTerminal() && ($run->status !== TranscriptStatus::Pending || $run->runNumber() > 0);
    }

    /**
     * The words of a run as its engine wrote them. The vocabulary rules are not put on a run; one from before still has them
     * in its words, with the engine's kept beside it.
     *
     * @return array{text: string|null, segments: list<array<string, mixed>>|null}
     */
    public static function written(Transcript $run): array
    {
        $original = $run instanceof EngineRun ? null : $run->revisions()->where('source', TranscriptRevision::ORIGINAL)->first();
        $words = $original ?? $run;

        return ['text' => $words->text, 'segments' => $words->segments];
    }

    /** Takes the recording for this transaction; null when it is gone. */
    public function lock(string $sessionId): ?CaptureSession
    {
        return CaptureSession::query()->withoutGlobalScopes()->whereKey($sessionId)->lockForUpdate()->first();
    }

    /** A run of [$pick] that waits for its turn, in place of the earlier run of the same version kept here. Within lock(). */
    public function wait(CaptureSession $session, EnginePick $pick, ?string $language): EngineRun
    {
        $session->engineRuns()->where('provider', $pick->engine->value)->where('version', (string) $pick->model)->delete();
        $run = (new EngineRun)->forceFill([
            'workspace_id' => $session->workspace_id,
            'capture_session_id' => $session->id,
            'provider' => $pick->engine->value,
            'version' => (string) $pick->model,
            'status' => TranscriptStatus::Pending,
            'language' => $language,
            // The model it runs, when one was picked; none runs the model set on Settings.
            'meta' => array_filter(['comparison' => true, 'model_choice' => $pick->model]),
        ]);
        $run->save();

        return $run;
    }

    /**
     * Starts what may start now: for each engine the run that has waited longest, once no other version of it is running.
     * The finished run it follows moves here first. Nothing starts for a recording in Trash.
     */
    public function next(string $sessionId): void
    {
        $started = DB::transaction(function () use ($sessionId): array {
            $session = $this->lock($sessionId);
            if ($session === null || $session->trashed()) {
                return [];
            }
            $started = [];
            foreach ($session->engineRuns()->where('status', TranscriptStatus::Pending->value)->orderBy('created_at')->orderBy('id')->get()->unique('provider') as $waiting) {
                $before = $session->trials()->where('provider', $waiting->provider);
                $current = (clone $before)->first();
                if ($current !== null) {
                    if (! $current->status->isTerminal()) {
                        continue;
                    }
                    // Read again with its lock: a score or a view may just be written on it.
                    $this->keep($session, (clone $before)->lockForUpdate()->firstOrFail());
                }
                $waiting->delete();
                (new Transcript)->setRelation('captureSession', $session)->forceFill([
                    'id' => $waiting->id,
                    'capture_session_id' => $session->id,
                    'kind' => TranscriptKind::Trial,
                    'provider' => $waiting->provider,
                    'status' => TranscriptStatus::Pending,
                    'language' => $waiting->language,
                    'meta' => $waiting->meta,
                ])->save();
                $started[] = $waiting->id;
            }

            return $started;
        }, 3);
        // Lost here, the run is pending without a job, which stt:reconcile queues again.
        foreach ($started as $id) {
            TranscribeFinalJob::dispatch($id);
        }
    }

    /**
     * At the end of the job that finished [$transcriptId], also when it failed: the next version of its engine may start. It
     * never fails that job; what goes wrong here is left to stt:reconcile.
     */
    public function afterRun(string $transcriptId): void
    {
        rescue(function () use ($transcriptId): void {
            $run = Transcript::query()->where('kind', TranscriptKind::Trial->value)->find($transcriptId, ['id', 'capture_session_id', 'status']);
            if ($run !== null && $run->status->isTerminal()) {
                $this->next($run->capture_session_id);
            }
        });
    }

    /** stt:reconcile: runs that wait although nothing of their engine runs any more (the run before was deleted, a job was lost). */
    public function startWaiting(int $limit = 50): void
    {
        EngineRun::query()->withoutGlobalScope(WorkspaceScope::class)->where('status', TranscriptStatus::Pending->value)
            ->whereIn('capture_session_id', CaptureSession::query()->withoutGlobalScopes()->whereNull('deleted_at')->select('id'))
            ->whereNotExists(fn (QueryBuilder $running) => $running->from('transcripts')
                ->whereColumn('transcripts.capture_session_id', 'engine_runs.capture_session_id')->whereColumn('transcripts.provider', 'engine_runs.provider')
                ->where('transcripts.kind', TranscriptKind::Trial->value)
                ->where(fn (QueryBuilder $q) => $q->whereNotIn('transcripts.status', [TranscriptStatus::Completed->value, TranscriptStatus::Failed->value])
                    ->orWhere('transcripts.updated_at', '>', now()->subMinutes(self::QUIET_MINUTES))))
            ->distinct()->limit($limit)->pluck('capture_session_id')
            ->each(fn (string $sessionId) => rescue(fn () => $this->next($sessionId)));
    }

    /** A kept run becomes the recording's transcript, under its id and with everything it had. [$kept] is taken (take). */
    public function toFinal(EngineRun $kept): void
    {
        // Quietly, as a comparison transcript becomes one: it is no new transcript to tell anybody about.
        (new Transcript)->forceFill([
            ...self::carried($kept),
            'kind' => TranscriptKind::Final,
            'search_text' => $kept->text === null ? null : UrduText::fold($kept->searchable()),
        ])->saveQuietly();
        $kept->delete();
    }

    /** Moves a finished run here, so that its place is free for another version. */
    private function keep(CaptureSession $session, Transcript $run): void
    {
        $this->eraser->scheduleFor($run); // the copy at its engine's company, when that is not erased yet
        $version = self::version($run);
        $session->engineRuns()->where('provider', $run->provider)->where('version', $version)->delete();
        (new EngineRun)->forceFill([...self::carried($run), ...self::written($run), 'workspace_id' => $session->workspace_id, 'version' => $version])->save();
        $run->setRelation('captureSession', $session)->delete();

        // A score written while it moved is lost with the row it was written on: a run without one is scored here.
        if ($run->status === TranscriptStatus::Completed && $session->hasReference() && ! AccuracyLab::isScored($session, $run)) {
            ScoreAccuracyJob::dispatch($session->id)->afterCommit();
        }
    }

    /** @return array<string, mixed> what a run takes with it from one table to the other */
    private static function carried(Transcript $run): array
    {
        // `attempts` too: the ledger names a run by it where the engine gives no job id (Transcript::runNumber).
        return $run->only(['id', 'capture_session_id', 'provider', 'status', 'language', 'text', 'segments', 'meta', 'error', 'error_code', 'attempts',
            'submitted_at', 'completed_at', 'created_at']);
    }
}
