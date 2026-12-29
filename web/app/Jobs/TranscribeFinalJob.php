<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\RecordingRole;
use App\Enums\SessionStatus;
use App\Enums\SttProviderKey;
use App\Enums\TranscriptErrorCode;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Exceptions\ApiError;
use App\Exceptions\RecordingUndecryptable;
use App\Models\Transcript;
use App\Services\Accuracy\EngineRuns;
use App\Services\ActivityFeed;
use App\Services\ChunkedUploadService;
use App\Services\EngineWait;
use App\Services\Entitlements\TranscriptionKeys;
use App\Services\FinalTranscriptCoordinator;
use App\Services\ProviderCopyEraser;
use App\Services\SettingsRepository;
use App\Services\TranscriptImprover;
use App\Services\TranscriptStore;
use App\Services\Usage\UsageLedger;
use App\Services\Workspaces\PlanLimits;
use App\Stt\Contracts\SttProvider;
use App\Stt\Data\FinalJobRequest;
use App\Stt\Data\SubmitResult;
use App\Stt\Drivers\AzureMaiDriver;
use App\Stt\Drivers\GroqWhisperDriver;
use App\Stt\EngineLimits;
use App\Stt\Exceptions\ProviderBusy;
use App\Stt\Exceptions\ProviderJobFailed;
use App\Stt\Exceptions\ProviderNotConfigured;
use App\Stt\Exceptions\RunIsFull;
use App\Stt\LanguageChoice;
use App\Stt\SttManager;
use App\Stt\Support\PartCache;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use League\Flysystem\FilesystemException;
use Throwable;

/**
 * Submits (async providers) or performs (sync providers) the final transcription.
 *
 * Never submits twice: the transcript is claimed (pending → processing) right before the provider call, and every
 * error during that call fails the transcript with a reason instead of retrying, because a submit that timed out
 * may already be billed. Errors before the call leave it pending and propagate, so the queue (or, after an inline
 * attempt, the coordinator's queued fallback and stt:reconcile) picks it up again.
 */
