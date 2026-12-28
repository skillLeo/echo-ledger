<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Enums\SessionStatus;
use App\Enums\SttProviderKey;
use App\Enums\SttUseCase;
use App\Exceptions\ApiError;
use App\Http\Controllers\Controller;
use App\Models\AssistSession;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\Device;
use App\Services\Assist\AssistPlans;
use App\Services\Assist\PracticeSpeech;
use App\Services\Assist\PrepKeyTerms;
use App\Services\Entitlements\Entitlements;
use App\Services\SettingsRepository;
use App\Services\UnsavedCalls;
use App\Services\Usage\AdmittedStart;
use App\Services\Usage\AiOff;
use App\Services\Usage\BudgetGuard;
use App\Services\Usage\LiveEngines;
use App\Services\Usage\StreamingGrants;
use App\Services\Usage\StreamingStarts;
use App\Services\Usage\SttGrants;
use App\Services\Usage\UsageLedger;
use App\Services\Workspaces\PlanLimits;
use App\Stt\Data\StreamingRequest;
use App\Stt\Drivers\AssemblyAiDriver;
use App\Stt\Exceptions\NoTemporaryKey;
use App\Stt\Exceptions\ProviderNotConfigured;
use App\Stt\LanguageChoice;
use App\Stt\LanguageRouter;
use App\Stt\SonioxFallback;
use App\Stt\SonioxFirst;
use App\Stt\SonioxKey;
use App\Stt\SttManager;
use App\Stt\SttRefusals;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * POST /api/stt/token — mints short-lived provider streaming credentials. Never returns provider API keys.
 * Checks run in the documented order: validation → session → client → captions off → monthly limit → the plan's
 * engines → live sessions open → new sessions this minute → provider.
 *
 * Since 2.0.0-ax use case `practice` with the person's practice session hears a practice's answers: dictation's engine
 * and one channel, checked against the server's monthly limit and the Practice budget instead of the person's own
 * transcription minutes (PracticeSpeech), so someone with no minutes left can still practise; each such token is noted
 * as the practice's grant, which its usage reports count against. A session of theirs that is not a practice gets
 * dictation's token and checks; someone else's, or a practice another device started, answers 404; a practice that is
 * deleted, ended, abandoned or older than 4 hours 409.
 *
 * Since 2.0.0-ba (CA-A9, launch day): a start past AssemblyAI's new sessions this minute (StreamingStarts) streams from
 * Soniox instead, for an app that speaks Soniox's stream (`protocols` has `soniox_rt`), with Soniox's key and in a
 * language it takes (App\Stt\SonioxFallback); an app that AssemblyAI refused as busy anyway (close 1008) asks again
 * with `fallback: "soniox"` and gets Soniox at once (only within StreamingStarts::HINT_WINDOW_SECONDS of a start this
 * device was admitted to, once). A Soniox key goes only to a device AssemblyAI's count held back or refused in the last
 * minute, within Soniox's own starts a minute per device, person, workspace and site (FallbackStarts). Otherwise, and
 * for every older app, the start waits its turn (429 streaming_busy with Retry-After and `retry_after_ms`), never an
 * error the app shows.
 *
 * Since 2.0.0-ck (MA-01): an app that sends Soniox's key with the connection lists `soniox_rt_header`; its Soniox grant
 * says that protocol and carries the key as `api_key`, beside a first message without it. From Soniox's cutoff (15 Jan
 * 2027, App\Stt\SonioxKey) an app that lists only `soniox_rt` waits its turn as older apps do.
 *
 * Since launch (2.3): a paid engine's grant is kept (App\Services\Usage\SttGrants). Its session lasts at most what the
 * person has left, plus 5 minutes (AssemblyAI ends it there); a person whose apps hold too many grants with no usage
 * report yet waits (429 live_sessions_open with Retry-After); a grant whose report never comes is charged at its full
 * length once it ran out.
 *
 * Since 2.0.0-ch the person's plan's engines count: live captions take the first engine on the language's list the plan
 * allows (ElevenLabs too on a plan with AssemblyAI, where the language's list puts it first, as before), and a plan with
 * no engine the server can stream from (Free) gets `403 feature_not_in_plan` for live captions and dictation. A practice's
 * speech stays on, and so do captions while the person's Live Assist session runs beside the recording, is in use and
 * has time and budget left (for at most that time).
 *
 * Since 2.0.0-da: while Admin counts the open streams (EngineRoom), a start whose engine is full goes to the next one
 * with room (LiveEngines). An app that can change engines (`changes_engine`) names the one that refused it (`refused`),
 * hears whether another could take over (`other_engine`), and gets 429 engines_full when none has room; an older app gets
 * 429 streaming_busy, as before.
 *
 * Since 2.0.0-dc: where its switch is on, captions in a language that somebody chose go to Soniox first and to today's
 * engine second (App\Stt\SonioxFirst: Urdu, Arabic). When Soniox gives no key, today's engine takes the same start.
 */
final class SttTokenController extends Controller
{
    /** Live captions are refused for a session this old or older (docs/API.md `session_not_recording`). */
    public const MAX_SESSION_HOURS = 4;

    /** What the apps show when no streaming engine is set up (code `provider_not_configured`, since v1.8.1). */
    public const NOT_SET_UP = 'Live captions are not available right now. Your transcript comes after the recording.';

    /** The same for dictation. */
    public const DICTATION_NOT_SET_UP = 'Dictation is not set up on the server yet. Ask your admin.';

    /** `403 feature_not_in_plan` for live captions on a plan without an engine that streams (since 2.0.0-ch). */
    public const CAPTIONS_NOT_IN_PLAN = 'Live captions are not in your plan. Upgrade to turn them on.';

    /** The same for dictation. */
    public const DICTATION_NOT_IN_PLAN = 'Dictation is not in your plan. Upgrade to turn it on.';

    /**
     * The longest grant of captions a plan without them gets during its Live Assist call (since 2.0.0-ch): the next one
     * checks again that the session is still in use and has time left, so ending the session ends its captions soon.
     */
    public const ASSIST_CAPTIONS_SECONDS = 300;

    /** `429 streaming_busy`: the account's new live sessions for this minute are used; the app asks again after Retry-After. */
    public const BUSY = 'Many live sessions started this minute. Try again in a moment.';

    /** `429 engines_full`: no speech engine has room for live captions; the app keeps the sound and asks again (since 2.0.0-da). */
    public const NO_ROOM = 'Captions come back as soon as there is room. Your recording goes on and will have every word.';

    /** The same for dictation and a practice's speech. */
    public const NO_ROOM_TO_SPEAK = 'Dictation is busy right now. Try again in a minute.';

    public function __invoke(Request $request, SttManager $stt, SettingsRepository $settings, BudgetGuard $budget, PlanLimits $limits, LanguageRouter $router, StreamingGrants $grants, StreamingStarts $starts, SttRefusals $refusals, PracticeSpeech $practices, SonioxFallback $fallbacks, SttGrants $sttGrants, Entitlements $entitlements, LiveEngines $engines, SonioxFirst $sonioxFirst): JsonResponse
    {
        /** @var Device $device */
        $device = $request->user();
        $data = $request->validate([
            'use_case' => ['required', Rule::in([SttUseCase::LiveCaptions->value, SttUseCase::Dictation->value, PracticeSpeech::USE_CASE])],
            'session_id' => ['nullable', 'string', 'size:26'],
            'client_id' => ['nullable', 'string', 'size:26'],
            'channels' => ['nullable', 'array', 'min:1', 'max:2'],
            'channels.*' => ['string', Rule::in(['me', 'client'])],
            'sample_rate' => ['nullable', 'integer', Rule::in([8000, 16000, 24000, 44100, 48000])],
            'language' => ['nullable', 'string', 'max:16'],
            // Since 2.0.0-ba: grant protocols the app speaks besides assemblyai_v3 and elevenlabs_realtime (unknown ones
            // are ignored), and the hint after AssemblyAI refused its stream as busy.
            'protocols' => ['nullable', 'array', 'max:8'],
            'protocols.*' => ['string', 'max:32'],
            'fallback' => ['nullable', 'string', Rule::in([SonioxFallback::HINT])],
            // Since 2.0.0-bx: the app reports every grant it is given (0 ms for one it never used, and a run a crash cut
            // short once it starts again), so a grant with no report from it is charged (SttGrants).
            'reports_all' => ['sometimes', 'boolean'],
            // Since 2.0.0-da: the app goes on at another engine when one is full, and the engine that has just refused it.
            'changes_engine' => ['sometimes', 'boolean'],
            'refused' => ['nullable', 'string', 'max:32'],
        ]);
        $changes = $request->boolean('changes_engine');

        // Since 2.0.0-bv: the admin's off switch for dictation (AiOff), `403 turned_off`.
        if ($data['use_case'] === SttUseCase::Dictation->value) {
            AiOff::refuse(AiOff::DICTATION);
        }
        $practice = $data['use_case'] === PracticeSpeech::USE_CASE ? $practices->forToken($device, $data['session_id'] ?? null) : null;
        // A practice streams with dictation's engine: one channel, the person's microphone.
        $useCase = $data['use_case'] === PracticeSpeech::USE_CASE ? SttUseCase::Dictation : SttUseCase::from($data['use_case']);
        if ($useCase === SttUseCase::LiveCaptions) {
            $this->assertOpenSession($device, $data['session_id'] ?? null);
        }

        $channels = $useCase === SttUseCase::Dictation ? ['me'] : array_values(array_unique($data['channels'] ?? ['me', 'client']));
        // "Client only" halves a call's cost. A note on the microphone has no client's side, so it keeps the side it asked for.
        if ($useCase === SttUseCase::LiveCaptions && $settings->captionChannels() === 'client_only' && in_array('client', $channels, true)) {
            $channels = ['client'];
        }

        $client = null;
        if (! empty($data['client_id'])) {
            $client = Client::query()->where('workspace_id', $device->workspace_id)->where('user_id', $device->user_id)->find($data['client_id']);
            if (! $client instanceof Client) {
                throw new ApiError(404, 'client_not_found', 'Project not found.');
            }
        }

        if ($useCase === SttUseCase::LiveCaptions && $settings->captionChannels() === 'off') {
            return response()->json(['provider' => null, 'mode' => 'off', 'expires_at' => null, 'keyterms' => [], 'grants' => []]);
        }

        // Since 2.0.0-ca: while the server asks for it, a key goes only to an app that reports every grant it is given.
        $sttGrants->requireReports($request->boolean('reports_all'), match (true) {
            $practice !== null => 'speech in a practice',
            $useCase === SttUseCase::Dictation => 'dictation',
            default => 'live captions',
        });

        // The server's own monthly limit stops a practice's speech too (it counts what that speech cost).
        if ($budget->limitReached()) {
            throw new ApiError(403, 'budget_exceeded', 'Monthly transcription limit reached');
        }
        if ($practice !== null) {
            // The practice's own budget, with room for a few minutes of speech (402 budget_exhausted otherwise).
            $practices->assertRoom($practice, $settings->providerFor(SttUseCase::Dictation));
        } else {
            $limits->assertMinutes($device->workspace_id, $device->user_id);
        }

        // The language picks the engine for live captions too (App\Stt\LanguageRouter): the device's choice (the chip
        // on the pill or the notification), else the recording's, the client's, the console default.
        $chosen = LanguageChoice::normalize($data['language'] ?? null)
            ?? ($useCase === SttUseCase::LiveCaptions ? LanguageChoice::normalize((CaptureSession::query()->find($data['session_id'] ?? '')
                ?? app(UnsavedCalls::class)->running($device, (string) ($data['session_id'] ?? '')))?->language) : null)
            ?? LanguageChoice::normalize($client?->language);
        $language = $chosen ?? LanguageChoice::normalize($settings->get('default_language'));
        // Since 2.0.0-ch the person's plan's engines (Entitlements::engines) pick among the language's live engines; a
        // practice's speech counts against its own budget, whatever the plan's engines.
        $allowed = $practice === null ? $entitlements->engines((int) $device->workspace_id, (int) $device->user_id) : null;
        $provider = $useCase === SttUseCase::LiveCaptions
            ? $router->live($language, $allowed, SonioxFallback::spokenBy($data['protocols'] ?? null, $data['fallback'] ?? null))->provider
            : $settings->providerFor($useCase);

        // Since V23-32 captions a running Call Assistant listens to (its session beside this recording) hear differently
        // (below).
        $assist = $useCase === SttUseCase::LiveCaptions ? PrepKeyTerms::runningAssist((int) $device->user_id, $data['session_id'] ?? null) : null;

        // Since 2.0.0-ch: a plan whose engines hold none the server can stream from (Free: Groq, the person's own key, the
        // computer) has no live captions and no dictation on the server's engines (403 feature_not_in_plan), except the
        // captions of the person's own Live Assist call while that session is in use and has time and budget left; its
        // grant then lasts at most that time, and at most ASSIST_CAPTIONS_SECONDS.
        $assistSeconds = null;
        if ($allowed !== null && UsageLedger::isBillable($provider) && ! LanguageRouter::streamsAny($allowed)) {
            $assistSeconds = $assist !== null ? self::assistSecondsLeft($assist) : 0;
            if ($assistSeconds <= 0) {
                throw self::notInPlan($useCase, $entitlements);
            }
        }

        // Since launch (2.3): a paid engine's grant waits while too many of the person's have no report yet (SttGrants).
        $kind = $practice !== null ? SttGrants::KIND_PRACTICE : ($useCase === SttUseCase::LiveCaptions ? SttGrants::KIND_CAPTIONS : SttGrants::KIND_DICTATION);
        if ($changes) {
            $engines->refused($device, $data['refused'] ?? null);
        }
        if (UsageLedger::isBillable($provider)) {
            $sttGrants->assertRoom($device, $kind);
        }

        // Since 2.0.0-da: the next engine takes the start when this one is full (only while Admin counts the streams).
        // Asked after what concerns only this person, so nobody waits for room and is then refused all the same.
        $soniox = SonioxFallback::spokenBy($data['protocols'] ?? null, $data['fallback'] ?? null);
        $recording = $useCase === SttUseCase::LiveCaptions ? ($data['session_id'] ?? null) : null;
        // Since 2.0.0-dc: Soniox first for a chosen language whose switch is on; the engine above is the next one then.
        $sonioxIsFirst = $useCase === SttUseCase::LiveCaptions && $assist === null && $sonioxFirst->isFirst($device, $provider, $chosen, $allowed, $soniox, $changes, $recording);
        $first = $sonioxIsFirst && $sonioxFirst->takes((string) $recording, (string) $chosen);
        $today = $provider;
        if ($first) {
            $provider = SttProviderKey::Soniox;
        }
        $seat = $engines->seat($device, $provider, count($channels), $language, $allowed, $soniox, $recording);
        $provider = $seat->provider ?? throw self::noRoom($useCase, $changes);
        $driver = $stt->driver($provider);

        // The session lasts at most what the person and the server have left (SttGrants).
        $lasts = function (SttProviderKey $on) use ($sttGrants, $device, $kind, $channels, $practice, $assistSeconds): ?int {
            if (! UsageLedger::isBillable($on)) {
                return null;
            }
            $seconds = $sttGrants->sessionSeconds($device, $kind, $on, count($channels), $practice);

            return $assistSeconds !== null ? min($seconds, $assistSeconds, self::ASSIST_CAPTIONS_SECONDS) : $seconds;
        };
        $longest = $lasts($provider);

        // Since V23-32: captions a running Call Assistant listens to (its session beside this recording, $assist above)
        // end a line after at least 128 ms of silence, so fewer questions are split in two; on AssemblyAI they also hear
        // the prep's names and terms, merged with the project's and the server's own. Only AssemblyAI: its open stream
        // takes them back when the session ends (`captions.assemblyai.restore`), while Soniox carries its terms in
        // its first message, for the whole stream, the recording's after the call too: it gets the project's and the
        // server's terms, as plain captions do. Read only once the captions are on
        // and within the month's limits.
        $plain = $stt->keytermsFor($client, workspaceId: $device->workspace_id);
        $keyterms = $assist !== null && $provider === SttProviderKey::AssemblyAi ? app(PrepKeyTerms::class)->merged(PrepKeyTerms::prepOf($assist), $client, workspaceId: $device->workspace_id) : $plain;

        // Each channel's grant starts one provider session: AssemblyAI refuses an account's new sessions past its limit
        // per minute (close 1008), so a start past this device's or person's share, or the account's limit, is not sent
        // there (counts logged, nothing else). A grant that fails gives its starts back.
        $asks = fn (?int $seconds): StreamingRequest => new StreamingRequest(
            useCase: $useCase,
            channels: $channels,
            sampleRate: (int) ($data['sample_rate'] ?? 16000),
            language: $language,
            keyterms: $keyterms,
            assist: $assist !== null,
            maxSessionSeconds: $seconds,
            // Since 2.0.0-ck: a Soniox grant (in AssemblyAI's place, or Soniox set for dictation) sends the key with the
            // connection to an app that lists it (App\Stt\SonioxKey). Admin offers Soniox only in AssemblyAI's place,
            // where SonioxFallback::spokenBy checks the cutoff; Soniox as dictation's own engine (a settings import)
            // has no cutoff check, and an app before 2.0.0-ck gets the key in the first message there.
            keyOnConnect: SonioxKey::sentWithConnection($data['protocols'] ?? null),
        );
        $streaming = $asks($longest);
        // Soniox was first and gives no key now: the engine of today takes the start, and Soniox is not asked again for it.
        $grant = $first && $provider === SttProviderKey::Soniox ? $sonioxFirst->grant($device, $streaming) : null;
        $sonioxFailed = $first && $provider === SttProviderKey::Soniox && $grant === null;
        if ($sonioxFailed) {
            if (! $seat->moveTo($today)) {
                throw self::noRoom($useCase, $changes);
            }
            $provider = $today;
            $driver = $stt->driver($provider);
            $longest = $lasts($provider);
            $streaming = $asks($longest);
        }
        $asked = ($data['fallback'] ?? null) === SonioxFallback::HINT;
        $admitted = null;
        $busyFor = null;
        if ($provider === SttProviderKey::AssemblyAi) {
            if ($asked) {
                // AssemblyAI refused this device's stream as busy although this count let it through (another server
                // on the account, or AssemblyAI's own window). Taken only within a short window after a start this
                // device was admitted to, once, against its own share; otherwise ignored, the start admitted as any.
                $busyFor = $starts->refused((int) $device->user_id, (string) $device->id, $provider->value);
            }
            if ($busyFor === null) {
                $admitted = $starts->admit((int) $device->user_id, (string) $device->id, $provider->value, count($channels));
                if (is_int($admitted)) {
                    [$busyFor, $admitted] = [$admitted, null];
                }
            }
        }

        // Soniox may stand in for AssemblyAI in this start: the app speaks its stream, it has a key here and takes the
        // language, and the plan has it. It gets the project's and the server's terms only (above).
        $mayFallBack = $soniox && ! $sonioxFailed && $fallbacks->available($language)
            && ($allowed === null || in_array(SttProviderKey::Soniox->value, $allowed, true));
        $onSoniox = new StreamingRequest($streaming->useCase, $streaming->channels, $streaming->sampleRate,
            $streaming->language, $plain, $streaming->assist, $streaming->maxSessionSeconds, $streaming->keyOnConnect);

        // Since 2.0.0-dc: today's engine stands behind the one of this grant (below, in the answer).
        $fallsBack = $grant !== null;
        if ($grant !== null) {
            // Soniox first: a call that asks again at once had no working stream there.
            $sonioxFirst->given((string) $recording, (string) $chosen, $longest);
        } elseif ($busyFor !== null) {
            // CA-A9: past AssemblyAI's minute, an app that speaks Soniox's stream streams from Soniox now, within
            // Soniox's own limits; any other start waits its turn, as before.
            // Since 2.0.0-ch only for a plan whose engines have Soniox (or every engine).
            // Since 2.0.0-dc: where Soniox is first in line, the no is the one that the app keeps the sound for.
            $no = static fn (int $seconds): ApiError => $sonioxIsFirst ? self::noRoom($useCase, $changes, $seconds) : self::busy($seconds);
            if (! $mayFallBack) {
                throw $no($busyFor);
            }
            if (! $seat->moveTo(SttProviderKey::Soniox)) {
                throw self::noRoom($useCase, $changes, $busyFor);
            }
            $grant = $fallbacks->grant($device, $onSoniox, $busyFor, $asked);
            if (is_int($grant)) {
                throw $no($grant);
            }
        } elseif ($provider === SttProviderKey::Soniox) {
            // The router's own choice for these captions: within Soniox's limits, as every start on its general key.
            $grant = $fallbacks->grant($device, $streaming, SonioxFallback::KEY_RETRY_SECONDS, false, routed: true);
            if (is_int($grant)) {
                throw self::busy($grant);
            }
        } else {
            try {
                $grant = $driver->streamingGrant($streaming);
            } catch (Throwable $e) {
                if ($admitted instanceof AdmittedStart) {
                    try {
                        $starts->giveBack($admitted);
                    } catch (Throwable $giveBack) {
                        // The start stays counted until its minute ends; the app hears the grant's own failure.
                        Log::warning('Live sessions not given back after a failed grant', ['provider' => $admitted->provider, 'sessions' => $admitted->sessions, 'error' => $giveBack::class]);
                    }
                }

                // Europe gave no key (no answer, refused, out of order): the next engine, never the United States.
                $noKey = $e instanceof RequestException || $e instanceof ConnectionException || $e instanceof NoTemporaryKey;
                if (! $noKey || ! $mayFallBack || $provider !== SttProviderKey::AssemblyAi || AssemblyAiDriver::region($settings) !== AssemblyAiDriver::EUROPE) {
                    throw $this->grantError($e, $useCase);
                }
                report($e); // an outage is seen, as it is when no other engine takes over (grantError)
                Log::warning('The live engine in Europe gave no streaming key: the next engine takes the start', ['use_case' => $useCase->value,
                    'status' => $e instanceof RequestException ? $e->response->status() : null, 'error' => $e::class]);
                if (! $seat->moveTo(SttProviderKey::Soniox)) {
                    throw self::noRoom($useCase, $changes);
                }
                $grant = $fallbacks->grant($device, $onSoniox, SonioxFallback::KEY_RETRY_SECONDS, false, routed: true);
                if (is_int($grant)) {
                    throw self::busy($grant);
                }
            }
        }

        // What this device reports with POST /api/usage counts from here on; a practice's reports, under this grant.
        $grants->note($device, count($channels));
        $kept = null;
        if ($longest !== null && $grant->grants !== []) {
            $lengths = SttGrants::lengthsOf($grant, $longest);
            $kept = $sttGrants->note($device, $kind, $practice !== null ? PracticeSpeech::USE_CASE : $useCase->value, $grant->provider, count($channels),
                $lengths['session_seconds'], $lengths['redeem_seconds'] + $lengths['session_seconds'], $request->boolean('reports_all'));
        }
        $engines->given($recording);
        if ($practice !== null) {
            $practices->grant($device, $practice, $grant);
        }
        // ADM-01: only an AssemblyAI token lets the device report a refused live session for the admin's alert.
        if ($grant->provider === SttProviderKey::AssemblyAi->value) {
            $refusals->noteGrant($device);
        }
        // The model this recording's captions run on (Fast English can differ from the stored one), for the usage ledger.
        if ($practice === null && is_string($data['session_id'] ?? null) && $data['session_id'] !== '') {
            $first = $grant->grants[0] ?? [];
            UsageLedger::rememberStreamingModel($grant->provider, (string) $data['session_id'], $first['init_messages'][0]['model'] ?? $first['ws_url'] ?? null, $useCase);
        }

        $answer = $grant->toArray();
        // Since 2.0.0-bx: the grant kept for it (an engine the server pays for), which its usage report names.
        if ($kept !== null) {
            $answer['grant_id'] = $kept->id;
        }
        // Since 2.0.0-da: whether another engine has room should this one refuse the stream as full.
        if ($changes && ($other = $seat->other()) !== null) {
            $answer['other_engine'] = $other;
        }
        // Since 2.0.0-dc: the app asks again at once when this stream is lost before it began, or refuses for good. Where
        // Soniox is first in line, whoever takes the start is sent what was said since the app asked: no word is lost while
        // Soniox takes its time, is full or down.
        if ($fallsBack) {
            $answer['falls_back'] = true;
        }
        if ($sonioxIsFirst) {
            $answer['keeps_sound'] = true;
        }

        return response()->json($answer)->header('Cache-Control', 'no-store');
    }

    /**
     * `403 feature_not_in_plan` (since 2.0.0-ch): the person's plan has no engine the server can stream from. `feature`
     * is `live_captions` or `dictation`, `lowest_plan` the cheapest plan on offer that has one; the apps open their
     * upgrade sheet (older ones say live captions or dictation are not available).
     */
    private static function notInPlan(SttUseCase $useCase, Entitlements $entitlements): ApiError
    {
        $dictation = $useCase === SttUseCase::Dictation;

        return new ApiError(403, 'feature_not_in_plan', $dictation ? self::DICTATION_NOT_IN_PLAN : self::CAPTIONS_NOT_IN_PLAN, [
            'feature' => $dictation ? 'dictation' : 'live_captions',
            'lowest_plan' => $entitlements->lowestPlanWithEngine(LanguageRouter::STREAMING_ENGINES)?->key,
        ]);
    }

    /**
     * The seconds [$assist] (the person's running Live Assist session beside the recording) has left for its captions on a
     * plan without live captions (since 2.0.0-ch): 0 once the app stopped refreshing it (as an abandoned session,
     * `assist.abandoned_after_seconds`), or once the month's Live Assist time or AI budget is used up.
     */
    private static function assistSecondsLeft(AssistSession $assist): int
    {
        if (($assist->last_token_at ?? $assist->started_at)->lt(now()->subSeconds((int) config('assist.abandoned_after_seconds', 1200)))) {
            return 0;
        }
        $left = app(AssistPlans::class)->left((int) $assist->workspace_id, (int) $assist->user_id, false);

        return $left['cents_left'] > 0 ? (int) $left['seconds_left'] : 0;
    }

    /**
     * `429 streaming_busy`: nothing started; the app keeps "Starting…" and asks again after Retry-After (also in the
     * body as `retry_after_ms`, since 2.0.0-ba).
     */
    private static function busy(int $seconds): ApiError
    {
        $seconds = max(1, $seconds);

        return new ApiError(429, 'streaming_busy', self::BUSY, ['retry_after_ms' => $seconds * 1000], ['Retry-After' => (string) $seconds]);
    }

    /**
     * No engine has room for the start (since 2.0.0-da): `429 engines_full` for an app that keeps the sound meanwhile
     * ([$changes]), else the wait it knows, `429 streaming_busy`, for [$seconds].
     */
    private static function noRoom(SttUseCase $useCase, bool $changes, int $seconds = LiveEngines::RETRY_SECONDS): ApiError
    {
        if (! $changes) {
            return self::busy($seconds);
        }

        return new ApiError(429, 'engines_full', $useCase === SttUseCase::Dictation ? self::NO_ROOM_TO_SPEAK : self::NO_ROOM,
            ['retry_after_ms' => LiveEngines::RETRY_SECONDS * 1000], ['Retry-After' => (string) LiveEngines::RETRY_SECONDS]);
    }

    /** What the app hears when the provider gave no grant: a plain sentence and a code, the details in the server log. */
    private function grantError(Throwable $e, SttUseCase $useCase): Throwable
    {
        if ($e instanceof ProviderNotConfigured) {
            // The apps get a plain sentence for people; which credential is missing (it names the provider) is for the
            // operator, in the server log (since v1.8.1, W-003).
            Log::warning('Streaming token refused: the speech provider is not configured', ['use_case' => $useCase->value, 'detail' => $e->getMessage()]);

            return new ApiError(503, 'provider_not_configured', $useCase === SttUseCase::Dictation ? self::DICTATION_NOT_SET_UP : self::NOT_SET_UP);
        }
        if ($e instanceof RequestException || $e instanceof ConnectionException || $e instanceof NoTemporaryKey) {
            report($e);

            return new ApiError(502, 'provider_error', match (true) {
                $e instanceof RequestException => 'The speech provider rejected the token request.',
                $e instanceof ConnectionException => 'The speech provider could not be reached.',
                default => 'The speech provider did not answer as expected.',
            });
        }

        return $e;
    }

    /** Live captions need an open session of this device, still `recording` and younger than four hours. */
    private function assertOpenSession(Device $device, ?string $sessionId): void
    {
        if ($sessionId === null || $sessionId === '') {
            $message = 'The session id field is required for live captions.';

            throw new ApiError(422, 'session_required', $message, ['errors' => ['session_id' => [$message]]]);
        }

        $session = CaptureSession::query()->where('device_id', $device->id)->find($sessionId);
        if (! $session instanceof CaptureSession) {
            // A call read without saving is no recording: its own row says whether its captions may start.
            if (app(UnsavedCalls::class)->running($device, $sessionId) !== null) {
                return;
            }

            throw new ApiError(404, 'session_not_found', 'Session not found.');
        }
        if ($session->status !== SessionStatus::Recording || $session->created_at->lte(now()->subHours(self::MAX_SESSION_HOURS))) {
            throw new ApiError(409, 'session_not_recording', 'Live captions need an open recording session.');
        }
    }
}
