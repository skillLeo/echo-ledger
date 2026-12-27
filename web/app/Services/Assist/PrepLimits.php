<?php

declare(strict_types=1);

namespace App\Services\Assist;

use App\Exceptions\ApiError;
use App\Models\AssistPrep;
use App\Models\AssistUsage;
use App\Models\Plan;
use App\Services\Entitlements\Entitlements;
use App\Services\SettingsRepository;
use App\Services\Usage\AiPause;
use App\Services\Usage\AiRest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Get ready's limits (V23-14): one source, config/assist_prep.php, read per plan. Every prep payload and GET
 * /api/me/entitlements (`limits.prep`) carry the same numbers; the apps never hard-code one. A limit reached answers a
 * code (`403 limit_reached` with `limit`, `value` and `lowest_plan`), never a sentence for the apps to show.
 */
final class PrepLimits
{
    public const TIERS = ['light', 'standard', 'best'];

    public function __construct(private readonly AssistPlans $assist, private readonly SettingsRepository $settings) {}

    /**
     * The limits of [$workspaceId]'s plan for [$userId].
     *
     * @return array{files: int, pages: int, voice_notes: int, saved_cvs: int, voice_notes_month: int, corrections: int, file_mb: int, photo_mb: int, voice_seconds: int, item_chars: int, tiers: list<string>, default_tier: string, voice_words: bool}
     */
    public function for(int $workspaceId, int $userId): array
    {
        $key = $this->assist->plan($workspaceId, $userId)->key;
        $limits = self::planLimits($key);
        $tiers = $this->tiers($workspaceId, $userId);

        return [
            'files' => $limits['files'],
            'pages' => $limits['pages'],
            'voice_notes' => $limits['voice_notes'],
            'saved_cvs' => $limits['saved_cvs'],
            'voice_notes_month' => $limits['voice_notes_month'],
            'corrections' => (int) config('assist_prep.corrections', 5),
            'file_mb' => (int) config('assist_prep.file_mb', 20),
            'photo_mb' => (int) config('assist_prep.photo_mb', 10),
            'voice_seconds' => (int) config('assist_prep.voice_seconds', 180),
            'item_chars' => (int) config('assist_prep.item_chars', 20000),
            'tiers' => $tiers['tiers'],
            'default_tier' => $tiers['default'],
            // Since 1.10.2: this server can put spoken words into a field now (POST …/voice-words, AssistPrepWork::
            // SERVER_FEATURES' `prep_voice_words`): ffmpeg and an engine that hears a clip are set up. The apps show
            // that microphone only when this is true. Each use takes one of `voice_notes_month`, never one of `voice_notes`.
            'voice_words' => app(PrepVoice::class)->available(),
        ];
    }

    /** @return array{files: int, pages: int, voice_notes: int, saved_cvs: int, voice_notes_month: int} */
    public static function planLimits(string $planKey): array
    {
        $all = (array) config('assist_prep.limits', []);
        $limits = (array) ($all[$planKey] ?? $all['default'] ?? []);

        return [
            'files' => (int) ($limits['files'] ?? 3),
            'pages' => (int) ($limits['pages'] ?? 10),
            'voice_notes' => (int) ($limits['voice_notes'] ?? 3),
            'saved_cvs' => (int) ($limits['saved_cvs'] ?? 1),
            'voice_notes_month' => (int) ($limits['voice_notes_month'] ?? 10),
        ];
    }

    /**
     * The tiers [$userId] may pick on [$workspaceId]'s plan and its default; the super admin every tier.
     *
     * @return array{tiers: list<string>, default: string}
     */
    public function tiers(int $workspaceId, int $userId): array
    {
        if ($this->assist->hasNoLimit($userId)) {
            return ['tiers' => self::TIERS, 'default' => 'standard'];
        }

        $plan = $this->assist->plan($workspaceId, $userId);

        return self::planTiers($plan->key, $plan);
    }

    /**
     * The model tiers of a plan config/assist_prep.php doesn't name (one made in Admin › Plans): its `default`, Light and
     * Standard. The one default for such a plan's tier switches, for Get ready, Go deeper (AssistPlans::config) and the
     * form alike.
     *
     * @return list<string>
     */
    public static function newPlanTiers(): array
    {
        $tiers = array_values(array_intersect(self::TIERS, (array) config('assist_prep.plan_tiers.default.tiers', ['light', 'standard'])));

        return in_array('light', $tiers, true) ? $tiers : ['light', ...$tiers];
    }

