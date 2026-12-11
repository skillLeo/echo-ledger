<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\RetranscribeStatus;
use App\Enums\SessionStatus;
use App\Enums\TranscriptErrorCode;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Models\CaptureSession;
use App\Models\RetranscribeJob;
use App\Models\Transcript;
use App\Models\User;
use App\Stt\LanguageChoice;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Improve a transcript (since 2.1, RTX-01; docs/API.md "Improve a transcript"): the recording is transcribed again and
 * the better transcript replaces the current one when it is done; until then the current one stays as it is.
 *
 * - One job per recording at a time: asking again while one waits or runs returns that job.
 * - The language is the recording's own unless the person picks one; nothing here ever picks English by itself.
 * - The job's state and progress are kept for the apps ([RetranscribeJob::toApi]); a run that fails says so.
 * - The transcript it replaces is kept as an earlier version for [KEEP_DAYS] days, one per engine, and the person can
 *   switch back ([useVersion]); transcripts:prune-versions removes it after that.
 * - Nothing here logs transcript text.
 */
final class TranscriptImprover
{
    /** How long the transcript an Improve replaced is kept as a version. */
    public const KEEP_DAYS = 30;

    /** Speakers: null = Auto, 2, or 3 for "3 or more". */
    public const SPEAKERS = [2, 3];

    /**
     * Starts an Improve, or returns the one already waiting or running. [$choice]: `language` (absent = the recording's
     * own language; null or "auto" = Auto; else a code) and `speakers` (null, 2 or 3).
     *
     * @param  array{language?: string|null, speakers?: int|null}  $choice
     * @return array{0: RetranscribeJob, 1: bool} the job, and whether it started now
     */
    public function start(CaptureSession $session, array $choice = [], ?User $actor = null): array
    {
        return Cache::lock('retranscribe:'.$session->id, 30)->block(10, function () use ($session, $choice, $actor): array {
            $running = $this->running($session);
            if ($running instanceof RetranscribeJob) {
                return [$running, false];
            }
            $session->refresh();
            $language = array_key_exists('language', $choice) ? LanguageChoice::normalize($choice['language']) : LanguageChoice::normalize($session->language);
            $speakers = in_array($choice['speakers'] ?? null, self::SPEAKERS, true) ? $choice['speakers'] : null;
            $final = $session->finalTranscript;
            $previous = $final?->status === TranscriptStatus::Completed ? $final : null;
            // An earlier version the console or an older app left as the second version stays one, and the run takes
            // the second version's place.
            $this->keepAlternate($session);
            $run = app(Retranscriber::class)->startAs($session, $language, $actor, $speakers !== null ? ['speakers' => $speakers] : []);
            $job = RetranscribeJob::query()->create([
                'capture_session_id' => $session->id,
                'user_id' => $actor !== null ? $actor->id : $session->user_id,
                'transcript_id' => $run->id,
                'previous_transcript_id' => $previous?->id,
                'status' => RetranscribeStatus::Waiting,
                'progress' => 0,
                'language' => $language,
                'speakers' => $speakers,
                'minutes' => self::minutes($session),
                'started_at' => now(),
            ]);

            return [$this->refresh($job), true];
        });
    }

    /** The job waiting or running for [$session] now, brought up to date; null when there is none. */
    public function running(CaptureSession $session): ?RetranscribeJob
    {
        $jobs = RetranscribeJob::query()->where('capture_session_id', $session->id)
            ->whereIn('status', [RetranscribeStatus::Waiting->value, RetranscribeStatus::Running->value])->orderByDesc('created_at')->get();
        foreach ($jobs as $job) {
            $job = $this->refresh($job);
            if ($job->status->isActive()) {
                return $job;
            }
        }
        // A run started without a job (the console's Re-transcribe as) counts too: it gets one, so it is not run twice.
        $run = $session->transcripts()->where('kind', TranscriptKind::Alternate->value)
            ->whereNotIn('status', [TranscriptStatus::Completed->value, TranscriptStatus::Failed->value])->first();
        if ($run instanceof Transcript && ($run->meta['promote_when_done'] ?? false) === true) {
            return $this->refresh(RetranscribeJob::query()->create([
                'capture_session_id' => $session->id,
                'user_id' => $session->user_id,
                'transcript_id' => $run->id,
                'previous_transcript_id' => $session->finalTranscript?->id,
                'status' => RetranscribeStatus::Waiting,
                'language' => $run->language,
                'speakers' => is_int($run->meta['speakers'] ?? null) ? $run->meta['speakers'] : null,
                'minutes' => self::minutes($session),
                'started_at' => $run->created_at,
            ]));
        }

        return null;
    }

    /** The newest job of [$session] (waiting, running or finished), brought up to date; null when there was none. */
    public function latest(CaptureSession $session): ?RetranscribeJob
    {
        $job = $this->running($session)
            ?? RetranscribeJob::query()->where('capture_session_id', $session->id)->orderByDesc('created_at')->first();

        return $job instanceof RetranscribeJob ? $this->refresh($job) : null;
    }

