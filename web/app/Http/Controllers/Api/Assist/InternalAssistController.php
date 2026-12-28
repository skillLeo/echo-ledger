<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Assist;

use App\Enums\SttProviderKey;
use App\Http\Controllers\Controller;
use App\Jobs\MakeAssistReportJob;
use App\Models\AssistSession;
use App\Models\AssistSuggestion;
use App\Models\AssistUncharged;
use App\Models\AssistUsage;
use App\Models\Scopes\WorkspaceScope;
use App\Models\UsageLedgerEntry;
use App\Services\Assist\AssistPlans;
use App\Services\Assist\AssistRoutes;
use App\Services\CredentialVault;
use App\Services\SettingsRepository;
use App\Services\Usage\AiRest;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The internal Live Assist API, relay → server (docs/API_ASSIST.md "Internal"), behind VerifyAssistRelay. What the relay
 * sends is in services/assist-relay/src/internal.rs. A session the server does not know answers 404, which the relay
 * does not try again.
 */
final class InternalAssistController extends Controller
{
    /**
     * GET /api/internal/assist/providers: the provider keys (memory only on the relay), the models and the mode map, and
     * since V23-07 the routes (AssistRoutes::forRelay): the relay takes them in place of its own, so Go deeper streams
     * as the server says, with its fallback settings, and a route can be changed without an app update.
     */
    public function providers(CredentialVault $vault, SettingsRepository $settings): JsonResponse
    {
        $keys = [];
        foreach ((array) config('assist.relay_providers', []) as $provider) {
            // A company that may not hear customers does not read their calls either: the relay gets no key of it.
            $engine = SttProviderKey::tryFrom((string) $provider);
            $key = $engine === null || $settings->mayHear($engine) ? $vault->get((string) $provider, 'api_key') : null;
            if ($key !== null) {
                $keys[(string) $provider] = $key;
            }
        }
        $models = [];
        foreach ((array) config('assist.models', []) as $id => $model) {
            // The relay reads each model strictly: optional parts are left out rather than sent empty, and so are the
            // prices no released relay knows. It would refuse the whole list for one (an hour's cache it prices itself).
            $model = Arr::except((array) $model, ['fast', 'price.cache_write_1h', 'long_context.cache_write_1h']);
            $models[(string) $id] = array_filter($model, fn (mixed $v): bool => $v !== null && $v !== []);
        }
        $modes = [];
        foreach ((array) config('assist.modes', []) as $mode => $plan) {
            $modes[(string) $mode] = array_filter((array) $plan, fn (mixed $v): bool => $v !== null);
        }

        // The usage kinds this server takes (1.9.0-s): a relay bills a kind it would refuse as `regenerate`.
        return response()->json(['keys' => (object) $keys, 'models' => $models, 'modes' => $modes, 'usage_kinds' => array_values((array) config('assist.usage_kinds')),
            'routes' => AssistRoutes::forRelay()])->header('Cache-Control', 'no-store');
    }