    /**
     * The tiers of [$planKey] (config/assist_prep.php), or, since the plans' model tiers are switches in Admin › Plans,
     * as its [$row] switched them (AssistPlans::planTiers), the default Standard when it has it.
     *
     * @return array{tiers: list<string>, default: string}
     */
    public static function planTiers(string $planKey, ?Plan $row = null): array
    {
        $all = (array) config('assist_prep.plan_tiers', []);
        $plan = (array) ($all[$planKey] ?? $all['default'] ?? ['tiers' => ['light'], 'default' => 'light']);
        $tiers = array_values(array_intersect(self::TIERS, (array) ($plan['tiers'] ?? ['light'])));
        $tiers = AssistPlans::planTiers($tiers === [] ? ['light'] : $tiers, $row);

        return ['tiers' => $tiers === [] ? ['light'] : $tiers, 'default' => in_array($plan['default'] ?? null, $tiers, true) ? (string) $plan['default'] : $tiers[0] ?? 'light'];
    }

    /**
     * The tier a Get ready runs at: the one asked for when the plan has it (its default when none is asked). Free (a plan
     * with Light only) runs Light whatever is asked; a tier above another plan answers `403 feature_not_in_plan`.
     */
    public function tierFor(int $workspaceId, int $userId, ?string $asked): string
    {
        $tiers = $this->tiers($workspaceId, $userId);
        if ($asked === null || $asked === '') {
            return $tiers['default'];
        }
        if (in_array($asked, $tiers['tiers'], true)) {
            return $asked;
        }
        if ($tiers['tiers'] === ['light']) {
            return 'light';
        }
        throw new ApiError(403, 'feature_not_in_plan', 'This tier is not in the plan.', ['feature' => 'prep_'.$asked, 'lowest_plan' => $this->lowestPlan(fn (string $key, Plan $row): bool => in_array($asked, self::planTiers($key, $row)['tiers'], true))]);
    }

    public static function model(string $tier): string
    {
        return (string) (config("assist_prep.tiers.{$tier}") ?? config('assist_prep.tiers.light', 'claude-haiku-5-5'));
    }

    /** `403 limit_reached` when [$used] of [$limit] reach [$key]'s value. */
    public function assertBelow(int $workspaceId, int $userId, string $key, int $used): void
    {
        if ($this->assist->hasNoLimit($userId)) {
            return;
        }
        $value = $this->for($workspaceId, $userId)[$key];
        if ($used >= $value) {
            throw $this->reached($key, $value);
        }
    }

    public function reached(string $key, int $value): ApiError
    {
        return new ApiError(403, 'limit_reached', 'This limit is reached.', [
            'limit' => $key,
            'value' => $value,
            'lowest_plan' => $this->lowestPlan(fn (string $plan): bool => (self::planLimits($plan)[$key] ?? 0) > $value),
        ]);
    }

    /** The cheapest plan on offer [$fits] holds for. */
    private function lowestPlan(callable $fits): ?string
    {
        foreach (app(Entitlements::class)->offered() as $plan) {
            if ($fits($plan->key, $plan)) {
                return $plan->key;
            }
        }

        return null;
    }

    /**
     * The month's prep budget of [$workspaceId]'s plan, in US cents (none for the super admin: PHP_INT_MAX): since
     * V23-15 the plan's own money for preparing (Admin › Plans, `prep_usd`), else config/assist_prep.php's.
     */
    public function budgetCents(int $workspaceId, int $userId): int
    {
        if ($this->assist->hasNoLimit($userId)) {
            return PHP_INT_MAX;
        }
        $plan = $this->assist->plan($workspaceId, $userId);
        if ($plan->prep_usd !== null) {
            return max(0, (int) round((float) $plan->prep_usd * 100));
        }
        $all = (array) config('assist_prep.budget_cents', []);

        return (int) ($all[$plan->key] ?? $all['default'] ?? 0);
    }

    /**
     * The tier a new Get ready runs at within the month's builds (V23-15): [$tier] when its units fit what is left (a
     * Best build counts 2.5), Standard when only a Standard one does, else `403 limit_reached` (`limit: prep_builds`)
     * with the cheapest plan that has more. The super admin is not counted.
     */
    public function tierWithinBuilds(int $workspaceId, int $userId, string $tier): string
    {
        if ($this->assist->hasNoLimit($userId)) {
            return $tier;
        }
        $limit = $this->assist->counts($workspaceId, $userId)['prep_builds'];
        $left = $limit - $this->assist->prepBuildsUsed($userId, $workspaceId);
        $units = (array) config('assist.tier_units', []);
        if ((float) ($units[$tier] ?? 1.0) <= $left + 1e-9) {
            return $tier;
        }
        if ($tier === 'best' && (float) ($units['standard'] ?? 1.0) <= $left + 1e-9) {
            return 'standard';
        }

        throw new ApiError(403, 'limit_reached', 'This month\'s Get ready is used up.', [
            'limit' => 'prep_builds',
            'value' => $limit,
            'lowest_plan' => $this->lowestPlan(fn (string $plan): bool => AssistPlans::config($plan, Plan::query()->where('key', $plan)->first())['prep_builds'] > $limit),
        ]);
    }

    /** What [$userId] spent preparing this month, in US cents: every usage row with no session (preps and saved CVs). */
    public function spentCents(int $userId): float
    {
        return (float) AssistUsage::query()->where('user_id', $userId)->whereNull('assist_session_id')
            ->where('occurred_at', '>=', $this->monthStart())->sum('cost_usd') * 100;
    }

