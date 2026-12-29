<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\RecordingRole;
use App\Enums\SessionStatus;
use App\Enums\SourceApp;
use App\Enums\SttProviderKey;
use App\Enums\SttUseCase;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Enums\UploadStatus;
use App\Jobs\TranscribeFinalJob;
use App\Models\CaptureSession;
use App\Models\Transcript;
use App\Services\Entitlements\Entitlements;
use App\Services\Usage\UsageLedger;
use App\Services\Workspaces\PlanLimits;
use App\Stt\LanguageChoice;
use App\Stt\LanguageRouter;
use App\Stt\RouteDecision;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;

/**
 * Starts the final transcript once every declared artifact of a session is assembled and verified.
 */
final class FinalTranscriptCoordinator
{
    /** A pending transcript is queued again at most once in this many minutes. */
    public const REQUEUE_WINDOW_MINUTES = 10;

    public function __construct(private readonly SettingsRepository $settings) {}

    public static function useCaseFor(CaptureSession $session): SttUseCase
    {
        return $session->source_app === SourceApp::VoiceNote ? SttUseCase::VoiceNote : SttUseCase::FinalTranscript;
    }

    /** Provider chosen when the session was created (kept stable even if the admin changes settings later). */
    public function providerFor(CaptureSession $session): SttProviderKey
    {
        return SttProviderKey::tryFrom((string) $session->final_provider)
            ?? $this->settings->providerFor(self::useCaseFor($session));
    }

    /**
     * Whether [$provider] would be the server's engine for a person whose plan leaves transcription on EchoLedger out
     * (and who has no trial minutes left): their own key is used instead (since v1.6). So it is on the free plan for a
     * recording the month's minutes do not reach any more, once the person saved a key. On-device and self-hosted
     * engines cost the server nothing and stay as they are. [$transcript]: the one that asks, when there is one.
     */
    public static function needsOwnKey(CaptureSession $session, SttProviderKey $provider, ?Transcript $transcript = null): bool
    {
        if (! UsageLedger::isBillable($provider)) {
            return false;
        }
        $entitlements = app(Entitlements::class);
        [$workspace, $person] = [(int) $session->workspace_id, (int) $session->user_id];

        return ! $entitlements->platformTranscription($workspace, $person)
            || ($entitlements->goesOnWithOwnKey($workspace, $person) && ! self::fitsTheMonth($session, $provider, $transcript));
    }

    /**
     * Whether the plan's minutes of the month still hold this recording, with what is used and what is on its way (the
     * transcripts started before [$transcript]). A run after the one that took the person's minutes takes none.
     */
    public static function fitsTheMonth(CaptureSession $session, SttProviderKey $provider, ?Transcript $transcript = null): bool
    {
        $left = $transcript !== null && UsageLedger::minutesTaken($transcript) ? null
            : app(PlanLimits::class)->minutesLeft((int) $session->workspace_id, (int) $session->user_id, $transcript);

        return $left === null || ($left > 0 && PlanLimits::estimatedMinutes($session, $provider) <= $left);
    }

    public function maybeStart(CaptureSession $session, bool $sync = false): ?Transcript
    {
        $recordings = $session->recordings()->get();
        $primary = $recordings->first(fn ($r) => $r->role === RecordingRole::Primary);
        if ($primary === null || $recordings->contains(fn ($r) => $r->upload_status !== UploadStatus::Ready)) {
            return null;
        }

        $existing = $session->finalTranscript()->first();
        if ($existing !== null && $existing->status !== TranscriptStatus::Failed) {
            // Still pending with no provider job: an inline attempt gave it back (or its job was lost). Queue it again,
            // at most once per window so repeated `complete` calls do not pile up jobs (each run is a no-op anyway).
            if ($existing->status === TranscriptStatus::Pending && $existing->provider_job_id === null
                && Cache::add(self::queuedKey($existing), true, now()->addMinutes(self::REQUEUE_WINDOW_MINUTES))) {
                TranscribeFinalJob::dispatch($existing->id);
            }

            return $existing; // already started (idempotent)
        }
        // Since v1.8 (contract 1.8.0-e): the person chose Save audio. It stays audio only, counting for storage and
        // never for minutes, until they ask (POST /api/sessions/{id}/transcribe, App\Services\TranscribeLater).
        if ($existing === null && $session->transcribe === false) {
            if ($session->status !== SessionStatus::AudioOnly) {
                $session->update(['status' => SessionStatus::AudioOnly]);
            }

            return null;
        }

        return $this->start($session, $existing, $sync);
    }

    /** Cache key marking that a queued run of this transcript is outstanding. */
    private static function queuedKey(Transcript $transcript): string
    {
        return 'final-transcript-queued:'.$transcript->id;
    }

    /**
     * The engine a final transcript of [$session] runs on if it starts now, as start() picks it, and whether that is
     * the person's own key: the language decides (manual choice > client > console default, App\Stt\LanguageRouter);
     * Automatic keeps the engine chosen when the session was created while the plan allows it; without transcription on
     * EchoLedger (the Free plan, since v1.6) a server engine becomes the person's own Groq key. Since v1.8 the estimate
     * of an audio-only recording (App\Services\TranscribeLater) asks the same.
     *
     * @return array{provider: SttProviderKey, own_key: bool, language: ?string, route: RouteDecision}
     */
    public function plan(CaptureSession $session, ?bool $platformTranscription = null, ?Transcript $existing = null): array
    {
        $router = app(LanguageRouter::class);
        $language = $router->languageFor($session);
        $route = $router->final($language, self::useCaseFor($session), $session);
        $provider = $language === null ? $this->providerFor($session) : $route->provider;
        // The engine kept for Automatic can be a premium one the plan had when the recording was made, or one that was open
        // for Arabic or in a trial then: one it does not allow now is not kept, nor one that may not hear customers any more.
        // `meta.route` names the engine that runs (BW-102).
        if ($provider !== $route->provider) {
            if ($this->settings->mayHear($provider) && $router->planAllowsFinal($provider, $session, $language)) {
                $route = new RouteDecision($provider, $route->wanted, $language, false);
            } else {
                $provider = $route->provider;
            }
        }
        // [$platformTranscription] when the caller already knows it (a Library page asks once, not once a row).
        $ownKey = $platformTranscription === null ? self::needsOwnKey($session, $provider, $existing) : UsageLedger::isBillable($provider) && ! $platformTranscription;

        return ['provider' => $ownKey ? SttProviderKey::Groq : $provider, 'own_key' => $ownKey, 'language' => $language, 'route' => $route];
    }

