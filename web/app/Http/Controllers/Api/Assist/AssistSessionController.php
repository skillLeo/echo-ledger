<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Assist;

use App\Enums\SessionStatus;
use App\Exceptions\ApiError;
use App\Http\Controllers\Controller;
use App\Jobs\MakeAssistReportJob;
use App\Models\AssistPrep;
use App\Models\AssistSession;
use App\Models\AssistSuggestion;
use App\Models\AssistTurn;
use App\Models\CaptureSession;
use App\Models\Device;
use App\Models\Scopes\WorkspaceScope;
use App\Models\User;
use App\Services\Assist\AssistAsk;
use App\Services\Assist\AssistPlans;
use App\Services\Assist\AssistRecords;
use App\Services\Assist\AssistStt;
use App\Services\Assist\AssistTransport;
use App\Services\Assist\Http\Card;
use App\Services\Assist\Http\HttpBlock;
use App\Services\Assist\Http\LiveContext;
use App\Services\Assist\Http\LiveState;
use App\Services\Assist\PrepKeyTerms;
use App\Services\Assist\RelayToken;
use App\Services\Usage\AiPause;
use App\Services\Usage\AskOnce;
use App\Support\NotRead;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Live Assist sessions (docs/API_ASSIST.md "Sessions"): start one (live with a recording, or Practice), refresh its
 * tokens, send its final turns, end it, read it and its report, delete it, and say what was done with a suggestion.
 * Only the device's own person's sessions, in the device's workspace; anything else answers 404.
 */
final class AssistSessionController extends Controller
{
    public function __construct(
        private readonly AssistPlans $plans,
        private readonly RelayToken $relay,
        private readonly AssistStt $stt,
        private readonly AssistTransport $transport,
        private readonly HttpBlock $http,
        private readonly PrepKeyTerms $keyTerms,
    ) {}

