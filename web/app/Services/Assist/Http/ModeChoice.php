<?php

declare(strict_types=1);

namespace App\Services\Assist\Http;

use App\Models\AssistSession;
use App\Services\Assist\AssistPlans;
use App\Services\Assist\AssistRoutes;

/**
 * The mode a session in HTTP mode runs now, as the relay chooses it (services/assist-relay/src/budget.rs choose_mode):
 * the most capable allowed mode at or below the one asked for that the budget left still pays for, keeping room for
 * its usual reserve of suggestions (one in Fast) and for one suggestion at its worst case; `captions_only` when none
 * does (captions never stop). It follows what is spent, not what calls in flight have reserved, so the mode never moves
 * for a call in flight. `evaluate()` tells the app when it changes, as the relay's `mode_changed`.
 *
 * Past the month's Light line (CA-A10, AssistPlans::lightAtCents: 90% of the live budget spent) the deep jobs run on
 * Light: the mode asked for steps down to Fast for the budget, and Go deeper runs on Light (SuggestionEngine). The app
 * hears `notice` `budget_light` once while the deep jobs run on Light, whatever stepped them down, as from the relay.
 */
class ModeChoice
{
    public const CAUSE_REQUESTED = 'requested';

    public const CAUSE_PLAN = 'plan';

    public const CAUSE_BUDGET = 'budget';

    public const CAUSE_TIME = 'time';

    /** Mode ranks for "rising": captions only, then Fast up to Max. */
    private const RANK = ['captions_only' => 0, 'fast' => 1, 'balanced' => 2, 'deep' => 3, 'max' => 4];

    public function __construct(
        private readonly AssistPlans $plans,
        private readonly Pricing $pricing,
        private readonly LiveContext $context,
        private readonly LiveState $state,
    ) {}

    public function effective(AssistSession $session, ?int $contextTokens = null): string
    {
        return $this->choose($session, $this->requested($session), $contextTokens)['mode'];
    }

    /** The mode Me asked for: the last `settings.mode` of the call's context, else the one the session started with. */
    public function requested(AssistSession $session): string
    {
        $asked = $this->context->get($session)['settings']['mode'] ?? null;

        return is_string($asked) && in_array($asked, (array) config('assist.modes_order'), true) ? $asked : $session->mode;
    }

    /**
     * The mode to run and why it is not the requested one (null: none), with the cents left of the budget it was chosen
     * from (spent only), for the Light line's checks that follow (lightZone(), noticeLight()) to read no second time.
     *
     * @return array{mode: string, cause: string|null, cents_left: int}
     */
    public function choose(AssistSession $session, string $requested, ?int $contextTokens = null): array
    {
        $left = $this->plans->left($session->workspace_id, $session->user_id, $session->practice, withPending: false);
        $cents = $left['cents_left'];
        if ($left['seconds_left'] <= 0) {
            return ['mode' => 'captions_only', 'cause' => self::CAUSE_TIME, 'cents_left' => $cents];
        }
        $order = array_values((array) config('assist.modes_order', ['max', 'deep', 'balanced', 'fast']));
        $allowed = array_values(array_filter($order, fn (string $m): bool => in_array($m, $this->plans->modes($session->workspace_id, $session->practice, $session->user_id), true)));
        $rank = fn (string $mode): int => (int) array_search($mode, $order, true);
        // Capped by the request; when the plan allows only modes above it, the cheapest of those.
        $candidates = array_values(array_filter($allowed, fn (string $m): bool => $rank($m) >= $rank($requested)));
        if ($candidates === [] && $allowed !== []) {
            $candidates = [end($allowed)];
        }
        if ($candidates === []) {
            return ['mode' => 'captions_only', 'cause' => self::CAUSE_PLAN, 'cents_left' => $cents];
        }
        $capped = $candidates[0];
        // Past the month's Light line: Fast, for the budget, when the plan gave more.
        if (in_array('fast', $candidates, true) && $candidates !== ['fast'] && $this->pastLine($session, $cents)) {
            $candidates = ['fast'];
        }
        $micros = $cents * 10_000;
        $reserve = (int) config('assist.http.reserve_suggestions', 3);
        $settings = (array) ($this->context->get($session)['settings'] ?? []);
        foreach ($candidates as $mode) {
            // A mode needs room for its usual reserve of suggestions (one in Fast) and for one at its worst case.
            $need = max($this->pricing->modeEstimate($mode, $contextTokens) * ($mode === 'fast' ? 1 : $reserve), $this->pricing->modeWorst($mode, $contextTokens, $settings));
            if ($need <= $micros) {
                return ['mode' => $mode, 'cause' => match (true) {
                    $mode !== $capped => self::CAUSE_BUDGET,
                    $capped === $requested => self::CAUSE_REQUESTED,
                    default => self::CAUSE_PLAN,
                }, 'cents_left' => $cents];
            }
        }

        return ['mode' => 'captions_only', 'cause' => self::CAUSE_BUDGET, 'cents_left' => $cents];
    }

