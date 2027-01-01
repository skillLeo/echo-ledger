<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\RetranscribeStatus;
use App\Enums\SessionStatus;
use App\Enums\SttProviderKey;
use App\Enums\TranscriptErrorCode;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Exceptions\ApiError;
use App\Exceptions\RetranscribeRefused;
use App\Jobs\EngineFallbackJob;
use App\Models\CaptureSession;
use App\Models\RetranscribeJob;
use App\Models\Transcript;
use App\Models\User;
use App\Services\Usage\UsageLedger;
use App\Stt\LanguageChoice;
use App\Stt\LanguageRouter;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Improve a transcript (since 2.1, RTX-01; docs/API.md "Improve a transcript"): the recording is transcribed again and
 * the better transcript replaces the current one when it is done; until then the current one stays as it is.
 *
 * - One job per recording at a time: asking again while one waits or runs returns that job.
 * - The language is the recording's own unless the person picks one; nothing here ever picks English by itself.
 * - The job's state and progress are kept for the apps ([RetranscribeJob::toApi]); a run that fails says so.
 * - The transcript it replaces is kept as an earlier version for [KEEP_DAYS] days and the person can switch back
 *   ([useVersion]); transcripts:prune-versions removes it after that. One earlier version per engine: a newer one from
 *   the same engine takes its place, before its days are over.
 * - Starting, stopping and switching versions of one recording take turns (the `retranscribe:{id}` lock), and a run
 *   that finishes while it is stopped either finishes (the job is done) or is gone before it replaces anything.
 * - When a job ends, the person hears of it as of any transcript: Activity and the notification ([settle]). Only
 *   [settle] ends a job, once: a run whose row says finished is still taking the old transcript's place (or saying it
 *   failed), so the job shows 99% until then; [refresh] ends it itself only [SETTLE_AFTER_SECONDS] after the run ended.
 * - Nothing here logs transcript text.
 */
final class TranscriptImprover
{
    /** How long the transcript an Improve replaced is kept as a version. */
    public const KEEP_DAYS = 30;

    /** How long a request waits for another one about the same recording before it answers busy (tests make it 0). */
    public static int $lockWaitSeconds = 10;

    /** The job states of a job that waits or runs. */
    private const ACTIVE = [RetranscribeStatus::Waiting->value, RetranscribeStatus::Running->value];

    /** How long after its run ended a job still waits for [settle] before [refresh] ends it itself (a crash in between). */
    public const SETTLE_AFTER_SECONDS = 120;

    /**
     * How long a failed final transcript waits for the next engine (EngineFallbackJob) before it is handed on once more,
     * in case the job that hands it on crashed or never ran; if it has still not moved after the same wait again, the
     * Improve ends as the run failed.
     */
    public const FALLBACK_WAIT_SECONDS = 900;

    /** How often one recording is improved in 24 hours. */
    public const STARTS_A_DAY = 3;