    /**
     * POST /api/internal/assist/usage: one model call's tokens and cost, a suggestion's or (since 1.9.0-h) a practice
     * question's, the facts ledger's or the summary's; the same suggestion_id once only. A Practice session's usage
     * counts against Practice's allowance (AssistPlans::left).
     */
    public function usage(Request $request): JsonResponse
    {
        $data = $request->validate([
            'suggestion_id' => ['required', 'string', 'max:128'],
            'session_id' => ['required', 'string', 'max:26'],
            'model' => ['required', 'string', 'max:128'],
            'provider' => ['required', 'string', 'max:20'],
            'mode' => ['required', 'string', 'max:10'],
            // Since 1.9.0-h: the relay's suggestion kinds and its background calls (practice_question, facts, summary).
            'kind' => ['required', Rule::in((array) config('assist.usage_kinds'))],
            'trigger' => ['sometimes', 'nullable', 'string', 'max:20'],
            'outcome' => ['sometimes', 'nullable', 'string', 'max:20'],
            // Since V23-31 (PROTOCOL.md "Speed and cost per route"): codes and a number; a malformed one is left out
            // (code()), never the record.
            'route' => ['nullable'],
            'error' => ['nullable'],
            'refusal' => ['nullable'],
            'deeper_units' => ['nullable'],
            'fallback' => ['sometimes', 'boolean'],
            'tokens' => ['required', 'array'],
            'tokens.input' => ['required', 'integer', 'min:0'],
            'tokens.cached' => ['required', 'integer', 'min:0'],
            'tokens.written' => ['required', 'integer', 'min:0'],
            'tokens.output' => ['required', 'integer', 'min:0'],
            'cost_usd' => ['required', 'numeric', 'min:0', 'max:1000'],
            'estimated' => ['sometimes', 'boolean'],
            'latency' => ['sometimes', 'nullable', 'array'],
            'at' => ['sometimes', 'nullable', 'date'],
            // Since V23-15 (PROTOCOL.md 9, 10): whether it was a Go deeper answer, and whether it ran in the grace after
            // the month's live minutes. Lenient like V23-31's: anything but a true or false is left out (flag()), never
            // the record.
            'deeper' => ['nullable'],
            'grace' => ['nullable'],
        ]);
        // A session deleted since is still charged: deleting it never undoes what it spent.
        $session = $this->session((string) $data['session_id'], withTrashed: true);
        if (AssistUsage::query()->where('suggestion_id', $data['suggestion_id'])->exists()) {
            return response()->json(['stored' => false]);
        }
        $at = isset($data['at']) ? Carbon::parse((string) $data['at'])->utc() : now();
        try {
            self::record($session, $data, $at);
        } catch (UniqueConstraintViolationException) {
            // The same suggestion twice at once (the relay's retry racing the first): the first one counts.
            return response()->json(['stored' => false]);
        }

        return response()->json(['stored' => true]);
    }

    /**
     * Stores one suggestion's usage for [$session], and counts it in the month's usage ledger.
     *
     * @param  array<string, mixed>  $data
     */
    public static function record(AssistSession $session, array $data, Carbon $at): void
    {
        DB::transaction(function () use ($data, $session, $at): void {
            AssistUsage::query()->create([
                'assist_session_id' => $session->id,
                'workspace_id' => $session->workspace_id,
                'user_id' => $session->user_id,
                'suggestion_id' => $data['suggestion_id'],
                'provider' => $data['provider'],
                'model' => $data['model'],
                'mode' => $data['mode'],
                // The plan the session started on (the workspace's plan now for a session from before it was kept): what the
                // admin panel's cost per plan counts.
                'plan' => $session->plan ?? app(AssistPlans::class)->for($session->workspace_id, $session->user_id)['key'],
                'kind' => $data['kind'],
                'route' => self::code($data['route'] ?? null, 24),
                'trigger' => $data['trigger'] ?? null,
                'outcome' => $data['outcome'] ?? null,
                'error' => self::code($data['error'] ?? null, 40),
                'refusal' => self::code($data['refusal'] ?? null, 32),
                'deeper_units' => is_numeric($data['deeper_units'] ?? null) && $data['deeper_units'] >= 0 && $data['deeper_units'] <= 10 ? round((float) $data['deeper_units'], 1) : null,
                'fallback' => (bool) ($data['fallback'] ?? false),
                'input_tokens' => (int) $data['tokens']['input'],
                'cached_tokens' => (int) $data['tokens']['cached'],
                'written_tokens' => (int) $data['tokens']['written'],
                'output_tokens' => (int) $data['tokens']['output'],
                'cost_usd' => round((float) $data['cost_usd'], 6),
                'estimated' => (bool) ($data['estimated'] ?? false),
                'latency' => is_array($data['latency'] ?? null) ? array_filter($data['latency'], 'is_numeric') : null,
                'grace' => self::flag($data['grace'] ?? null) === true,
                'occurred_at' => $at,
            ]);
            self::ledger($session, $data, $at);
        });
    }