    /**
     * `402 budget_exhausted` past the month's prep budget, or when [$cents] more would cross it; since launch (2.3) also
     * while the month's AI spend is at its stop (AiPause, with `reason: "ai_paused"`), and `403 turned_off` while the AI
     * answers nothing (AiRest).
     */
    public function assertBudget(int $workspaceId, int $userId, float $cents = 0.0): void
    {
        if (AiPause::on()) {
            throw new ApiError(402, 'budget_exhausted', __(AiPause::GET_READY), ['reason' => AiPause::REASON]);
        }
        AiRest::refuse(AiRest::GET_READY);
        $budget = $this->budgetCents($workspaceId, $userId);
        $spent = $this->spentCents($userId);
        if ($budget !== PHP_INT_MAX && ($spent >= $budget || $spent + $cents > $budget)) {
            $budgets = (array) config('assist_prep.budget_cents', []);
            throw new ApiError(402, 'budget_exhausted', 'This month\'s preparing budget is used.', ['lowest_plan' => $this->lowestPlan(fn (string $plan): bool => (int) ($budgets[$plan] ?? 0) > $budget)]);
        }
    }

    /** Whether Get ready should run on Light to save the month's budget (at its Light line, 90% by default). */
    public function saving(int $workspaceId, int $userId): bool
    {
        $budget = $this->budgetCents($workspaceId, $userId);

        return $budget !== PHP_INT_MAX && $this->spentCents($userId) >= $budget * AssistPlans::lightFrom(AssistPlans::LIGHT_PREP);
    }

    /**
     * The voice notes [$userId] added this month, in every prep (assist_prep_voice_counts): counted when one is
     * reserved, never lowered by a delete.
     */
    public function voiceNotesThisMonth(int $userId): int
    {
        return (int) DB::table('assist_prep_voice_counts')->where('user_id', $userId)->where('month', $this->month())->value('count');
    }

    /**
     * Takes one voice note of [$prep]'s limits before the engine is asked: one of the prep's and one of its person's
     * month, each by a conditional update (`… WHERE count < limit`), so two notes added at once can't both take the
     * last one. `403 limit_reached` when either is used up (then neither is taken). Always counted, also without
     * limits; nothing is given back (a deleted note, a failed transcription).
     */
    public function reserveVoiceNote(AssistPrep $prep): void
    {
        $unlimited = $this->assist->hasNoLimit($prep->user_id);
        $limits = $this->for($prep->workspace_id, $prep->user_id);
        $month = $this->month();
        DB::transaction(function () use ($prep, $unlimited, $limits, $month): void {
            $this->takeMonth($prep->user_id, $month, $unlimited ? null : $limits['voice_notes_month']);
            $taken = AssistPrep::query()->withoutGlobalScopes()->whereKey($prep->id)
                ->when(! $unlimited, fn ($q) => $q->where('voice_notes_added', '<', $limits['voice_notes']))
                ->toBase()->increment('voice_notes_added');
            if ($taken === 0) {
                throw $this->reached('voice_notes', $limits['voice_notes']);
            }
        });
    }

    /**
     * Takes one of [$prep]'s person's month voice notes for words spoken into a field (POST …/voice-words): before the engine is asked, by the same conditional update and with the same `403 limit_reached`
     * (`voice_notes_month`) as a voice note, but none of the prep's own `voice_notes`: nothing is added to the prep.
     * Always counted, also without limits; nothing is given back.
     */
    public function reserveVoiceWords(AssistPrep $prep): void
    {
        $limit = $this->assist->hasNoLimit($prep->user_id) ? null : $this->for($prep->workspace_id, $prep->user_id)['voice_notes_month'];
        $month = $this->month();
        DB::transaction(fn () => $this->takeMonth($prep->user_id, $month, $limit));
    }

    /** One of [$userId]'s voice notes in [$month], below [$limit] (none: no limit), or `403 limit_reached`. */
    private function takeMonth(int $userId, string $month, ?int $limit): void
    {
        DB::table('assist_prep_voice_counts')->insertOrIgnore(['user_id' => $userId, 'month' => $month, 'count' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $mine = DB::table('assist_prep_voice_counts')->where('user_id', $userId)->where('month', $month)
            ->when($limit !== null, fn ($q) => $q->where('count', '<', $limit));
        if ($mine->increment('count', 1, ['updated_at' => now()]) === 0) {
            throw $this->reached('voice_notes_month', (int) $limit);
        }
    }

    /** This month in the display time zone, as `YYYY-MM`. */
    private function month(): string
    {
        return Carbon::now($this->settings->displayTimezone())->format('Y-m');
    }

    private function monthStart(): Carbon
    {
        return Carbon::now($this->settings->displayTimezone())->startOfMonth()->utc();
    }
}