    /** What a start over that says, in the apps and in the console. */
    public const TOO_OFTEN = 'You can improve a recording :count times a day. Try again tomorrow.';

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
        return self::lock($session)->block(self::$lockWaitSeconds, function () use ($session, $choice, $actor): array {
            $running = $this->running($session);
            if ($running instanceof RetranscribeJob) {
                return [$running, false];
            }
            $session->refresh();
            $language = array_key_exists('language', $choice) ? LanguageChoice::normalize($choice['language']) : LanguageChoice::normalize($session->language);
            $speakers = in_array($choice['speakers'] ?? null, self::SPEAKERS, true) ? $choice['speakers'] : null;
            $final = $session->finalTranscript;
            $previous = $final?->status === TranscriptStatus::Completed ? $final : null;
            if ($previous !== null) {
                self::assertNotTooOften($session);
            }
            // An earlier version the console or an older app left as the second version stays one, and the run takes
            // the second version's place: only once every check has passed, so a refused start leaves it as it was.
            $run = app(Retranscriber::class)->startAs($session, $language, $actor, $speakers !== null ? ['speakers' => $speakers] : [],
                fn () => $this->keepAlternate($session));
            $job = RetranscribeJob::query()->create([
                'capture_session_id' => $session->id,
                'user_id' => $actor !== null ? $actor->id : $session->user_id,
                'transcript_id' => $run->id,
                'previous_transcript_id' => $previous?->id,
                'status' => RetranscribeStatus::Waiting,
                'progress' => 0,
                'language' => $language,
                'speakers' => $speakers,
                'minutes' => $this->minutesOn($session->refresh(), SttProviderKey::tryFrom((string) $run->provider)),
                'started_at' => now(),
            ]);
            // A queue that runs at once may have ended the run before its job was there, so nothing settled it: it ends
            // now (one still to replace the transcript is left to the process finishing it, which finds the job now).
            $run->refresh();
            if (in_array($run->status, [TranscriptStatus::Completed, TranscriptStatus::Failed], true) && ! self::dueToReplace($run)) {
                $this->settle($run);
            }

            return [$this->refresh($job), true];
        });
    }

    /**
     * An engine is paid for each run, also for one that was stopped, so one recording starts at most STARTS_A_DAY of them
     * in 24 hours. A run that failed gave the person nothing and is not counted; nor does this ever stand in the way of a
     * recording that has no finished transcript yet.
     */
    private static function assertNotTooOften(CaptureSession $session): void
    {
        $started = RetranscribeJob::query()->where('capture_session_id', $session->id)->where('started_at', '>', now()->subDay())
            ->where('status', '!=', RetranscribeStatus::Failed->value)->count();
        if ($started >= self::STARTS_A_DAY) {
            throw new ApiError(409, 'improved_often', self::TOO_OFTEN, values: ['count' => self::STARTS_A_DAY]);
        }
    }

    /** The job waiting or running for [$session] now, brought up to date; null when there is none. */
    public function running(CaptureSession $session): ?RetranscribeJob
    {
        $jobs = RetranscribeJob::query()->where('capture_session_id', $session->id)
            ->whereIn('status', self::ACTIVE)->orderByDesc('created_at')->get();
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
                'minutes' => $this->minutesOn($session, SttProviderKey::tryFrom((string) $run->provider)),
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
     * What the apps read before and while they improve [$session] (GET /api/sessions/{id}/improve, and the session's
     * `improve`): the newest job, the plan minutes an Improve would use as the usage ledger counts them (null when it
     * bills nothing, and the apps hide "Uses about N min"), and whether Speakers means anything for it. Both describe the
     * engine an Improve would run on now ([engineFor]), worked out once.
     *
     * @return array{job: array<string, mixed>|null, estimate_minutes: int|null, speakers_supported: bool}
     */
    public function overview(CaptureSession $session): array
    {
        $engine = $this->engineFor($session);
        $channels = (int) ($session->recordings()->where('role', 'primary')->value('channels') ?? 1);

        return [
            'job' => $this->latest($session)?->toApi(),
            'estimate_minutes' => $this->minutesOn($session, $engine),
            // Only on one channel (a call's two channels already tell its sides apart), by an engine that tells speakers
            // apart (since 2.0.0-ag, REC-02, ElevenLabs and Soniox too; not Groq Whisper).
            'speakers_supported' => $channels < 2 && in_array($engine->value, LanguageRouter::SPEAKER_ENGINES, true),
        ];
    }

    /**
     * The engine an Improve of [$session] runs on if it starts now, as [Retranscriber::startAs] routes it: a recording with
     * a finished transcript in its own language (else its project's) by the final routing; one without (or audio only) as
     * Transcribe plans it. Groq when the person's own key transcribes (the Free plan), as TranscribeFinalJob switches it.
     */
    private function engineFor(CaptureSession $session): SttProviderKey
    {
        $final = $session->finalTranscript;
        if ($session->status === SessionStatus::AudioOnly || ! $final instanceof Transcript || $final->status !== TranscriptStatus::Completed) {
            return app(FinalTranscriptCoordinator::class)->plan($session)['provider'];
        }
        $language = LanguageChoice::normalize($session->language) ?? LanguageChoice::normalize($session->client?->language);
        $provider = app(LanguageRouter::class)->final($language, FinalTranscriptCoordinator::useCaseFor($session), $session)->provider;

        return FinalTranscriptCoordinator::needsOwnKey($session, $provider) ? SttProviderKey::Groq : $provider;
    }

    /**
     * The plan minutes a run of [$session] on [$engine] uses, as the usage ledger bills it (the length times the channels
     * the engine bills); null when nothing is billed (the person's own key, an engine on the device, no engine).
     */
    private function minutesOn(CaptureSession $session, ?SttProviderKey $engine): ?int
    {
        if ($engine === null || ! UsageLedger::isBillable($engine) || FinalTranscriptCoordinator::needsOwnKey($session, $engine)) {
            return null;
        }
        $primary = $session->recordings()->where('role', 'primary')->first(['duration_ms', 'channels']);
        $ms = (int) ($primary->duration_ms ?? $session->duration_ms ?? 0);

        return (int) ceil(max(0, $ms) / 60000) * UsageLedger::estimatedChannels($engine, (int) ($primary->channels ?? 1));
    }

    /**
     * Stops the job waiting or running for [$session]: its run is removed (and the engine's copy with it), the transcript
     * stays as it was. A run that finished meanwhile is not removed: 409 not_running, and its job is done once it has
     * replaced the transcript. A recording that had no finished transcript cannot be stopped this way (its run is its only
     * transcript). Takes turns with start and useVersion.
     */
    public function cancel(CaptureSession $session): RetranscribeJob
    {
        return self::lock($session)->block(self::$lockWaitSeconds, function () use ($session): RetranscribeJob {
            $active = $this->running($session);
            if (! $active instanceof RetranscribeJob) {
                throw new RetranscribeRefused('not_running', 'Nothing is being improved for this recording.');
            }

            return DB::transaction(function () use ($active): RetranscribeJob {
                // Read again under row locks: the run's own completion (TranscriptStore::complete) may have just finished.
                $job = RetranscribeJob::query()->whereKey($active->id)->lockForUpdate()->firstOrFail();
                $run = $job->transcript_id !== null ? Transcript::query()->whereKey($job->transcript_id)->lockForUpdate()->first() : null;
                if (! $job->status->isActive() || $run?->status === TranscriptStatus::Completed) {
                    throw new RetranscribeRefused('not_running', 'Nothing is being improved for this recording.');
                }
                if ($run instanceof Transcript && $run->kind !== TranscriptKind::Alternate) {
                    throw new RetranscribeRefused('cannot_cancel', 'This transcript is the recording\'s only one, so it cannot be stopped.');
                }
                if ($run instanceof Transcript) {
                    app(Retranscriber::class)->discard($run);
                }
                $job->update(['status' => RetranscribeStatus::Cancelled, 'finished_at' => now()]);

                return $job;
            });
        });
    }

    /**
     * A run finished or failed ([TranscriptStore], the queue's failed handler, EngineFallbackJob): its job, if it has
     * one, ends now, and the person hears of it. A final transcript that failed is first handed to the next engine
     * (ActivityFeed::fallsBack): its job runs on until [$fallbackOver], when no engine is left or none will try.
     * The final transcript's own Activity items come from its events (ActivityFeed::transcriptChanged); a run as the
     * second version has none (it becomes the transcript in SQL, Retranscriber::choose), so they are posted here, once:
     * only by the call that ended the job (a stop, or another settle, that came first leaves it as it is).
     */
    public function settle(Transcript $run, bool $fallbackOver = false): void
    {
        if (! $fallbackOver && self::fallingBack($run)) {
            return;
        }
        // A run as the second version, also once it has become the transcript.
        $asVersion = $run->kind !== TranscriptKind::Final || ($run->meta['promote_when_done'] ?? false) === true;
        RetranscribeJob::query()->where('transcript_id', $run->id)
            ->whereIn('status', self::ACTIVE)
            ->get()->each(function (RetranscribeJob $job) use ($run, $asVersion): void {
                if ($this->end($job) && $asVersion) {
                    $this->announce($job->refresh(), $run);
                }
            });
    }

    /**
     * Ends [$job] as its run ended (done, failed, or failed `interrupted` when the run is gone); false when the run has not
     * ended, or the job had already ended: one UPDATE that changes only a job still waiting or running, so a stop that
     * came first stays `cancelled` and only one caller announces it.
     */
    private function end(RetranscribeJob $job): bool
    {
        $run = $job->transcript_id !== null ? Transcript::query()->find($job->transcript_id) : null;
        $attributes = match (true) {
            $run === null => ['status' => RetranscribeStatus::Failed->value, 'error_code' => TranscriptErrorCode::Interrupted->value, 'finished_at' => now()],
            // The text from before the person asked came back, for no engine wrote the new one (TranscriptStore::restoreFirst).
            $run->status === TranscriptStatus::Completed && ($run->meta['kept_first']['earlier'] ?? false) === true => ['status' => RetranscribeStatus::Failed->value,
                'error_code' => ($run->meta['kept_first']['reason'] ?? null) ?: TranscriptErrorCode::Interrupted->value, 'finished_at' => now()],
            $run->status === TranscriptStatus::Completed => ['status' => RetranscribeStatus::Done->value, 'progress' => 100, 'error_code' => null,
                'finished_at' => $run->completed_at ?? now()],
            $run->status === TranscriptStatus::Failed => ['status' => RetranscribeStatus::Failed->value,
                'error_code' => $run->error_code ?: TranscriptErrorCode::Interrupted->value, 'finished_at' => now()],
            default => null,
        };

        return $attributes !== null && RetranscribeJob::query()->whereKey($job->id)->whereIn('status', self::ACTIVE)->update($attributes) === 1;
    }

    /** "Transcript ready" or "Transcription failed" for a job that ended, to its recording's person. */
    private function announce(RetranscribeJob $job, Transcript $run): void
    {
        $session = CaptureSession::acrossPeople()->whereKey($job->capture_session_id)->first();
        if (! $session instanceof CaptureSession) {
            return;
        }
        $feed = app(ActivityFeed::class);
        match ($job->status) {
            RetranscribeStatus::Done => $feed->transcriptReady($session),
            RetranscribeStatus::Failed => $feed->transcriptFailed($run, $session),
            default => null,
        };
    }

    /**
     * Brings a waiting or running job up to date with its run (a finished job is left as it is); it does not end one while
     * [settle] may still come. A run whose row says finished or failed is still replacing the transcript, or about to say
     * it failed (TranscriptStore commits the row first): its job runs on, at 99% when it finished, until [settle] ends it,
     * or until [SETTLE_AFTER_SECONDS] after the run ended, when the process that should have settled it stopped in
     * between: then a finished second version still due to replace the transcript replaces it first ([promote]). A run
     * that is gone fails the job (`interrupted`). A failed final transcript that goes to the next engine is running; after
     * [FALLBACK_WAIT_SECONDS] with no move it is handed on once more ([handOnAgain]), and only if it is still failed on
     * the same engine after that wait again does the job end as it failed.
     */
    public function refresh(RetranscribeJob $job): RetranscribeJob
    {
        if (! $job->status->isActive()) {
            return $job;
        }
        $run = $job->transcript_id !== null ? Transcript::query()->find($job->transcript_id) : null;
        if ($run === null) {
            $this->end($job);

            return $job->refresh();
        }
        // A failed final transcript waiting for the next engine has not ended, unless it was handed on once more and
        // still did not move.
        $stuck = self::fallingBack($run) && $run->updated_at->diffInSeconds(now(), true) >= self::FALLBACK_WAIT_SECONDS
            && ! $this->handOnAgain($run);
        $ended = in_array($run->status, [TranscriptStatus::Completed, TranscriptStatus::Failed], true) && (! self::fallingBack($run) || $stuck);
        if ($ended && ($run->completed_at ?? $run->updated_at)->diffInSeconds(now(), true) >= self::SETTLE_AFTER_SECONDS) {
            $this->promote($run);
            $this->settle($run, fallbackOver: true);

            return $job->refresh();
        }
        $attributes = match (true) {
            $ended && $run->status === TranscriptStatus::Completed => ['status' => RetranscribeStatus::Running, 'progress' => max($job->progress, 99)],
            $ended, self::fallingBack($run) => ['status' => RetranscribeStatus::Running],
            $run->status === TranscriptStatus::Pending => ['status' => $job->status === RetranscribeStatus::Running ? RetranscribeStatus::Running : RetranscribeStatus::Waiting],
            default => ['status' => RetranscribeStatus::Running, 'progress' => max($job->progress, $this->estimate($run, $job))],
        };
        $job->fill($attributes);
        if ($job->isDirty()) {
            // Only while it still waits or runs: a stop or a settle that came meanwhile stays as it is.
            $dirty = array_map(fn (mixed $value): mixed => $value instanceof RetranscribeStatus ? $value->value : $value, $job->getDirty());
            RetranscribeJob::query()->whereKey($job->id)->whereIn('status', self::ACTIVE)->update($dirty);
            $job->refresh();
        }

        return $job;
    }

    /**
     * A finished second version due to replace the transcript (Improve, Re-transcribe as) that has not, because the
     * process finishing it stopped before [Retranscriber::choose]: it replaces it now, and the old one is kept.
     */
    private function promote(Transcript $run): void
    {
        if (self::dueToReplace($run) && app(Retranscriber::class)->choose($run)) {
            $this->keepReplaced($run->captureSession);
        }
    }

    /** A finished second version that is to replace the transcript and has not yet ([Retranscriber::choose]). */
    private static function dueToReplace(Transcript $run): bool
    {
        return $run->kind === TranscriptKind::Alternate && $run->status === TranscriptStatus::Completed && ($run->meta['promote_when_done'] ?? false) === true;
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
     * [KEEP_DAYS] days from now. Not while an Improve waits or runs; takes turns with start and cancel.
     */
    public function useVersion(CaptureSession $session, string $transcriptId): void
    {
        self::lock($session)->block(self::$lockWaitSeconds, function () use ($session, $transcriptId): void {
            if ($this->running($session) instanceof RetranscribeJob) {
                throw new RetranscribeRefused('busy', 'Wait until the transcript is improved, or stop it, then switch versions.');
            }
            DB::transaction(function () use ($session, $transcriptId): void {
                $target = $session->transcripts()->whereKey($transcriptId)
                    ->whereIn('kind', [TranscriptKind::Previous->value, TranscriptKind::Alternate->value])
                    ->where('status', TranscriptStatus::Completed->value)->lockForUpdate()->first();
                if (! $target instanceof Transcript || ($target->kind === TranscriptKind::Previous && ! self::stillKept($target))) {
                    throw new RetranscribeRefused('not_found', 'That version is not kept any more.');
                }
                $final = $session->transcripts()->where('kind', TranscriptKind::Final->value)->lockForUpdate()->first();
                VoiceNames::follow($session, $final, $target); // before they change places, as in Retranscriber::choose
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

    /**
     * [$transcript] becomes an earlier version until [KEEP_DAYS] days from now. One earlier version per engine ((session,
     * kind, provider) is unique): an older one of the same engine goes now, whatever days it had left.
     */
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

    /** The recording's `retranscribe:{id}` lock: one start, stop or switch of versions at a time. */
    private static function lock(CaptureSession $session): Lock
    {
        return Cache::lock('retranscribe:'.$session->id, 30);
    }

    /**
     * Hands a final transcript that waited [FALLBACK_WAIT_SECONDS] for the next engine to EngineFallbackJob once more,
     * once per failed engine (`meta.fallback_again`); false when it already was, so the wait is over. Only one of two
     * refreshes at the same time hands it on: the row's own time decides, and moves on, so the wait starts again.
     */
    private function handOnAgain(Transcript $run): bool
    {
        $meta = $run->meta ?? [];
        if (($meta['fallback_again'] ?? null) === $run->provider) {
            return false;
        }
        $moved = Transcript::query()->whereKey($run->id)->where('status', TranscriptStatus::Failed->value)
            ->where('updated_at', $run->updated_at)
            ->update(['meta' => json_encode([...$meta, 'fallback_again' => $run->provider]), 'updated_at' => now()]);
        if ($moved === 1) {
            EngineFallbackJob::dispatch($run->id);
        }

        return true;
    }

    /** A final transcript that failed and goes to the next engine before anyone is told (EngineFallbackJob). */
    private static function fallingBack(Transcript $run): bool
    {
        return $run->kind === TranscriptKind::Final && $run->status === TranscriptStatus::Failed && ActivityFeed::fallsBack($run);
    }

    /** The recording's length in seconds, for the progress estimate. */
    private static function lengthSeconds(string $sessionId): int
    {
        $session = CaptureSession::acrossPeople()->whereKey($sessionId)->first(['id', 'duration_ms']);
        if (! $session instanceof CaptureSession) {
            return 60;
        }
        $ms = (int) ($session->duration_ms ?? $session->recordings()->where('role', 'primary')->value('duration_ms') ?? 0);

        return max(60, (int) ceil($ms / 1000));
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
            $audioSeconds = self::lengthSeconds($job->capture_session_id);
            $speed = app(TranscriptionSpeed::class)->speedOf($run->provider);
            $expected = max(10.0, $speed !== null && $speed > 0 ? $audioSeconds / $speed : $audioSeconds / 4);
            $since = $run->attempt_started_at ?? $run->submitted_at ?? $job->started_at ?? $run->created_at;
            $share = $since->diffInSeconds(now(), true) / $expected;
        }

        return (int) max(5, min(95, 5 + floor(90 * $share)));
    }
}
