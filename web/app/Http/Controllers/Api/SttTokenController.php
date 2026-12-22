<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Enums\SessionStatus;
use App\Enums\SttProviderKey;
use App\Enums\SttUseCase;
use App\Exceptions\ApiError;
use App\Http\Controllers\Controller;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\Device;
use App\Services\Assist\PracticeSpeech;
use App\Services\Assist\PrepKeyTerms;
use App\Services\SettingsRepository;
use App\Services\Usage\AdmittedStart;
use App\Services\Usage\BudgetGuard;
use App\Services\Usage\StreamingGrants;
use App\Services\Usage\StreamingStarts;
use App\Services\Usage\UsageLedger;
use App\Services\Workspaces\PlanLimits;
use App\Stt\Data\StreamingRequest;
use App\Stt\Exceptions\ProviderNotConfigured;
use App\Stt\LanguageChoice;
use App\Stt\LanguageRouter;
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
 * Checks run in the documented order: validation → session → client → captions off → monthly limit → new sessions this
 * minute → provider.
 *
 * Since 2.0.0-ax use case `practice` with the person's practice session hears a practice's answers: dictation's engine
 * and one channel, checked against the server's monthly limit and the Practice budget instead of the person's own
 * transcription minutes (PracticeSpeech), so someone with no minutes left can still practise; each such token is noted
 * as the practice's grant, which its usage reports count against. A session of theirs that is not a practice gets
 * dictation's token and checks; someone else's, or a practice another device started, answers 404; a practice that is
 * deleted, ended, abandoned or older than 4 hours 409.
 */
final class SttTokenController extends Controller
{
    /** Live captions are refused for a session this old or older (docs/API.md `session_not_recording`). */
    public const MAX_SESSION_HOURS = 4;

    /** What the apps show when no streaming engine is set up (code `provider_not_configured`, since v1.8.1). */
    public const NOT_SET_UP = 'Live captions are not set up on the server yet. Ask your admin.';

    /** The same for dictation. */
    public const DICTATION_NOT_SET_UP = 'Dictation is not set up on the server yet. Ask your admin.';

    /** `429 streaming_busy`: the account's new live sessions for this minute are used; the app asks again after Retry-After. */
    public const BUSY = 'Many live sessions started this minute. Try again in a moment.';