    /**
     * Stops a waiting or running job: its run is removed (and the engine's copy with it), the transcript stays as it
     * was. A recording that had no finished transcript cannot be stopped this way (its run is its only transcript).
     */
    public function cancel(RetranscribeJob $job): RetranscribeJob
    {
        $job = $this->refresh($job);
        if (! $job->status->isActive()) {
            return $job;
        }
        $run = $job->transcript_id !== null ? Transcript::query()->find($job->transcript_id) : null;
        if ($run instanceof Transcript && $run->kind !== TranscriptKind::Alternate) {
            throw new RuntimeException('This transcript is the recording\'s only one, so it cannot be stopped.');
        }
        if ($run instanceof Transcript) {
            app(Retranscriber::class)->discard($run);
        }
        $job->update(['status' => RetranscribeStatus::Cancelled, 'finished_at' => now()]);

        return $job;
    }

    /** A run finished or failed ([TranscriptStore]): its job, if it has one, says so at once. */
    public function settle(Transcript $run): void
    {
        RetranscribeJob::query()->where('transcript_id', $run->id)
            ->whereIn('status', [RetranscribeStatus::Waiting->value, RetranscribeStatus::Running->value])
            ->get()->each(fn (RetranscribeJob $job): RetranscribeJob => $this->refresh($job));
    }

    /** Brings a waiting or running job up to date with its run; a finished job is left as it is. */
    public function refresh(RetranscribeJob $job): RetranscribeJob
    {
        if (! $job->status->isActive()) {
            return $job;
        }
        $run = $job->transcript_id !== null ? Transcript::query()->find($job->transcript_id) : null;
        $attributes = match (true) {
            $run === null => ['status' => RetranscribeStatus::Failed, 'error_code' => TranscriptErrorCode::Interrupted->value, 'finished_at' => now()],
            $run->status === TranscriptStatus::Completed => ['status' => RetranscribeStatus::Done, 'progress' => 100, 'error_code' => null,
                'finished_at' => $run->completed_at ?? now()],
            $run->status === TranscriptStatus::Failed => ['status' => RetranscribeStatus::Failed,
                'error_code' => $run->error_code ?: TranscriptErrorCode::Interrupted->value, 'finished_at' => now()],
            $run->status === TranscriptStatus::Pending => ['status' => $job->status === RetranscribeStatus::Running ? RetranscribeStatus::Running : RetranscribeStatus::Waiting],
            default => ['status' => RetranscribeStatus::Running, 'progress' => max($job->progress, $this->estimate($run, $job))],
        };
        $job->fill($attributes);
        if ($job->isDirty()) {
            $job->save();
        }

        return $job;
    }

    /**
     * The recording's transcript and its earlier versions, newest first: the current one, those an Improve replaced
     * (kept [KEEP_DAYS] days) and a finished second version.
     *
     * @return list<array<string, mixed>>
     */
    public function versions(CaptureSession $session): array
    {
        $running = $this->running($session)?->transcript_id;

        return $session->transcripts()
            ->whereIn('kind', [TranscriptKind::Final->value, TranscriptKind::Previous->value, TranscriptKind::Alternate->value])
            ->where('status', TranscriptStatus::Completed->value)
            ->get()
            ->reject(fn (Transcript $t): bool => $t->id === $running || ($t->kind === TranscriptKind::Previous && ! self::stillKept($t)))
            ->sortByDesc(fn (Transcript $t): array => [$t->kind === TranscriptKind::Final ? 1 : 0, $t->completed_at?->getTimestamp() ?? 0])
            ->map(fn (Transcript $t): array => [
                'transcript_id' => $t->id,
                'current' => $t->kind === TranscriptKind::Final,
                'language' => $t->language,
                'provider' => $t->provider,
                'provider_label' => $t->providerKey()?->getLabel(),
                'completed_at' => $t->completed_at?->copy()->utc()->toAtomString(),
                'kept_until' => $t->kind === TranscriptKind::Final ? null : self::keptUntil($t)?->copy()->utc()->toAtomString(),
            ])->values()->all();
    }

