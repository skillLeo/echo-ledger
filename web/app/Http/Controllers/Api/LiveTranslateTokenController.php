<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Enums\SttProviderKey;
use App\Enums\SttUseCase;
use App\Exceptions\ApiError;
use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Services\CredentialVault;
use App\Services\Health\ErrorAlerts;
use App\Services\LiveTranslate\LiveTranslateBudget;
use App\Services\Usage\AiOff;
use App\Services\Usage\AiPause;
use App\Services\Usage\BudgetGuard;
use App\Services\Usage\EngineRoom;
use App\Services\Usage\StreamingGrants;
use App\Services\Usage\SttGrants;
use App\Services\Workspaces\PlanLimits;
use App\Services\Workspaces\Workspaces;
use App\Stt\SonioxFallback;
use App\Stt\SonioxKey;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\Rule;

/**
 * POST /api/live-translate/token (since v1.3, Phase B): a short-lived Soniox key for Live Translate on the phone (game
 * voice chat and videos, translated as they are heard). The phone opens Soniox's real-time WebSocket itself with it;
 * no audio passes through this server and the account key never leaves it. The phone asks again before the key
 * expires.
 *
 * Live Translate has its own monthly budget in each workspace (LiveTranslateBudget): at 100 % no key is given, unless
 * an owner or admin of the workspace chose "Continue this month anyway" on the phone (`continue_over_budget`), and
 * past twice the budget to nobody. Since 2.0.0-cb it also counts in the server's US$ limit and stops at AI stops at
 * (AiPause), as the other AI features do.
 *
 * Since launch (2.3): each key is kept (App\Services\Usage\SttGrants): it is redeemable at most what the budget leaves
 * plus 5 minutes (EXPIRES_IN_SECONDS at most), no key is given while too many of the person's live sessions have no
 * usage report yet (429 live_sessions_open with Retry-After), and a key no report came under is charged at its
 * lifetime once it ran out.
 *
 * Since 2.0.0-ck (MA-01): an app that sends the key with the connection (Authorization: Bearer) lists
 * `protocols: ["soniox_rt_header"]`. From Soniox's cutoff (App\Stt\SonioxKey, 15 Jan 2027) Soniox refuses a key sent
 * only in the first message, so an app that does not list it gets `403 not_allowed` instead of a key.
 */
final class LiveTranslateTokenController extends Controller
{
    /** The longest a key is redeemable (SttGrants::TRANSLATE_KEY_SECONDS); less when the budget is nearly used. */
    public const EXPIRES_IN_SECONDS = SttGrants::TRANSLATE_KEY_SECONDS;

    /** "Continue this month anyway" goes up to this many times the budget. */
    public const OVER_BUDGET_CAP = 2;

    /** `503 provider_not_configured`: the one answer that names the provider, as the phone reads it. */
    public const NEEDS_KEY = 'Live Translate needs a Soniox key. Add it in API Credentials, then try again.';

    public const WEBSOCKET_URL = 'wss://stt-rt.soniox.com/transcribe-websocket';

    /** What an app before 2.0.0-ck is told from Soniox's cutoff (MA-01). No "key" or "credit": older phones read those. */
    public const NEEDS_UPDATE = 'Live Translate needs the latest version of the app.';

    /** The service takes no stream now. The phones out there show these words. */
    private const NOT_NOW = 'Live Translate could not start right now. Try again in a minute.';

    private const TEMPORARY_KEY_URL = 'https://api.soniox.com/v1/auth/temporary-api-key';