    public function __invoke(Request $request, SttManager $stt, SettingsRepository $settings, BudgetGuard $budget, PlanLimits $limits, LanguageRouter $router, StreamingGrants $grants, StreamingStarts $starts, SttRefusals $refusals, PracticeSpeech $practices): JsonResponse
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
        ]);

        $practice = $data['use_case'] === PracticeSpeech::USE_CASE ? $practices->forToken($device, $data['session_id'] ?? null) : null;
        // A practice streams with dictation's engine: one channel, the person's microphone.
        $useCase = $data['use_case'] === PracticeSpeech::USE_CASE ? SttUseCase::Dictation : SttUseCase::from($data['use_case']);
        if ($useCase === SttUseCase::LiveCaptions) {
            $this->assertOpenSession($device, $data['session_id'] ?? null);
        }

        $channels = $useCase === SttUseCase::Dictation ? ['me'] : array_values(array_unique($data['channels'] ?? ['me', 'client']));
        if ($useCase === SttUseCase::LiveCaptions && $settings->captionChannels() === 'client_only') {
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

        // Since V23-32: captions a running Call Assistant listens to (its session beside this recording) hear the prep's
        // names and terms, merged with the project's and the server's own, and end a line after at least 128 ms of
        // silence, so fewer questions are split in two. Plain captions stay as they are. Read only once the captions
        // are on and within the month's limits.
        $assist = $useCase === SttUseCase::LiveCaptions ? PrepKeyTerms::runningAssist((int) $device->user_id, $data['session_id'] ?? null) : null;
        $keyterms = $assist !== null ? app(PrepKeyTerms::class)->merged(PrepKeyTerms::prepOf($assist), $client) : $stt->keytermsFor($client);

        // The language picks the engine for live captions too (App\Stt\LanguageRouter): the device's choice (the chip
        // on the pill or the notification), else the recording's, the client's, the console default.
        $language = LanguageChoice::normalize($data['language'] ?? null)
            ?? ($useCase === SttUseCase::LiveCaptions ? LanguageChoice::normalize(CaptureSession::query()->find($data['session_id'] ?? '')?->language) : null)
            ?? LanguageChoice::normalize($client?->language) ?? LanguageChoice::normalize($settings->get('default_language'));
        $provider = $useCase === SttUseCase::LiveCaptions ? $router->live($language)->provider : $settings->providerFor($useCase);
        $driver = $stt->driver($provider);

        // Each channel's grant starts one provider session: AssemblyAI refuses an account's new sessions past its limit
        // per minute (close 1008), so a start past this device's or person's share, or the account's limit, waits here
        // instead (counts logged, nothing else). A grant that fails gives its starts back.
        $admitted = null;
        if ($provider === SttProviderKey::AssemblyAi) {
            $admitted = $starts->admit((int) $device->user_id, (string) $device->id, $provider->value, count($channels));
            if (is_int($admitted)) {
                throw new ApiError(429, 'streaming_busy', self::BUSY, [], ['Retry-After' => (string) $admitted]);
            }
        }

        try {
            try {
                $grant = $driver->streamingGrant(new StreamingRequest(
                    useCase: $useCase,
                    channels: $channels,
                    sampleRate: (int) ($data['sample_rate'] ?? 16000),
                    language: $language,
                    keyterms: $keyterms,
                    assist: $assist !== null,
                ));
            } catch (ProviderNotConfigured $e) {
                // The apps get a plain sentence for people; which credential is missing (it names the provider) is for
                // the operator, in the server log (since v1.8.1, W-003).
                Log::warning('Streaming token refused: the speech provider is not configured', ['use_case' => $useCase->value, 'detail' => $e->getMessage()]);

                throw new ApiError(503, 'provider_not_configured', $useCase === SttUseCase::Dictation ? self::DICTATION_NOT_SET_UP : self::NOT_SET_UP);
            } catch (RequestException $e) {
                report($e);

                throw new ApiError(502, 'provider_error', 'The speech provider rejected the token request.');
            } catch (ConnectionException $e) {
                report($e);

                throw new ApiError(502, 'provider_error', 'The speech provider could not be reached.');
            }
        } catch (Throwable $e) {
            if ($admitted instanceof AdmittedStart) {
                try {
                    $starts->giveBack($admitted);
                } catch (Throwable $giveBack) {
                    // The start stays counted until its minute ends; the app hears the grant's own failure.
                    Log::warning('Live sessions not given back after a failed grant', ['provider' => $admitted->provider, 'sessions' => $admitted->sessions, 'error' => $giveBack::class]);
                }
            }

            throw $e;
        }

        // What this device reports with POST /api/usage counts from here on; a practice's reports, under this grant.
        $grants->note($device, count($channels));
        if ($practice !== null) {
            $practices->grant($device, $practice, $grant);
        }
        // ADM-01: only an AssemblyAI token lets the device report a refused live session for the admin's alert.
        if ($grant->provider === SttProviderKey::AssemblyAi->value) {
            $refusals->noteGrant($device);
        }
        // The model this recording's captions run on (Fast English can differ from the stored one), for the usage ledger.
        if ($practice === null && is_string($data['session_id'] ?? null) && $data['session_id'] !== '') {
            UsageLedger::rememberStreamingModel($grant->provider, (string) $data['session_id'], $grant->grants[0]['ws_url'] ?? null);
        }

        return response()->json($grant->toArray())->header('Cache-Control', 'no-store');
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
            throw new ApiError(404, 'session_not_found', 'Session not found.');
        }
        if ($session->status !== SessionStatus::Recording || $session->created_at->lte(now()->subHours(self::MAX_SESSION_HOURS))) {
            throw new ApiError(409, 'session_not_recording', 'Live captions need an open recording session.');
        }
    }
}