    /**
     * Makes an earlier version the recording's transcript again; the one it replaces becomes an earlier version, kept
     * [KEEP_DAYS] days from now. Not while an Improve waits or runs.
     */
    public function useVersion(CaptureSession $session, string $transcriptId): void
    {
        if ($this->running($session) instanceof RetranscribeJob) {
            throw new RuntimeException('busy');
        }
        $target = $session->transcripts()->whereKey($transcriptId)
            ->whereIn('kind', [TranscriptKind::Previous->value, TranscriptKind::Alternate->value])
            ->where('status', TranscriptStatus::Completed->value)->first();
        if (! $target instanceof Transcript || ($target->kind === TranscriptKind::Previous && ! self::stillKept($target))) {
            throw new RuntimeException('not_a_version');
        }
        DB::transaction(function () use ($session, $target): void {
            $final = $session->transcripts()->where('kind', TranscriptKind::Final->value)->first();
            // (session, kind, provider) is unique: the current one is parked while the two change places.
            if ($final instanceof Transcript) {
                DB::table('transcripts')->where('id', $final->id)->update(['kind' => 'swap']);
            }
            DB::table('transcripts')->where('id', $target->id)->update(['kind' => TranscriptKind::Final->value, 'updated_at' => now()]);
            if ($final instanceof Transcript) {
                $this->keep($final->refresh());
            }
            $session->update(['status' => SessionStatus::Completed, 'final_provider' => $target->provider]);
            $session->touch();
        });
    }

    /**
     * After a run replaced the recording's transcript ([Retranscriber::choose] made the old one the second version):
     * the old one is kept as an earlier version for [KEEP_DAYS] days.
     */
    public function keepReplaced(CaptureSession $session): void
    {
        $this->keepAlternate($session);
    }

    /** Removes the earlier versions whose [KEEP_DAYS] days are over; returns how many went. */
    public function prune(): int
    {
        $removed = 0;
        Transcript::query()->where('kind', TranscriptKind::Previous->value)->select(['id', 'kind', 'meta', 'created_at', 'completed_at'])
            ->chunkById(200, function ($rows) use (&$removed): void {
                foreach ($rows as $row) {
                    if (! self::stillKept($row)) {
                        $full = Transcript::query()->find($row->id);
                        if ($full instanceof Transcript) {
                            app(Retranscriber::class)->discard($full);
                            $removed++;
                        }
                    }
                }
            });

        return $removed;
    }

    /** A finished second version that is not a run waiting or running becomes an earlier version, kept from now. */
    private function keepAlternate(CaptureSession $session): void
    {
        $alternate = $session->transcripts()->where('kind', TranscriptKind::Alternate->value)->where('status', TranscriptStatus::Completed->value)->first();
        if ($alternate instanceof Transcript) {
            $this->keep($alternate);
        }
    }

    /** [$transcript] becomes an earlier version until [KEEP_DAYS] days from now; an older one of the same engine goes. */
    private function keep(Transcript $transcript): void
    {
        $older = $transcript->captureSession->transcripts()->where('kind', TranscriptKind::Previous->value)
            ->where('provider', $transcript->provider)->whereKeyNot($transcript->id)->get();
        $older->each(fn (Transcript $t) => app(Retranscriber::class)->discard($t));
        DB::table('transcripts')->where('id', $transcript->id)->update([
            'kind' => TranscriptKind::Previous->value,
            'meta' => json_encode([...($transcript->meta ?? []), 'kept_until' => now()->addDays(self::KEEP_DAYS)->utc()->toAtomString()]),
            'updated_at' => now(),
        ]);
    }

    private static function keptUntil(Transcript $transcript): ?Carbon
    {
        $until = $transcript->meta['kept_until'] ?? null;

        return is_string($until) ? Carbon::parse($until) : null;
    }

    /** An earlier version is kept until its date; one without a date (made before it was kept) counts from when it was made. */
    private static function stillKept(Transcript $transcript): bool
    {
        $until = self::keptUntil($transcript) ?? ($transcript->completed_at ?? $transcript->created_at)->copy()->addDays(self::KEEP_DAYS);

        return $until->isFuture();
    }

    /** Minutes of the plan it uses: the recording's length, rounded up (at least one). */
    public static function minutes(CaptureSession $session): int
    {
        $ms = (int) ($session->duration_ms ?? $session->recordings()->where('role', 'primary')->value('duration_ms') ?? 0);

        return max(1, (int) ceil($ms / 60000));
    }

    /**
     * How far a running job is, 5 to 95: the parts done of a recording made in parts, else the time it has run against
     * how long its engine usually takes for this length (TranscriptionSpeed), or a quarter of the length without a measure.
     */
    private function estimate(Transcript $run, RetranscribeJob $job): int
    {
        $parts = $run->meta['progress'] ?? null;
        if (is_array($parts) && (int) ($parts['chunks_total'] ?? 0) > 1) {
            $share = max(0, (int) ($parts['chunks_done'] ?? 0)) / max(1, (int) $parts['chunks_total']);
        } else {
            $audioSeconds = $job->minutes * 60;
            $speed = app(TranscriptionSpeed::class)->speedOf($run->provider);
            $expected = max(10.0, $speed !== null && $speed > 0 ? $audioSeconds / $speed : $audioSeconds / 4);
            $since = $run->attempt_started_at ?? $run->submitted_at ?? $job->started_at ?? $run->created_at;
            $share = $since->diffInSeconds(now(), true) / $expected;
        }

        return (int) max(5, min(95, 5 + floor(90 * $share)));
    }
}