    /**
     * Whether [$session]'s month is past its Light line: what is left of the live budget (spent only) is at or below
     * AssistPlans::lightAtCents. Never in Practice, on a plan with nothing above Light (Free), or for the super admin.
     * [$centsLeft]: what choose() read, when it just did.
     */
    public function lightZone(AssistSession $session, ?int $centsLeft = null): bool
    {
        return $this->pastLine($session, $centsLeft ?? $this->plans->left($session->workspace_id, $session->user_id, $session->practice, withPending: false)['cents_left']);
    }

    private function pastLine(AssistSession $session, int $centsLeft): bool
    {
        $line = $this->plans->lightAtCents($session->workspace_id, $session->user_id, $session->practice);

        return $line !== null && $centsLeft <= $line;
    }

    /** Remembers [$mode] as the one the app was last told (the start and refresh answers carry it in `ready`). */
    public function announce(AssistSession $session, string $mode): void
    {
        $this->state->setMode($session, $mode, false);
    }

    /**
     * Looks at the mode again and, when it moved since the app was last told, sends `mode_changed` on [$stream]. [$why]
     * is `settings` (the app asked), `request` (a suggestion is starting) or `spend` (a call was charged).
     *
     * @return string the effective mode now
     */
    public function evaluate(AssistSession $session, EventStream $stream, string $why): string
    {
        $next = $this->choose($session, $this->requested($session));
        $known = $this->state->mode($session);
        $previous = $known['mode'] ?? null;
        if ($previous === null) {
            // Nothing announced yet (a session from before the first `ready` was kept): this is the starting point.
            $this->state->setMode($session, $next['mode']);
            $this->noticeLight($session, $stream, $next, false);

            return $next['mode'];
        }
        if ($previous === $next['mode']) {
            $this->noticeLight($session, $stream, $next, $known['limited']);

            return $next['mode'];
        }
        $rising = self::RANK[$next['mode']] > self::RANK[$previous];
        $reason = match (true) {
            $next['cause'] === self::CAUSE_TIME => 'assist_time',
            $next['cause'] === self::CAUSE_BUDGET => 'budget',
            $next['cause'] === self::CAUSE_PLAN => 'plan',
            $why === 'settings' => 'requested',
            $rising => 'budget_restored',
            default => 'requested',
        };
        $this->state->setMode($session, $next['mode'], $reason === 'budget');
        $stream->send('mode_changed', ['from' => $previous, 'to' => $next['mode'], 'reason' => $reason]);
        // The budget stepped the deep jobs down (Best, then Standard, then Light): one line on the card; the step to
        // Light says it once.
        $tier = fn (string $mode): int => $mode === 'captions_only' ? 0 : (int) array_search(AssistRoutes::modeTier($mode), AssistRoutes::TIERS, true);
        if ($reason === 'budget' && $next['mode'] !== 'captions_only' && $tier($next['mode']) < $tier($previous)) {
            if ($tier($next['mode']) === 0) {
                $this->state->setLightNoticed($session, false);
                $this->noticeLight($session, $stream, $next, true);
            } else {
                $stream->send('notice', ['code' => 'budget_light']);
            }
        } else {
            $this->noticeLight($session, $stream, $next, $reason === 'budget');
        }

        return $next['mode'];
    }

    /**
     * `notice` `budget_light` once while the deep jobs run on Light (the relay's notice_light): past the month's Light
     * line on a plan with Go deeper in a live session, or the budget stepped the mode down to Fast. It may come again
     * once the money is back. [$chosen] is choose()'s answer, its cents left read once.
     *
     * @param  array{mode: string, cause: string|null, cents_left: int}  $chosen
     */
    private function noticeLight(AssistSession $session, EventStream $stream, array $chosen, bool $limited): void
    {
        $mode = $chosen['mode'];
        $tiers = $this->plans->tiers($session->workspace_id, $session->user_id);
        $pastLine = ! $session->practice && (in_array('standard', $tiers, true) || in_array('best', $tiers, true)) && $this->lightZone($session, $chosen['cents_left']);
        $light = $pastLine || ($limited && $mode === 'fast');
        if (! $light) {
            $this->state->setLightNoticed($session, false);
        } elseif ($mode !== 'captions_only' && ! $this->state->lightNoticed($session)) {
            $this->state->setLightNoticed($session, true);
            $stream->send('notice', ['code' => 'budget_light']);
        }
    }
}