final class TranscribeFinalJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 900;

    /** @var list<int> */
    public array $backoff = [60, 300];

    /** Smaller than any real recording: an Ogg/Opus header alone is ~100 bytes, one second of speech is several KB. */
    public const MIN_AUDIO_BYTES = 1024;

    /**
     * Since v1.5: the time this run was scheduled for while the transcript waits for its engine (EngineWait). A plain
     * property with a default, so a job queued before the field existed still reads null.
     */
    public ?string $retryToken = null;

    public function __construct(public readonly string $transcriptId, ?string $retryToken = null)
    {
        $this->retryToken = $retryToken;
    }

    public function handle(SttManager $stt, ChunkedUploadService $uploads, TranscriptStore $store): void
    {
        $this->transcribe($stt, $uploads, $store);
        app(EngineRuns::class)->afterRun($this->transcriptId);
    }

    private function transcribe(SttManager $stt, ChunkedUploadService $uploads, TranscriptStore $store): void
    {
        $transcript = Transcript::query()->find($this->transcriptId);
        if ($transcript === null || $transcript->provider_job_id !== null || $transcript->status !== TranscriptStatus::Pending) {
            return; // gone, already submitted, finished, handed to the device, or another run holds it
        }
        if (! EngineWait::mayRun($transcript, $this->retryToken)) {
            return; // waiting for its engine: the run scheduled for later goes on then
        }

        if (self::longRun($transcript) !== [] && ! self::stillThere($transcript)) {
            // Deleted between two runs of a long recording: no further piece of it is sent. Undone, it can be tried again.
            $store->fail($transcript, TranscriptErrorCode::ProviderUnreachable->message(), TranscriptErrorCode::ProviderUnreachable, mayWait: false);

            return;
        }

        $session = $transcript->captureSession;
        $recordings = $session->recordings()->get()->keyBy(fn ($r) => $r->role->value);
        $primary = $recordings->get(RecordingRole::Primary->value);
        if ($primary === null || ! $primary->isReady()) {
            $store->failWith($transcript, TranscriptErrorCode::RecordingMissing);

            return;
        }

        // A container with (almost) no audio frames means capture produced nothing. Fail with a clear, platform-neutral
        // message (each app adds its own hint) instead of a provider "transcoding failed" error.
        if ($primary->declared_size_bytes < self::MIN_AUDIO_BYTES) {
            $store->failWith($transcript, TranscriptErrorCode::NoAudio);

            return;
        }

        $provider = SttProviderKey::from($transcript->provider);
        // Since v1.6 (the Free plan): a person without transcription on EchoLedger has their own Groq key used, also for
        // a transcript started before their plan changed or re-transcribed; without one it fails with what to do. On Free
        // with minutes, their key takes what the month's minutes do not reach any more.
        $ownKey = (bool) (($transcript->meta ?? [])['own_key'] ?? false);
        if (! $ownKey && FinalTranscriptCoordinator::needsOwnKey($session, $provider, $transcript)) {
            $provider = SttProviderKey::Groq;
            $ownKey = true;
            $transcript->forceFill(['provider' => $provider->value, 'meta' => [...($transcript->meta ?? []), 'own_key' => true]])->save();
        } elseif ($ownKey && $provider !== SttProviderKey::Groq) {
            // The person's own key is a Groq key: a transcript made with it never runs on another engine (the server's key).
            $provider = SttProviderKey::Groq;
            $transcript->forceFill(['provider' => $provider->value])->save();
        }
        $key = $ownKey ? app(TranscriptionKeys::class)->keyFor($session->user_id) : null;
        if ($ownKey && $key === null) {
            $store->failWith($transcript, TranscriptErrorCode::NeedsTranscriptionKey);

            return;
        }
        // Monthly limit (A5 server cap or the workspace plan, B20): nothing is sent to a paid provider once it is reached
        // (Retry from the console after raising it). A person's own key is theirs: no limit of the server applies to it.
        // Since launch (2.3) the plan's minutes are what is used, what is on its way (the transcripts started before this
        // one) and this recording: one that would pass the limit waits, so uploads at once near it cannot all pass. Since
        // 2.0.0-bh the server's monthly limit (minutes and US$) counts them so too.
        // Since 2.0.0-bv the admin's off switch (AiOff) comes first; Retry once it is back on. One check with TranscriptStore,
        // which asks it before it sends a finished recording on to a second engine (since GT-01).
        $refused = $ownKey ? null : app(PlanLimits::class)->refusesFinal($transcript, $session, $provider);
        if ($refused !== null) {
            $store->failWith($transcript, $refused);

            return;
        }

        $driver = $stt->driver($provider);
        if ($key !== null && $driver instanceof GroqWhisperDriver) {
            $driver = $driver->withKey($key);
        } elseif ($driver instanceof AzureMaiDriver) {
            $driver = $driver->forRun($transcript); // a model chosen in Compare engines decides which files it needs
        }
        $temps = [];
        try {
            $channel1 = $recordings->get(RecordingRole::Channel1->value);
            $channel2 = $recordings->get(RecordingRole::Channel2->value);
            $caps = $driver->capabilities();
            $useChannels = $caps->sendsChannelFiles($channel1, $channel2);
            // Since v1.8.1: a stored file that is not there, or that was read in full and does not decrypt, is missing
            // audio, not an interrupted run, so "Transcribe again" does not loop on it. Anything passing (a dropped
            // request, a bucket's 503, a download cut short, a full temp disk) throws: the queue tries again, and the
            // last failure is an interrupted run (failed()). Which file and why go to the log only.
            try {
                foreach (array_filter([$primary, $useChannels ? $channel1 : null, $useChannels ? $channel2 : null]) as $stored) {
                    if (! $uploads->storedFileExists($stored)) {
                        throw new RecordingUndecryptable("Recording {$stored->id} is not stored.");
                    }
                }
                $primaryPath = $temps[] = $uploads->decryptToTemp($primary);
                $channel1Path = $useChannels ? ($temps[] = $uploads->decryptToTemp($channel1)) : null;
                $channel2Path = $useChannels ? ($temps[] = $uploads->decryptToTemp($channel2)) : null;
            } catch (RecordingUndecryptable $e) {
                Log::warning('Final transcript: the stored audio is missing or damaged', ['transcript' => $transcript->id, 'error' => mb_substr($e->getMessage(), 0, 300)]);
                $store->failWith($transcript, TranscriptErrorCode::RecordingMissing);

                return;
            } catch (ApiError $e) {
                // Since STO-B: the audio went to Trash while this waited; nothing to transcribe until it is restored.
                if ($e->apiCode() !== 'audio_in_trash') {
                    throw $e;
                }
                $store->failWith($transcript, TranscriptErrorCode::RecordingMissing);

                return;
            }

            $request = new FinalJobRequest(
                transcript: $transcript,
                session: $session,
                primary: $primary,
                primaryPath: $primaryPath,
                channel1Path: $channel1Path,
                channel2Path: $channel2Path,
                channel1Mime: $useChannels ? $channel1->mime : null,
                channel2Mime: $useChannels ? $channel2->mime : null,
                keyterms: $stt->keytermsFor($session->client, workspaceId: $session->workspace_id),
                // The transcript's own choice (set when it is started or re-transcribed), then the session's, the client's
                // and the console default.
                language: LanguageChoice::normalize($transcript->language) ?? LanguageChoice::normalize($session->language)
                    ?? LanguageChoice::normalize($session->client?->language) ?? LanguageChoice::normalize(app(SettingsRepository::class)->get('default_language')),
                webhookUrl: $stt->webhookUrl($provider, $transcript->id),
            );

            // Claim: only one run may submit, and only now does the transcript become "processing".
            $claimed = Transcript::query()->whereKey($transcript->id)
                ->where('status', TranscriptStatus::Pending->value)->whereNull('provider_job_id')
                ->increment('attempts', 1, ['status' => TranscriptStatus::Processing->value]);
            if ($claimed !== 1) {
                return;
            }
            $transcript->refresh();
            EngineWait::started($transcript);

            $result = $this->submit($driver, $request, $transcript, $store);
        } finally {
            foreach ($temps as $temp) {
                @unlink($temp);
            }
        }

        if ($result === null) {
            return;
        }

        if (! Transcript::query()->whereKey($transcript->id)->exists()) {
            $this->orphaned($transcript, $result);

            return;
        }

        match ($result->state) {
            'submitted' => $this->submitted($transcript, $result),
            'completed' => $this->completed($transcript, $result, $store),
            'awaiting_device' => $transcript->update(['status' => TranscriptStatus::AwaitingDevice, 'submitted_at' => now()]),
            default => throw new \LogicException("Unknown submit state {$result->state}."),
        };
    }

    /**
     * The company took the job. Its callback can be here before its answer is: the transcript is finished by then, or
     * another engine has it, and it stays as it is. The job's copy is queued for deletion when no transcript names it.
     */
    private function submitted(Transcript $transcript, SubmitResult $result): void
    {
        DB::transaction(function () use ($transcript, $result): void {
            $run = $this->running($transcript);
            if ($run !== null) {
                $run->update([
                    'status' => TranscriptStatus::Submitted,
                    'provider_job_id' => $result->jobId,
                    'provider_transcript_id' => $result->transcriptId,
                    // A new job whose copy is not deleted yet: an earlier attempt's time would hide it from stt:reconcile.
                    'provider_deleted_at' => null,
                    'submitted_at' => now(),
                ]);

                return;
            }
            $provider = $transcript->providerKey();
            $now = Transcript::query()->find($transcript->id);
            if ($provider === null || ($result->jobId ?? '') === '' || $now?->provider_job_id === $result->jobId) {
                return;
            }
            app(ProviderCopyEraser::class)->schedule($provider, $result->jobId, $result->transcriptId);
            // Another run has the recording and nobody gets this one's words, but the company charges for them. Not for a
            // job it has already said no to: then the transcript has failed, or the next engine has it.
            $tried = $now?->meta['route']['tried'] ?? null;
            $refused = $now?->status === TranscriptStatus::Failed || (is_array($tried) && in_array($provider->value, array_column($tried, 'engine'), true));
            if (! $refused) {
                rescue(fn () => app(UsageLedger::class)->recordStopped((clone $transcript)->forceFill(['provider_job_id' => $result->jobId])));
            }
        });
    }

    /**
     * Stores a result that came back in the same call. A provider that still keeps a copy (ElevenLabs Scribe) has it
     * deleted now, as after a webhook; a failed delete is retried by stt:reconcile.
     */
    private function completed(Transcript $transcript, SubmitResult $result, TranscriptStore $store): void
    {
        $store->complete($transcript->fill([
            'provider_job_id' => $result->jobId ?: null,
            'provider_transcript_id' => $result->transcriptId,
            'submitted_at' => now(),
        ]), $result->result ?? throw new \LogicException('Completed result without transcript.'));
        // A forced re-run (wrong language) has already scheduled the copy's deletion and cleared the job, and so has a result
        // that came too late (TranscriptStore); a run that was stopped meanwhile has no row any more.
        $stored = Transcript::query()->find($transcript->id);
        if ($stored instanceof Transcript && $stored->status === TranscriptStatus::Completed && $stored->provider_transcript_id !== null && $stored->provider_job_id !== null
            && app(ProviderCopyEraser::class)->erase($stored)) {
            $stored->update(['provider_deleted_at' => now()]);
        }
    }

    /**
     * The provider call. Any error fails the transcript with its documented code; nothing is retried at once (since
     * v1.5 an Urdu or Auto recording waits and its engine is tried again later, see TranscriptStore::fail).
     */
    private function submit(SttProvider $driver, FinalJobRequest $request, Transcript $transcript, TranscriptStore $store): ?SubmitResult
    {
        try {
            return $this->sent($driver, $request, $transcript);
        } catch (Throwable $e) {
            // The company may have taken the job all the same, and its callback finished the transcript meanwhile (or made
            // it run again): then what our start was told says nothing about it any more.
            DB::transaction(function () use ($e, $transcript, $store): void {
                if ($this->running($transcript) !== null) {
                    $this->notSent($e, $transcript, $store);
                }
            });
        }

        return null;
    }

    /** This job's own run of [$transcript] as it is stored, locked; null once it is finished, or another run has it. */
    private function running(Transcript $transcript): ?Transcript
    {
        $now = Transcript::query()->whereKey($transcript->id)->lockForUpdate()->first();

        return $now?->status === TranscriptStatus::Processing && $now->provider === $transcript->provider && $now->runNumber() === $transcript->runNumber() ? $now : null;
    }

    /** The start did not work: the transcript waits for its engine, or fails and the next engine takes it. */
    private function notSent(Throwable $error, Transcript $transcript, TranscriptStore $store): void
    {
        try {
            throw $error;
        } catch (ProviderBusy $e) {
            // The engine's limits have no room now (since v1.5, Groq): not a failure, the same engine goes on later where
            // it stopped. One that would wait too long goes to the next engine, as after a rate limit.
            if (! app(EngineWait::class)->pace($transcript, $e->retryAfterSeconds)) {
                $store->fail($transcript, TranscriptErrorCode::rejectedMessage($e->getMessage()), TranscriptErrorCode::ProviderRejected, mayWait: false);
            }
        } catch (RunIsFull $e) {
            if (! $this->goesOn($transcript, $e->ranSeconds)) {
                $store->fail($transcript, TranscriptErrorCode::ProviderUnreachable->message(), TranscriptErrorCode::ProviderUnreachable, mayWait: false);
            }
        } catch (ProviderNotConfigured $e) {
            $store->fail($transcript, $e->getMessage(), TranscriptErrorCode::ProviderNotConfigured);
        } catch (ProviderJobFailed $e) {
            $store->fail($transcript, TranscriptErrorCode::rejectedMessage($e->getMessage()), TranscriptErrorCode::ProviderRejected);
        } catch (RequestException $e) {
            // Since v1.8.1: Groq refusing the person's own key is theirs to fix in Settings › Transcription key; another
            // try with the same key, or another engine, cannot help.
            if ((bool) (($transcript->meta ?? [])['own_key'] ?? false) && in_array($e->response->status(), [401, 403], true)) {
                $store->fail($transcript, TranscriptErrorCode::OwnKeyRejected->message().' '.TranscriptErrorCode::rejectedMessage(self::providerReason($e)), TranscriptErrorCode::OwnKeyRejected);

                return;
            }
            $store->fail($transcript, TranscriptErrorCode::rejectedMessage(self::providerReason($e)), TranscriptErrorCode::ProviderRejected, $e->response);
        } catch (ConnectionException $e) {
            // An engine that took the sound and let its time limit run out (EngineLimits) is not asked again first.
            $store->fail($transcript, TranscriptErrorCode::ProviderUnreachable->message(), TranscriptErrorCode::ProviderUnreachable, mayWait: ! EngineLimits::ranOut($e), reached: ! EngineLimits::neverConnected($e));
        } catch (Throwable $e) {
            report($e);
            $store->failWith($transcript, TranscriptErrorCode::Interrupted);
        }
    }

    /**
     * Queues the next run of a long recording whose engine answers piece by piece (RunIsFull); the caller holds its row, so
     * this run is over before the next one can claim it. False when it cannot go on so: the recording was deleted meanwhile,
     * this run brought no new piece, or all of its runs together have taken too long for its length.
     */
    private function goesOn(Transcript $transcript, float $ranSeconds): bool
    {
        $now = $this->running($transcript);
        if ($now === null) {
            return true; // another run or engine has it
        }
        if (! self::stillThere($now)) {
            return false;
        }
        $before = self::longRun($now);
        $since = Carbon::parse($before['since'] ?? now()->subSeconds((int) $ranSeconds));
        $kept = app(PartCache::class)->count($now->id);
        if ($kept <= (int) ($before['kept'] ?? 0) || $since->copy()->addMinutes(EngineLimits::wholeMinutes(EngineLimits::soundMs($now->captureSession)))->isPast()) {
            return false;
        }
        $now->update(['status' => TranscriptStatus::Pending, 'meta' => [...($now->meta ?? []), 'long_run' => ['since' => $since->toAtomString(), 'kept' => $kept, 'of' => self::startOf($now)]]]);
        self::dispatch($now->id)->afterCommit();

        return true;
    }

    /**
     * What the run before noted for this one, when both belong to one start of the transcript. Heard again in another
     * language, by another engine or after Try again, it begins anew: what an earlier start took does not count.
     *
     * @return array{since?: string, kept?: int, of?: string}
     */
    private static function longRun(Transcript $transcript): array
    {
        $noted = ($transcript->meta ?? [])['long_run'] ?? null;

        return is_array($noted) && ($noted['of'] ?? null) === self::startOf($transcript) ? $noted : [];
    }

    /** One start of a transcript: `attempts` counts its runs, and `meta.earlier_runs` changes when they begin at 0 again. */
    private static function startOf(Transcript $transcript): string
    {
        return $transcript->provider.':'.$transcript->earlierRunCount();
    }

    /** Neither deleted nor in Trash; the relation also finds a recording in Trash, so it is asked directly. */
    private static function stillThere(Transcript $transcript): bool
    {
        return $transcript->captureSession()->first()?->trashed() === false;
    }

    /** The provider call itself; what the engine answered before a failure is counted (BW-122), whatever the failure is. */
    private function sent(SttProvider $driver, FinalJobRequest $request, Transcript $transcript): SubmitResult
    {
        try {
            return $driver->submitFinal($request);
        } catch (Throwable $e) {
            // Counting must never hide why the run failed.
            rescue(fn () => app(UsageLedger::class)->recordUnfinished($transcript, $request->paid));

            throw $e;
        }
    }

    /** The provider's own words for a refused request (its JSON error field), else the HTTP status. */
    public static function providerReason(RequestException $e): string
    {
        $response = $e->response;
        $json = $response->json();
        if (is_array($json)) {
            $detail = $json['detail'] ?? null;
            foreach ([$json['error'] ?? null, $json['message'] ?? null, is_array($detail) ? ($detail['message'] ?? null) : $detail] as $candidate) {
                if (is_string($candidate) && trim($candidate) !== '') {
                    return $candidate;
                }
            }
        }

        return 'HTTP '.$response->status();
    }

    /**
     * The run was stopped, or its recording erased, while the provider worked: erase the provider's copy (or queue it).
     * What a finished job cost stays in the usage ledger. A person whose recording is gone got no transcript from it, so it
     * takes none of the plan's minutes; an Improve that was stopped takes the minutes its sheet named.
     */
    private function orphaned(Transcript $transcript, SubmitResult $result): void
    {
        $transcript->forceFill(['provider_job_id' => $result->jobId ?: null]);
        if ($result->state === 'completed' && $result->result !== null) {
            app(UsageLedger::class)->recordFinal($transcript, $result->result, kept: $transcript->kind !== TranscriptKind::Final);
        } elseif ($result->state === 'submitted') {
            // The engine took it in the same moment and answers later: nobody asks for that answer any more.
            app(UsageLedger::class)->recordStopped($transcript);
        }
        if ($result->jobId !== null && $result->jobId !== '') {
            app(ProviderCopyEraser::class)->erase($transcript->forceFill([
                'provider_job_id' => $result->jobId,
                'provider_transcript_id' => $result->transcriptId ?? $transcript->provider_transcript_id,
            ]));
        }
    }

    public function failed(?Throwable $exception): void
    {
        $transcript = Transcript::query()->find($this->transcriptId);
        if ($transcript !== null && ! $transcript->status->isTerminal()) {
            // A storage error names the file: the device gets the documented text, the log the rest. It is a passing
            // fault after every try (missing or damaged audio fails in handle(), as recording_missing).
            $error = $exception instanceof FilesystemException
                ? TranscriptErrorCode::Interrupted->message()
                : mb_substr($exception?->getMessage() ?? 'Transcription failed.', 0, 2000);
            // Since v1.5 a crashed run of an Urdu or Auto recording is an interrupted one: it waits and its engine is tried
            // again (EngineWait), and once the wait is over the next engine takes it as a backup (EngineFallbackJob).
            if ($transcript->kind === TranscriptKind::Final && EngineWait::forUrdu($transcript)) {
                app(TranscriptStore::class)->fail($transcript, $error, TranscriptErrorCode::Interrupted);

                return;
            }
            // Since GT-01: a crashed second run of a recording on Auto gives its finished first result back.
            if (app(TranscriptStore::class)->restoreFirst($transcript, TranscriptErrorCode::Interrupted)) {
                return;
            }
            $transcript->update([
                'status' => TranscriptStatus::Failed,
                'error' => $error,
                'error_code' => TranscriptErrorCode::Interrupted->value,
            ]);
            if ($transcript->kind === TranscriptKind::Final) {
                $transcript->captureSession->update(['status' => SessionStatus::Failed]);
                // No engine fallback follows a crashed job, so nothing else would tell the user (ActivityFeed::fallsBack).
                app(ActivityFeed::class)->transcriptFailed($transcript);
            }
            // Since 2.1 (RTX-01): an Improve of this run says it failed instead of waiting for ever (no engine follows).
            app(TranscriptImprover::class)->settle($transcript, fallbackOver: true);
        }
        app(EngineRuns::class)->afterRun($this->transcriptId);
    }
}