    /** A yes or no of a usage record (V23-15: grace, deeper): true or false, also as 1, 0, "true" or "false"; else null. */
    private static function flag(mixed $value): ?bool
    {
        return is_bool($value) || is_int($value) || is_string($value) ? filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) : null;
    }

    /**
     * A code of a usage record (V23-31: route, error, refusal): lower case, letters, digits, `_`, `-` and `.`, at most
     * [$max]; anything else is left out, and the record still counts (its cost is never lost to a code).
     */
    private static function code(mixed $value, int $max): ?string
    {
        $code = is_string($value) ? mb_strtolower(trim($value)) : '';

        return $code !== '' && strlen($code) <= $max && preg_match('/^[a-z0-9_.-]+$/', $code) === 1 ? $code : null;
    }

    /**
     * Counts one model call of [$session] in the month's usage ledger (Usage pages, the CSV), with every other use.
     *
     * @param  array<string, mixed>  $data  suggestion_id, provider, model, tokens and cost_usd
     */
    public static function ledger(AssistSession $session, array $data, Carbon $at): void
    {
        UsageLedgerEntry::query()->create([
            'workspace_id' => $session->workspace_id,
            'user_id' => $session->user_id,
            'device_id' => $session->device_id,
            'capture_session_id' => $session->capture_session_id,
            'report_id' => 'assist/'.$data['suggestion_id'],
            'source' => UsageLedgerEntry::SOURCE_SERVER,
            'use_case' => 'live_assist',
            'provider' => (string) $data['provider'],
            'model' => mb_substr((string) $data['model'], 0, 64),
            'duration_ms' => 0,
            'channels' => 1,
            'billed_ms' => 0,
            'input_tokens' => (int) $data['tokens']['input'] + (int) $data['tokens']['cached'] + (int) $data['tokens']['written'],
            'output_tokens' => (int) $data['tokens']['output'],
            'unit_price_usd' => 0,
            'cost_usd' => round((float) $data['cost_usd'], 6),
            'billable' => true,
            'occurred_at' => $at,
        ]);
    }

    /** POST /api/internal/assist/suggestions: the words of a suggestion that was shown, for the report. */
    public function suggestions(Request $request): JsonResponse
    {
        $data = $request->validate([
            'suggestion_id' => ['required', 'string', 'max:128'],
            'session_id' => ['required', 'string', 'max:26'],
            'turn_id' => ['sometimes', 'nullable', 'string', 'max:128'],
            'kind' => ['sometimes', 'nullable', 'string', 'max:20'],
            'mode' => ['sometimes', 'nullable', 'string', 'max:10'],
            'model' => ['sometimes', 'nullable', 'string', 'max:128'],
            'replaces' => ['sometimes', 'nullable', 'string', 'max:128'],
            'text' => ['required', 'string', 'max:20000'],
            'at' => ['sometimes', 'nullable', 'date'],
        ]);
        $session = $this->session((string) $data['session_id']);
        AssistSuggestion::query()->updateOrCreate(
            ['assist_session_id' => $session->id, 'suggestion_id' => $data['suggestion_id']],
            [
                'turn_id' => $data['turn_id'] ?? null, 'kind' => $data['kind'] ?? null, 'mode' => $data['mode'] ?? null,
                'model' => $data['model'] ?? null, 'replaces' => $data['replaces'] ?? null, 'text' => $data['text'],
                'shown_at' => isset($data['at']) ? Carbon::parse((string) $data['at'])->utc() : now(),
            ],
        );
        MakeAssistReportJob::stale($session);

        return response()->json(['stored' => true]);
    }

    /**
     * POST /api/internal/assist/facts `{session_id, facts: [...], at}`: the whole facts ledger as it is now; it replaces
     * the stored one (encrypted), unless the stored one was written later (a late retry changes nothing).
     */
    public function facts(Request $request): JsonResponse
    {
        $data = $request->validate([
            'session_id' => ['required', 'string', 'max:26'],
            'facts' => ['present', 'array', 'max:500'],
            'facts.*' => ['required', 'string', 'max:2000'],
            'at' => ['sometimes', 'nullable', 'date'],
        ]);

        return $this->replace((string) $data['session_id'], 'facts', array_values($data['facts']), $data['at'] ?? null);
    }

    /**
     * POST /api/internal/assist/summary `{session_id, summary, at}`: the running summary as it is now; it replaces the
     * stored one (encrypted), unless the stored one was written later.
     */
    public function summary(Request $request): JsonResponse
    {
        $data = $request->validate([
            'session_id' => ['required', 'string', 'max:26'],
            'summary' => ['present', 'nullable', 'string', 'max:20000'],
            'at' => ['sometimes', 'nullable', 'date'],
        ]);

        return $this->replace((string) $data['session_id'], 'summary', $data['summary'], $data['at'] ?? null);
    }

    /**
     * POST /api/internal/assist/uncharged (V23-15, PROTOCOL.md 9) `{id, session_id, seconds, reason, at}`: seconds of a
     * session lost to our own failures (a provider outage or a relay restart), which the month's time leaves out. Once
     * per id (a retry changes nothing); a session gives back at most AssistUncharged::PER_SESSION_SECONDS in all, a
     * session the server does not know answers 404.
     */
    public function uncharged(Request $request): JsonResponse
    {
        $data = $request->validate([
            'id' => ['required', 'string', 'max:128'],
            'session_id' => ['required', 'string', 'max:26'],
            'seconds' => ['required', 'integer', 'min:0', 'max:'.AssistUncharged::PER_SESSION_SECONDS],
            'reason' => ['required', Rule::in(AssistUncharged::REASONS)],
            'at' => ['sometimes', 'nullable', 'date'],
        ]);
        $session = $this->session((string) $data['session_id'], withTrashed: true);
        $stored = DB::transaction(function () use ($data, $session): bool {
            AssistSession::query()->withoutGlobalScopes()->withTrashed()->whereKey($session->id)->lockForUpdate()->first();
            if (AssistUncharged::query()->whereKey($data['id'])->exists()) {
                return false;
            }
            $given = (int) AssistUncharged::query()->where('assist_session_id', $session->id)->sum('seconds');
            AssistUncharged::query()->create([
                'id' => $data['id'], 'assist_session_id' => $session->id, 'workspace_id' => $session->workspace_id, 'user_id' => $session->user_id,
                'seconds' => max(0, min((int) $data['seconds'], AssistUncharged::PER_SESSION_SECONDS - $given)), 'reason' => $data['reason'],
                'occurred_at' => isset($data['at']) ? Carbon::parse((string) $data['at'])->utc() : now(),
            ]);

            return true;
        });

        return response()->json(['stored' => $stored]);
    }

    /**
     * POST /api/internal/assist/refused (PROTOCOL.md 9) `{kind}`: the AI company answered the relay that our account gets
     * no answers for now (`no_credit`, or `limit`). Nobody asks here either for the pause, and the admin console says it
     * (AiRest). The relay sends it once for each of its own pauses.
     */
    public function refused(Request $request): JsonResponse
    {
        $data = $request->validate(['kind' => ['required', Rule::in(AiRest::KINDS)]]);
        AiRest::refused((string) $data['kind']);

        return response()->json(['stored' => true]);
    }

    /** Stores [$value] as the session's [$field] (facts or summary) written at [$at], unless what is stored is newer. */
    private function replace(string $sessionId, string $field, mixed $value, ?string $at): JsonResponse
    {
        $session = $this->session($sessionId);
        $written = $at !== null ? Carbon::parse($at)->utc() : now();
        $stored = DB::transaction(function () use ($session, $field, $value, $written): bool {
            $locked = AssistSession::query()->withoutGlobalScope(WorkspaceScope::class)->lockForUpdate()->findOrFail($session->id);
            $storedAt = $locked->getAttribute($field.'_at');
            if ($storedAt instanceof Carbon && $storedAt->greaterThan($written)) {
                return false;
            }
            $locked->forceFill([$field => $value, $field.'_at' => $written])->save();

            return true;
        });
        if ($stored) {
            MakeAssistReportJob::stale($session);
        }

        return response()->json(['stored' => $stored]);
    }

    /** The session the relay names: 404 when unknown, or deleted (except for usage, which is always charged). */
    private function session(string $id, bool $withTrashed = false): AssistSession
    {
        $session = AssistSession::query()->withoutGlobalScope(WorkspaceScope::class)->when($withTrashed, fn ($q) => $q->withTrashed())->find($id);
        if (! $session instanceof AssistSession) {
            throw new NotFoundHttpException;
        }

        return $session;
    }
}