    public function __invoke(Request $request, CredentialVault $vault, LiveTranslateBudget $budget, StreamingGrants $grants, SttGrants $sttGrants, EngineRoom $room): JsonResponse
    {
        /** @var Device $device */
        $device = $request->user();
        $data = $request->validate([
            'mode' => ['required', Rule::in(['game', 'watch'])],
            'target_language' => ['required', 'string', 'regex:/^[a-z]{2}$/'],
            'language_hints' => ['nullable', 'array', 'max:4'],
            'language_hints.*' => ['string', 'regex:/^[a-z]{2}$/'],
            'continue_over_budget' => ['sometimes', 'boolean'],
            // Since 2.0.0-bx: the app reports every key it is given (SttTokenController's `reports_all`).
            'reports_all' => ['sometimes', 'boolean'],
            // Since 2.0.0-ck: `soniox_rt_header`, the app sends the key with the connection (App\Stt\SonioxKey).
            'protocols' => ['nullable', 'array', 'max:8'],
            'protocols.*' => ['string', 'max:32'],
        ]);
        app(PlanLimits::class)->assertFeature($device->workspace_id, 'live_translate', $device->user_id);
        // Since 2.0.0-bv: the admin's off switch (AiOff), `403 turned_off`.
        AiOff::refuse(AiOff::LIVE_TRANSLATE);
        // MA-01: from the cutoff Soniox refuses a key sent only in the first message, as every app before 2.0.0-ck sends
        // it. Such an app is told to update (after the plan and the off switch, so updating is what it needs), instead
        // of a key Soniox would refuse. 403, not Live Assist's 426: the phones out there stop on a 403 and show the
        // words, and would ask again without end on any other status.
        if (! SonioxKey::sentWithConnection($data['protocols'] ?? null) && ! SonioxKey::inMessageWorks()) {
            // A code the apps of 2.2.0 know, or they show words of their own in place of these.
            throw new ApiError(403, 'not_allowed', __(self::NEEDS_UPDATE));
        }
        // Since 2.0.0-cb: the server's AI stop (AiPause), as the other AI features, now that the server's US$ limit counts
        // Live Translate; the limit itself with what is on its way (as live captions stop); and nothing left before AI
        // stops at once what is on its way is counted. Its own code and status, so the phones out there stop and say the
        // budget is used up; `reason` tells the two apart. "Continue this month anyway" is for the workspace's budget only.
        $serverLeft = $sttGrants->translateLeftUsd();
        if (AiPause::on() || app(BudgetGuard::class)->limitReached() || ($serverLeft !== null && $serverLeft <= 0)) {
            throw new ApiError(403, 'budget_exceeded', __(AiPause::LIVE_TRANSLATE), ['reason' => AiPause::REASON]);
        }
        $spending = $budget->state($device->workspace_id);
        if ($spending['reached']) {
            $this->assertMayContinue($device, (float) $spending['used_usd'], (float) $spending['limit_usd'], $request->boolean('continue_over_budget'));
        }
        // Since 2.0.0-ca: while the server asks for it, a key goes only to an app that reports every key it is given.
        $sttGrants->requireReports($request->boolean('reports_all'), 'Live Translate');
        $sttGrants->assertRoom($device, SttGrants::KIND_TRANSLATE);
        $key = $vault->get('soniox', 'api_key');
        if ($key === null || $key === '') {
            // Kept as it is: the phone tells this case apart by "Soniox key" (TranslateBudget.kt), and only the person who
            // runs the server can add it. The other answers below say the service in plain words (since v1.8.1, W-003);
            // the phone reads "did not accept the key" and "credit" in them (v1.8.0), or the code with "credit" and "key"
            // (v1.8.1, TranslateBudget.tokenProblem).
            throw new ApiError(503, 'provider_not_configured', self::NEEDS_KEY);
        }
        // Its stream takes from the same places as captions, dictation and Madad, and never one of a call that is on
        // (EngineRoom). Nothing else translates here, so without room it can't start now, in words the phones know.
        $place = $room->take(SttProviderKey::Soniox->value, 1);
        if ($place === null) {
            throw new ApiError(502, 'provider_error', self::NOT_NOW);
        }
        // Its grant counts from then on by itself, or it got none.
        app()->terminating(static fn () => $room->giveBack(SttProviderKey::Soniox->value, $place));
        // What the month's budget leaves (twice it once someone chose to continue), plus 5 minutes.
        $useCase = $data['mode'] === 'game' ? SttUseCase::GameTranslate : SttUseCase::WatchTranslate;
        $limit = $spending['limit_usd'];
        $lengths = $sttGrants->translateSeconds((float) $spending['used_usd'], $limit === null ? null : ($spending['reached'] ? $limit * self::OVER_BUDGET_CAP : $limit), $useCase, $serverLeft);
        try {
            $answer = Http::withToken($key)->acceptJson()->connectTimeout(10)->timeout(15)
                // Since 2.0.0-by Soniox ends each stream the key opens at what the budget leaves (the key opens more than
                // one: the phone starts a new stream on it after a rest).
                ->post(self::TEMPORARY_KEY_URL, ['usage_type' => 'transcribe_websocket', 'expires_in_seconds' => $lengths['key_seconds'],
                    'max_session_duration_seconds' => max(1, min(SttGrants::TRANSLATE_STREAM_SECONDS, $lengths['stream_seconds']))]);
            ErrorAlerts::liveAnswer(SttProviderKey::Soniox->value, $answer);
            $answer = $answer->throw()->json();
        } catch (RequestException $e) {
            throw new ApiError(502, 'provider_error', match ($e->response->status()) {
                401, 403 => 'The Live Translate service did not accept the key in API Credentials. Check it there, then try again.',
                402 => 'The Live Translate service has no credit left. Add credit to its account, then try again.',
                default => self::NOT_NOW,
            });
        } catch (ConnectionException) {
            throw new ApiError(502, 'provider_error', "The Live Translate service could not be reached. Check the server's internet connection, then try again.");
        }
        $temporary = is_array($answer) ? ($answer['api_key'] ?? null) : null;
        if (! is_string($temporary) || $temporary === '') {
            // A passing fault: no "key" in these words, which the phone (v1.8.1) reads as "not set up on the server".
            throw new ApiError(502, 'provider_error', 'The Live Translate service did not answer as expected. Try again in a minute.');
        }

        // What this device reports with POST /api/usage counts from here on.
        $grants->note($device);
        $kept = $sttGrants->note($device, SttGrants::KIND_TRANSLATE, $useCase->value, SttProviderKey::Soniox->value, 1, $lengths['key_seconds'], $lengths['key_seconds'] + $lengths['stream_seconds'],
            $request->boolean('reports_all'));

        return response()->json([
            'provider' => 'soniox',
            'api_key' => $temporary,
            'expires_at' => is_string($answer['expires_at'] ?? null) ? $answer['expires_at'] : now()->addSeconds($lengths['key_seconds'])->toAtomString(),
            'websocket_url' => self::WEBSOCKET_URL,
            'model' => SonioxFallback::model(),
            'translation' => ['type' => 'one_way', 'target_language' => $data['target_language']],
            'language_hints' => array_values(array_unique($data['language_hints'] ?? [])),
            'budget' => $spending,
            // Since 2.0.0-bx: the key's grant, which the stream's usage report names.
            'grant_id' => $kept->id,
        ])->header('Cache-Control', 'no-store');
    }

    /** The budget is used up: `403 budget_exceeded`, unless someone who may spend more asked to, and it is not spent twice over. */
    private function assertMayContinue(Device $device, float $used, float $limit, bool $asked): void
    {
        $person = $device->user;
        $mayDecide = $person->is_super_admin || app(Workspaces::class)->roleOf($person, $device->workspace_id)?->manages() === true;
        $capped = $used >= $limit * self::OVER_BUDGET_CAP;
        if ($asked && $mayDecide && ! $capped) {
            return;
        }
        throw new ApiError(403, 'budget_exceeded', match (true) {
            ! $mayDecide => sprintf("Live Translate's budget of $%.2f for this month is used up. Ask an owner of this workspace.", $limit),
            $capped => sprintf('Live Translate has used twice its budget of $%.2f this month. Raise it in Settings → Game translate.', $limit),
            default => sprintf("Live Translate's budget of $%.2f for this month is used up. Raise it in Settings → Game translate, or continue this month anyway.", $limit),
        });
    }
}
