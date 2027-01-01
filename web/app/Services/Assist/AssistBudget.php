<?php

declare(strict_types=1);

namespace App\Services\Assist;

use App\Exceptions\ApiError;
use App\Http\Controllers\Api\Assist\InternalAssistController;
use App\Models\AssistSession;
use App\Models\AssistUsage;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The server's own model calls for Live Assist (the report, Ask) reserve their worst case before they are sent, so
 * several at once can never spend more than is left (v1.9 L7, the security review of Ask):
 *
 * - reserve(): with the person's row locked, checks what is left of the session's allowance (AssistPlans::left, which
 *   counts every usage row, the pending ones too) and, when the worst case fits, writes a pending usage row for it;
 * - settle(): the row takes the call's real cost (or stays at the worst case, estimated, when the answer was lost
 *   after sending) and goes into the month's usage ledger;
 * - release(): a call that was never sent (or never billed) gives its reservation back.
 *
 * A Go deeper reserves its units of the person's month the same way (reserveDeeper()): checked and written on its
 * pending row in the same lock, so two sessions of one person never both take the last unit.
 *
 * A reservation whose process died stays at its worst case: never less than was spent.
 */
final class AssistBudget
{
    public const PENDING = 'pending';

    /** reserveDeeper(): the person's Go deeper units this month can't take the tier's. */
    public const UNITS_USED_UP = 'units_used_up';

    /**
     * `ai.reason` of a report, and `reason` of a refused question, while the money is there and only held: the person's
     * running session has the rest of the month for its token (AssistPlans::held()), until it is over.
     */
    public const HELD = 'held';

    public function __construct(private readonly AssistPlans $plans) {}

    /**
     * Reserves [$cents] (the call's worst case) for a [$kind] call of [$session], as usage row [$id] (in [$mode], the
     * session's when not given); null when it does not fit what is left, leaving [$keepCents] for what must still fit
     * beside it (a background call leaves the suggestions' reserve).
     */
    public function reserve(AssistSession $session, string $kind, string $model, int $cents, string $id, ?string $mode = null, int $keepCents = 0): ?AssistUsage
    {
        $row = $this->book($session, $kind, $model, $cents, $id, $mode, $keepCents, 0.0);

        return $row instanceof AssistUsage ? $row : null;
    }

    /**
     * Reserves a Go deeper of [$session]: [$cents] as reserve() does, and [$units] of the person's Go deeper units this
     * month (AssistPlans::deeperLeft, which counts every row's, the pending ones' too), written on the pending row. The
     * units go back with the row (release()) or when the settled record carries 0 (SuggestionEngine::marks(): no words
     * shown); a request killed on the way keeps them (the sweep settles its row as it is).
     *
     * @return AssistUsage|self::UNITS_USED_UP|null null: the cents do not fit what is left
     */
    public function reserveDeeper(AssistSession $session, string $kind, string $model, int $cents, string $id, string $mode, float $units): AssistUsage|string|null
    {
        return $this->book($session, $kind, $model, $cents, $id, $mode, 0, $units);
    }

    /**
     * Whether [$cents] for a call of [$session], which reserve() refused, are only held for the person's running session
     * (HELD) and free again when that is over; else they are used up. With [$withPending] false what calls on their way
     * have reserved counts as held too: it is settled in minutes, mostly for far less.
     */
    public function heldBack(AssistSession $session, int $cents, bool $withPending = true): bool
    {
        $left = $this->plans->left($session->workspace_id, $session->user_id, $session->practice, $this->plans->onNow($session->user_id)?->id, $withPending);

        return $cents <= $left['cents_left'];
    }

    /** Refuses [$cents] for a call of [$session] that do not fit now, without reserving any: refusal(). */
    public function assertFits(AssistSession $session, int $cents): void
    {
        if ($cents > $this->plans->left($session->workspace_id, $session->user_id, $session->practice)['cents_left']) {
            throw $this->refusal($session, $cents);
        }
    }

    /** What a person reads when [$cents] for a call of [$session] do not fit: that another one is running, or that the month is used up. */
    public function refusal(AssistSession $session, int $cents): ApiError
    {
        if ($this->heldBack($session, $cents)) {
            return new ApiError(402, 'budget_exhausted', $session->practice
                ? 'A practice is running now. Try again when it is over.'
                : 'A call is running now. Try again when it is over.', ['fallback' => 'none', 'reason' => self::HELD]);
        }

        return new ApiError(402, 'budget_exhausted', $session->practice
            ? 'This month\'s Practice allowance is used up. It starts again next month.'
            : 'This month\'s Live Assist allowance is used up.', ['fallback' => 'none']);
    }