    /**
     * (Re)starts transcription, e.g. from the admin "Retry" action. [$queued]: always on the queue, never the fast path
     * nor [$sync] (since the bulk Transcribe review): many starts in one request (TranscribeLater's bulk) would otherwise
     * each run after the response, in the same web worker, one after another.
     */
    public function start(CaptureSession $session, ?Transcript $existing = null, bool $sync = false, bool $queued = false): Transcript
    {
        ['provider' => $provider, 'own_key' => $ownKey, 'language' => $language, 'route' => $route] = $this->plan($session, existing: $existing);
        // A retry starts a new provider job: the copy kept by the provider for the previous attempt is deleted.
        $oldJob = $existing?->provider_job_id;
        $oldProvider = $existing?->providerKey();
        if ($oldJob !== null && $oldJob !== '' && $oldProvider !== null && $existing->provider_deleted_at === null) {
            app(ProviderCopyEraser::class)->schedule($oldProvider, $oldJob, $existing->provider_transcript_id);
        }
        $forced = $existing === null ? [] : self::keptForced($existing, $language);
        $attributes = [
            'provider' => $provider->value,
            'status' => TranscriptStatus::Pending,
            'provider_job_id' => null,
            'provider_transcript_id' => null,
            'provider_deleted_at' => null,
            'error' => null,
            'error_code' => null,
            'attempts' => 0,
            'language' => $forced['forced_language'] ?? $language,
            'meta' => ['route' => $route->toArray(), ...($ownKey ? ['own_key' => true] : []), ...$forced,
                // The finished first text of one that was heard again stays with it until this run is there, whatever its language.
                ...(($existing->meta['first_result']['heard_again'] ?? false) === true ? ['first_result' => [...$existing->meta['first_result'], 'earlier' => true]] : [])],
            // Since 2.0.0-p: a (re)start starts the clock of Needs you's "stuck" again (an engine's own reroutes do not).
            'attempt_started_at' => now(),
        ];

        $transcript = $existing ?? $session->transcripts()->firstOrNew(['kind' => TranscriptKind::Final]);
        $attributes['meta'] += $transcript->earlierRuns();
        $transcript->fill($attributes)->save();

        $session->update(['status' => SessionStatus::Processing, 'final_provider' => $provider->value]);
        // Submit to the provider immediately on the fast path, so the transcript is not waiting for the next
        // scheduled queue run; otherwise queue it (large recordings, or when assembly ran on the queue).
        // An inline attempt that gives the transcript back (still pending) is queued again by maybeStart().
        // Whisper on Groq and Gemini (since v1.5) work through every chunk inside the job: never on the upload request.
        if (! $queued && FastPath::isShort($session)) {
            // Since v1.5 (Phase 1C): a note of a minute or less, with any engine, right after the upload answers.
            // Marked as queued, so a repeated `complete` does not start it a second time.
            Cache::put(self::queuedKey($transcript), true, now()->addMinutes(self::REQUEUE_WINDOW_MINUTES));
            FastPath::dispatch(new TranscribeFinalJob($transcript->id), true);
        } elseif (! $queued && $sync && ! in_array($provider, [SttProviderKey::Groq, SttProviderKey::Gemini], true)) {
            Cache::forget(self::queuedKey($transcript));
            Bus::dispatchNow(new TranscribeFinalJob($transcript->id));
        } else {
            Cache::put(self::queuedKey($transcript), true, now()->addMinutes(self::REQUEUE_WINDOW_MINUTES));
            TranscribeFinalJob::dispatch($transcript->id);
        }

        return $transcript;
    }

    /**
     * What a retry of the failed transcript [$existing] keeps of a run in a forced language (TranscriptStore::rerunForced):
     * its first run finished and was counted, and only the second one stopped (the month's minutes, the admin's switch,
     * the engine), so the retry makes that second run and not both again (BW-101). Nothing once the person chose another
     * language, or the console allows the one the first run heard.
     *
     * @return array<string, string>
     */
    private static function keptForced(Transcript $existing, ?string $language): array
    {
        $meta = $existing->meta ?? [];
        $forced = LanguageChoice::normalize($meta['forced_language'] ?? null);
        if ($existing->status !== TranscriptStatus::Failed || $forced === null || ($language !== null && $language !== $forced)) {
            return [];
        }
        $heard = LanguageChoice::fromDetected(is_string($meta['first_detected_language'] ?? null) ? $meta['first_detected_language'] : null);
        if (str_starts_with((string) ($meta['forced_reason'] ?? ''), 'not_allowed:') && LanguageChoice::allows(null, $heard)) {
            return [];
        }

        return array_filter(['forced_language' => $forced, 'forced_reason' => $meta['forced_reason'] ?? null,
            'first_detected_language' => $meta['first_detected_language'] ?? null], is_string(...));
    }
}