    /** POST /api/assist/sessions — `stt:token`. */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'prep_id' => ['sometimes', 'nullable', 'string', 'max:26'],
            'mode' => ['sometimes', 'nullable', Rule::in(AssistPrep::MODES)],
            'platform' => ['required', Rule::in(AssistSession::PLATFORMS)],
            'recording_session_id' => ['sometimes', 'nullable', 'string', 'max:26'],
            'practice' => ['sometimes', 'boolean'],
            // Since 1.9.0-q: the transports the app knows; absent for apps that know only the relay.
            'transports' => ['sometimes', 'array', 'max:8'],
            'transports.*' => ['string', 'max:16'],
        ]);
        $device = $this->device($request);
        $practice = (bool) ($data['practice'] ?? false);
        if ($practice && ($data['recording_session_id'] ?? null) !== null) {
            throw new ApiError(422, 'validation_failed', 'Practice records nothing.', ['errors' => ['recording_session_id' => ['Practice records nothing.']]]);
        }
        $prep = ($data['prep_id'] ?? null) !== null ? $this->prep($device, (string) $data['prep_id']) : null;
        $recording = ($data['recording_session_id'] ?? null) !== null ? $this->recording($device, (string) $data['recording_session_id']) : null;
        // Practice runs the Practice mode on every plan; a live session the mode asked for, its prep's or Balanced, with
        // Balanced on the plan's best mode below it where the plan stops lower (Free's Fast).
        $mode = $practice ? $this->plans->modes($device->workspace_id, true)[0]
            : $this->plans->liveMode($device->workspace_id, (string) ($data['mode'] ?? ($prep !== null ? $prep->mode : 'balanced')), $device->user_id);
        $this->plans->assertMode($device->workspace_id, $mode, $practice, $device->user_id);
        // A quick look first, so a refusal asks nothing of the captions' provider; checked again, locked, below. Before
        // the budget: a session still on holds its token's budget, and the answer should name it.
        $this->assertNoneActive($device);
        $this->plans->assertLeft($device->workspace_id, $device->user_id, $practice);
        // Since launch (2.3): no new session while the month's AI spend is at its stop (AiPause); a call keeps its
        // captions, as when the allowance is used up.
        if (AiPause::on()) {
            throw new ApiError(402, 'budget_exhausted', __($practice ? AiPause::PRACTICE : AiPause::LIVE_ASSIST), ['fallback' => $practice ? 'none' : 'captions_only', 'reason' => AiPause::REASON]);
        }
        // Refused before anything is created: no transport this app knows (or the dedicated relay down), or no captions
        // where nothing else gives them (Practice, or a call without a recording; a running recording has its own).
        $known = array_values(array_intersect(AssistTransport::TRANSPORTS, (array) ($data['transports'] ?? [AssistTransport::TRANSPORT_RELAY])));
        $transport = $this->transport->choose($known);
        // The prep's names and terms, read once for the session's own captions and the recording's beside it.
        $scan = $prep instanceof AssistPrep ? $this->keyTerms->scan($prep) : null;
        // Since 1.10.11 no key is made for the session's own captions (`stt` is null); only the provider must be set up.
        if (! $this->stt->configured() && $recording === null) {
            throw new ApiError(503, 'provider_not_configured', 'Live captions are not set up on the server yet.');
        }

        $session = DB::transaction(function () use ($device, $data, $practice, $prep, $recording, $mode, $transport): AssistSession {
            // One assist session at a time per person, live or Practice: each spends what is left of the month, so two
            // at once would spend it twice. The person's row is locked so two starts at once cannot both pass.
            User::query()->whereKey($device->user_id)->lockForUpdate()->first();
            $this->assertNoneActive($device);
            $session = AssistSession::query()->create([
                'workspace_id' => $device->workspace_id,
                'user_id' => $device->user_id,
                'device_id' => $device->id,
                'assist_prep_id' => $prep?->id,
                'capture_session_id' => $recording?->id,
                'mode' => $mode,
                // The sold plan's key (business and personal are both the ultra tier), for the admin panel's numbers.
                'plan' => $this->plans->for($device->workspace_id, $device->user_id)['key'],
                'practice' => $practice,
                'platform' => (string) $data['platform'],
                'transport' => $transport,
                'auto_saved' => $prep !== null,
                'status' => 'active',
                'started_at' => now(),
                'last_token_at' => now(),
            ]);
            $prep?->forceFill(['status' => 'done', 'armed_until' => null])->save();

            return $session;
        });

        return response()->json([
            'session' => ['id' => $session->id, 'auto_saved' => $session->auto_saved, 'mode' => $session->mode, 'practice' => $session->practice],
            ...$this->transportBlocks($session),
            'stt' => null,
            // Since V23-32: the prep's names and terms for the recording's captions beside it.
            'captions' => $this->keyTerms->captions($session, $scan),
            'plan' => $this->planBlock($session),
        ], 201)->header('Cache-Control', 'no-store');
    }

    /**
     * POST /api/assist/sessions/{id}/token — `stt:token`: new relay and captions blocks; the budget as it is now, and
     * (since 1.9.0-r) the card's `plan` block again, so the minutes left it shows follow the month's use. `stt` is null
     * (since 1.10.11 no captions key is made for the session). It keeps the session on: one nobody asks a token for is
     * over after a while (AssistRecords::gone()).
     */
    public function token(Request $request, string $id): JsonResponse
    {
        $session = $this->active($request, $id);
        if ($session->transport === AssistTransport::TRANSPORT_RELAY) {
            $this->relay->assertReady();
        }
        $prep = $session->prep instanceof AssistPrep ? $session->prep : null;
        $scan = $prep !== null ? $this->keyTerms->scan($prep) : null;
        // Ended since it was read above: no token for it.
        if (! AssistRecords::signOfLife($session)) {
            throw self::over();
        }

        return response()->json([...$this->transportBlocks($session), 'stt' => null, 'captions' => $this->keyTerms->captions($session, $scan), 'plan' => $this->planBlock($session)])
            ->header('Cache-Control', 'no-store');
    }

    /**
     * The card's view of the allowance, live or Practice's as the session is: its modes, the month's assist seconds left
     * now (this session's time so far counted) and, since 1.9.0-r, the month's total, which the apps need to show "12
     * minutes of assist left this month". Apps that know only `modes` and `seconds_left` read those as before. Both are
     * null for the server's super admin, who has no limit: the apps then show no time line and never "used up".
     *
     * @return array{modes: list<string>, seconds_left: int|null, seconds_total: int|null}
     */
    private function planBlock(AssistSession $session): array
    {
        if ($this->plans->hasNoLimit($session->user_id)) {
            return ['modes' => $this->plans->modes($session->workspace_id, $session->practice, $session->user_id), 'seconds_left' => null, 'seconds_total' => null];
        }

        return [
            'modes' => $this->plans->modes($session->workspace_id, $session->practice, $session->user_id),
            'seconds_left' => $this->plans->left($session->workspace_id, $session->user_id, $session->practice)['seconds_left'],
            'seconds_total' => $this->plans->allowance($session->workspace_id, $session->practice, $session->user_id)['seconds'],
        ];
    }

    /**
     * `transport` and its block (1.9.0-q): the relay's address and token, or HTTP mode's endpoint and `ready`; the other
     * block null.
     *
     * @return array{transport: string, relay: array<string, string>|null, http: array<string, mixed>|null}
     */
    private function transportBlocks(AssistSession $session): array
    {
        return $session->transport === AssistTransport::TRANSPORT_HTTP
            ? ['transport' => AssistTransport::TRANSPORT_HTTP, 'relay' => null, 'http' => $this->http->block($session)]
            : ['transport' => AssistTransport::TRANSPORT_RELAY, 'relay' => $this->relay->block($session), 'http' => null];
    }

    /** POST /api/assist/sessions/{id}/turns — `sessions:write`: final turns; a client_ref seen before is ignored. */
    public function turns(Request $request, string $id): JsonResponse
    {
        $session = $this->active($request, $id);
        $data = $request->validate([
            'turns' => ['required', 'array', 'min:1', 'max:50'],
            'turns.*.client_ref' => ['required', 'string', 'max:64'],
            'turns.*.channel' => ['required', Rule::in(['me', 'other'])],
            'turns.*.start_ms' => ['required', 'integer', 'min:0', 'max:86400000'],
            'turns.*.end_ms' => ['required', 'integer', 'min:0', 'max:86400000', 'gte:turns.*.start_ms'],
            'turns.*.text' => ['required', 'string', 'max:4000'],
            'turns.*.language' => ['sometimes', 'nullable', 'string', 'max:16'],
            'turns.*.is_question' => ['sometimes', 'boolean'],
        ]);
        $accepted = 0;
        foreach ($data['turns'] as $turn) {
            $stored = AssistTurn::query()->firstOrCreate(
                ['assist_session_id' => $session->id, 'client_ref' => (string) $turn['client_ref']],
                ['channel' => $turn['channel'], 'start_ms' => (int) $turn['start_ms'], 'end_ms' => (int) $turn['end_ms'], 'text' => (string) $turn['text'],
                    'language' => $turn['language'] ?? null, 'is_question' => (bool) ($turn['is_question'] ?? false)],
            );
            $accepted += $stored->wasRecentlyCreated ? 1 : 0;
        }

        return response()->json(['accepted' => $accepted]);
    }

    /**
     * POST /api/assist/sessions/{id}/end — `sessions:write`. Since 1.9.0-l the person's own session still on in any of
     * their workspaces (what a 409 session_active named, so the app can end it and start again); otherwise as every
     * other route: this workspace's own session, 409 session_ended once it ended, anyone else's a 404. It ends now, or
     * where its last token ran out when its app had gone away for long (AssistRecords::goneAt()).
     */
    public function end(Request $request, string $id): JsonResponse
    {
        $session = $this->activeOf($this->device($request)->user_id)->find($id) ?? $this->active($request, $id);
        // Ended since it was read above: whoever did asked for its report.
        if (! AssistRecords::endSession($session)) {
            throw self::over();
        }
        MakeAssistReportJob::enqueue($session);

        return response()->json(['report' => 'queued']);
    }

    /** GET /api/assist/sessions?limit= — `library:read`. */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['limit' => ['sometimes', 'integer', 'min:1', 'max:100']]);
        $device = $this->device($request);
        $this->endAbandoned($device);
        $sessions = $this->query($device)->orderByDesc('started_at')->limit((int) ($data['limit'] ?? 20))->get();

        return response()->json(['data' => $sessions->map(fn (AssistSession $s): array => self::payload($s))->values()->all()]);
    }

    /** GET /api/assist/sessions/{id} — `library:read`. */
    public function show(Request $request, string $id): JsonResponse
    {
        return response()->json(self::payload($this->find($request, $id)));
    }

    /**
     * GET /api/assist/sessions/{id}/report — `library:read`; `404 report_not_ready` until the job has made it. While a
     * late post from the relay has it made again, the one made before is shown.
     */
    public function report(Request $request, string $id): JsonResponse
    {
        $session = $this->find($request, $id);
        if ($session->report === null) {
            throw new ApiError(404, 'report_not_ready', 'The report is not ready yet.');
        }

        return response()->json(['session_id' => $session->id, ...$session->report]);
    }

    /** DELETE /api/assist/sessions/{id} — `sessions:write`: the session and every word of it. */
    public function destroy(Request $request, string $id): Response
    {
        AssistRecords::eraseSession($this->find($request, $id));

        return response()->noContent();
    }

    /**
     * POST /api/assist/sessions/{id}/suggestions/{suggestionId}/action — `sessions:write`: what the person did with a
     * suggestion, or `shown` with the card's `render_ms` and `e2e_ms` (the first ones stay).
     */
    public function action(Request $request, string $id, string $suggestionId): Response
    {
        $session = $this->find($request, $id);
        if (preg_match('/^[A-Za-z0-9._:\/-]{1,128}$/', $suggestionId) !== 1) {
            throw new NotFoundHttpException;
        }
        $data = $request->validate([
            'action' => ['required', Rule::in([...AssistSuggestion::ACTIONS, 'shown'])],
            // With `shown` (V23-25, V23-31): how long the card took, numbers only, at most 10 minutes.
            'render_ms' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:600000'],
            'e2e_ms' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:600000'],
        ]);
        $key = ['assist_session_id' => $session->id, 'suggestion_id' => $suggestionId];
        if ($data['action'] === 'shown') {
            // The first time it was drawn counts; what the person did with it is never changed.
            $row = AssistSuggestion::query()->firstOrCreate($key);
            $row->forceFill([
                'render_ms' => $row->render_ms ?? (isset($data['render_ms']) ? (int) $data['render_ms'] : null),
                'e2e_ms' => $row->e2e_ms ?? (isset($data['e2e_ms']) ? (int) $data['e2e_ms'] : null),
            ])->save();

            return response()->noContent();
        }
        AssistSuggestion::query()->updateOrCreate($key, ['action' => $data['action'], 'action_at' => now()]);

        return response()->noContent();
    }

    /**
     * POST /api/assist/sessions/{id}/ask `{"question"}` — `sessions:write`, throttled: a question about the session,
     * answered from its own lines, summary and facts, with the moments it rests on. Nothing is stored.
     */
    public function ask(Request $request, string $id, AssistAsk $ask): JsonResponse
    {
        $data = $request->validate(['question' => ['required', 'string', 'max:'.(int) config('assist.ask.question_chars', 500)]]);

        $session = $this->find($request, $id);
        $device = $this->device($request);

        // What was left out is said in the text too: an app that knows no `not_read` shows it all the same.
        return response()->json(NotRead::said(AskOnce::answer(['call', $device->user_id, $device->workspace_id, $session->id], (string) $data['question'], AskOnce::key($request),
            fn (): array => $ask->ask($session, (string) $data['question']))));
    }

    /** @return array<string, mixed> a session as the apps read it */
    public static function payload(AssistSession $session): array
    {
        return [
            'id' => $session->id,
            'prep_id' => $session->assist_prep_id,
            'recording_session_id' => $session->capture_session_id,
            'mode' => $session->mode,
            'practice' => $session->practice,
            'platform' => $session->platform,
            'auto_saved' => $session->auto_saved,
            'status' => $session->status,
            'started_at' => $session->started_at->toAtomString(),
            'ended_at' => $session->ended_at?->toAtomString(),
            'seconds' => $session->seconds(),
            'report' => $session->report_status === 'none' ? null : $session->report_status,
        ];
    }

    /**
     * Ends [$session] at [$at]: its assist time is counted from then on. Everybody who ends one comes here through
     * AssistRecords (endSession(), endIfGone()), which says when and lets it happen once.
     */
    public static function close(AssistSession $session, \DateTimeInterface $at): void
    {
        $session->forceFill([
            'status' => 'ended',
            'ended_at' => $at,
            'seconds_used' => max(0, (int) $session->started_at->diffInSeconds($at, true)),
            'report_status' => 'queued',
        ])->save();
        // HTTP mode keeps the call's context and the card in the cache while it runs: gone with it. Only once the end is
        // saved for everybody, so a message that comes just now finds the session over and writes nothing there again.
        DB::afterCommit(function () use ($session): void {
            app(LiveContext::class)->forget($session);
            app(LiveState::class)->forget($session);
            app(Card::class)->forget($session);
        });
    }

    /**
     * `409 session_active` while the person has an assist session on, live or Practice, in any of their workspaces
     * (1.9.0-k: it names that session, its kind and its device, so the app can end it and start again). One whose
     * app stopped refreshing is ended first.
     */
    private function assertNoneActive(Device $device): void
    {
        $this->endAbandoned($device);
        $active = $this->activeOf($device->user_id)->orderByDesc('started_at')->first();
        if ($active instanceof AssistSession) {
            throw new ApiError(409, 'session_active', 'Live Assist is already on in another call or Practice. End it there first.', [
                'session_id' => $active->id, 'practice' => $active->practice, 'device_id' => $active->device_id,
            ]);
        }
    }

    /**
     * The person's sessions still on, in every workspace (as AssistPlans::left counts their time).
     *
     * @return Builder<AssistSession>
     */
    private function activeOf(int $userId): Builder
    {
        return AssistSession::query()->withoutGlobalScopes()->where('user_id', $userId)->where('status', 'active');
    }

    /**
     * The person's sessions whose app stopped refreshing its token are over, in any workspace (AssistRecords::gone()):
     * each ends where its last token did, so its time is not counted on. The job of every 5 minutes does the same for
     * everybody (assist:sweep); a start doesn't wait for it.
     */
    private function endAbandoned(Device $device): void
    {
        foreach (AssistRecords::gone(AssistSession::query()->withoutGlobalScopes()->where('user_id', $device->user_id))->get() as $stale) {
            AssistRecords::endIfGone($stale);
        }
    }

    /** @return Builder<AssistSession> */
    private function query(Device $device): Builder
    {
        return AssistSession::query()->withoutGlobalScope(WorkspaceScope::class)
            ->where('workspace_id', $device->workspace_id)->where('user_id', $device->user_id);
    }

    private function find(Request $request, string $id): AssistSession
    {
        $session = $this->query($this->device($request))->find($id);
        if (! $session instanceof AssistSession) {
            throw new NotFoundHttpException;
        }

        return $session;
    }

    /** A session that is still on; `409 session_ended` otherwise. */
    private function active(Request $request, string $id): AssistSession
    {
        $session = $this->find($request, $id);
        if ($session->ended()) {
            throw self::over();
        }

        return $session;
    }

    /** What a session that is over answers its app: every version of the apps knows this code. */
    private static function over(): ApiError
    {
        return new ApiError(409, 'session_ended', 'This Live Assist session has ended.');
    }

    private function prep(Device $device, string $id): AssistPrep
    {
        $prep = AssistPrep::query()->withoutGlobalScope(WorkspaceScope::class)
            ->where('workspace_id', $device->workspace_id)->where('user_id', $device->user_id)->find($id);
        if (! $prep instanceof AssistPrep) {
            throw new NotFoundHttpException;
        }

        return $prep;
    }

    /** The recording made at the same time: a session of this device's person, in this workspace, still recording. */
    private function recording(Device $device, string $id): CaptureSession
    {
        $recording = CaptureSession::query()->withoutGlobalScope(WorkspaceScope::class)->where('workspace_id', $device->workspace_id)
            ->where('user_id', $device->user_id)->find($id);
        if (! $recording instanceof CaptureSession) {
            throw new NotFoundHttpException;
        }
        if ($recording->status !== SessionStatus::Recording) {
            throw new ApiError(422, 'validation_failed', 'That recording is not running.', ['errors' => ['recording_session_id' => ['That recording is not running.']]]);
        }

        return $recording;
    }

    private function device(Request $request): Device
    {
        /** @var Device $device */
        $device = $request->user();

        return $device;
    }
}