    /** @return AssistUsage|self::UNITS_USED_UP|null */
    private function book(AssistSession $session, string $kind, string $model, int $cents, string $id, ?string $mode, int $keepCents, float $units): AssistUsage|string|null
    {
        return DB::transaction(function () use ($session, $kind, $model, $cents, $id, $mode, $keepCents, $units): AssistUsage|string|null {
            // One person's reservations one at a time, whichever device or job asks.
            User::query()->whereKey($session->user_id)->lockForUpdate()->first();
            if ($units > 0) {
                $left = $this->plans->deeperLeft($session->workspace_id, $session->user_id);
                if ($left !== null && $left < $units) {
                    return self::UNITS_USED_UP;
                }
            }
            if ($cents + $keepCents > $this->plans->left($session->workspace_id, $session->user_id, $session->practice)['cents_left']) {
                return null;
            }

            return AssistUsage::query()->create([
                'assist_session_id' => $session->id, 'workspace_id' => $session->workspace_id, 'user_id' => $session->user_id,
                'suggestion_id' => $id, 'provider' => (string) (AssistModels::spec($model)['provider'] ?? 'anthropic'), 'model' => $model,
                'mode' => $mode ?? $session->mode, 'plan' => $session->plan ?? $this->plans->for($session->workspace_id, $session->user_id)['key'],
                'kind' => $kind, 'trigger' => $kind, 'outcome' => self::PENDING, 'estimated' => true,
                'cost_usd' => round($cents / 100, 6), 'deeper_units' => $units > 0 ? $units : null, 'occurred_at' => now(),
            ]);
        });
    }

    /**
     * The reservation takes the call's real tokens and cost (the catalog's [$catalogModel] prices), or the worst case
     * when [$lost], and is counted in the month's usage ledger.
     *
     * @param  array{input: int, cached: int, written: int, output: int}  $tokens
     */
    public function settle(AssistUsage $reservation, string $catalogModel, string $model, array $tokens, bool $lost = false): void
    {
        DB::transaction(function () use ($reservation, $catalogModel, $model, $tokens, $lost): void {
            // Settled once: the call's own settle and the sweep may meet; whoever comes second finds it done.
            $reservation = AssistUsage::query()->whereKey($reservation->id)->lockForUpdate()->first();
            if (! $reservation instanceof AssistUsage || $reservation->outcome !== self::PENDING) {
                return;
            }
            $cost = $lost ? (float) $reservation->cost_usd : AssistReport::costUsd($catalogModel, $tokens);
            $reservation->forceFill([
                'model' => $model, 'outcome' => $lost ? 'lost' : 'done', 'estimated' => $lost,
                'input_tokens' => $tokens['input'], 'cached_tokens' => $tokens['cached'], 'written_tokens' => $tokens['written'], 'output_tokens' => $tokens['output'],
                'cost_usd' => round($cost, 6),
            ])->save();
            $session = AssistSession::query()->withoutGlobalScopes()->withTrashed()->findOrFail($reservation->assist_session_id);
            InternalAssistController::ledger($session, [
                'suggestion_id' => $reservation->suggestion_id, 'provider' => $reservation->provider, 'model' => $model,
                'tokens' => $tokens, 'cost_usd' => $cost,
            ], Carbon::parse($reservation->occurred_at));
        });
    }

    /**
     * A live suggestion's reservation takes what the suggestion cost, summed over every model it asked (the answer and
     * an attempt given up for the fallback), and is counted in the month's usage ledger. [$costUsd] is the sum, priced
     * by the caller from the catalog; [$model] is the model that answered.
     *
     * [$marks] are the record's route, Go deeper units, refusal category and error code, when it has them (V23-31).
     *
     * @param  array{input: int, cached: int, written: int, output: int}  $tokens
     * @param  array<string, float|null>|null  $latency
     * @param  array{route?: string, deeper_units?: float, refusal?: string, error?: string}  $marks
     */
    public function settleCall(AssistUsage $reservation, string $model, array $tokens, float $costUsd, bool $estimated, string $outcome, bool $fallback = false, ?array $latency = null, array $marks = []): void
    {
        DB::transaction(function () use ($reservation, $model, $tokens, $costUsd, $estimated, $outcome, $fallback, $latency, $marks): void {
            $reservation = AssistUsage::query()->whereKey($reservation->id)->lockForUpdate()->first();
            if (! $reservation instanceof AssistUsage || $reservation->outcome !== self::PENDING) {
                return;
            }
            $reservation->forceFill([
                'model' => $model, 'provider' => (string) (AssistModels::spec($model)['provider'] ?? $reservation->provider), 'outcome' => $outcome,
                'estimated' => $estimated, 'fallback' => $fallback, 'latency' => $latency !== null ? array_filter($latency, 'is_numeric') : null,
                'input_tokens' => $tokens['input'], 'cached_tokens' => $tokens['cached'], 'written_tokens' => $tokens['written'], 'output_tokens' => $tokens['output'],
                'cost_usd' => round($costUsd, 6),
                // Go deeper's units come with the marks (SuggestionEngine::marks(): its tier's once its first words were
                // shown, whatever the outcome, else 0, which gives the reserved ones back); without them the
                // reservation's stay as they are (a killed request's, settled by the sweep, keep them).
                ...array_intersect_key($marks, array_flip(['route', 'deeper_units', 'refusal', 'error'])),
            ])->save();
            $session = AssistSession::query()->withoutGlobalScopes()->withTrashed()->findOrFail($reservation->assist_session_id);
            InternalAssistController::ledger($session, [
                'suggestion_id' => $reservation->suggestion_id, 'provider' => $reservation->provider, 'model' => $model,
                'tokens' => $tokens, 'cost_usd' => $costUsd,
            ], Carbon::parse($reservation->occurred_at));
        });
    }

    /** Gives back a reservation whose call was never sent, or never billed. */
    public function release(AssistUsage $reservation): void
    {
        $reservation->delete();
    }
}
