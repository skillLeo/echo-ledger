<?php

declare(strict_types=1);

namespace App\Services\Retention;

use App\Exceptions\ApiError;
use App\Models\CaptureSession;
use App\Models\Plan;
use App\Models\Recording;
use App\Models\User;
use App\Services\Entitlements\Entitlements;
use App\Services\RetentionPolicy;
use App\Services\SettingsRepository;
use App\Services\Sharing\Teammates;
use App\Support\Api\FieldErrors;
use Illuminate\Database\Eloquent\Builder;

/**
 * Settings › Storage › "Keep recordings for" and "What to delete" (STO-A, docs/PLAN_STORAGE.md §1): the person's own
 * retention, kept on the server so it is the same on the phone, the computer and the console.
 *
 * The plan sets the longest choice (max_retention_days; empty = its retention days, never more than the console's
 * retention, as before STO-A; its owner's override instead when the super admin gave one) and whether Never delete is
 * allowed. A person who never chose keeps the plan's default exactly
 * as before (RetentionPolicy's general rules). Days are 1 to 3650; 0 is Never delete.
 */
final class RetentionChoice
{
    /** The listed choices, in days; 0 = Never delete. Custom… takes any 1 to the plan's longest. */
    public const OPTIONS = [7, 14, 30, 60, 90];

    public const NEVER = 0;

    public const MAX_DAYS = 3650;

    public const SCOPES = ['audio', 'all'];

    public function __construct(
        private readonly RetentionPolicy $policy,
        private readonly SettingsRepository $settings,
        private readonly Entitlements $entitlements,
    ) {}

    /**
     * What the workspace's plan (since 2.0.0-ap, or [$instead]) allows: the longest choice (null = up to MAX_DAYS), whether Never delete is allowed,
     * and the days that apply to a person who never chose (null = never).
     *
     * @return array{max: int|null, never: bool, default: int|null}
     */
    public function limits(int $workspaceId, ?Plan $instead = null): array
    {
        $plan = $instead ?? $this->entitlements->plan($workspaceId);
        [$overridden, $override] = $this->ownerOverride($workspaceId);
        if ($overridden) {
            $max = $override;
            $never = $override === null;
        } else {
            // An empty field is today's value: the plan's retention days, never more than the console's retention.
            $max = $plan->max_retention_days ?? min($plan->retention_days ?? PHP_INT_MAX, $this->settings->retentionDays());
            $never = $plan->never_delete_allowed === true;
        }
        $default = $this->policy->daysForWorkspace($workspaceId, $instead);

        return ['max' => $max === null ? null : max(1, min(self::MAX_DAYS, (int) $max)), 'never' => $never, 'default' => $default > 0 ? $default : null];
    }

    /**
     * What applies to the person's recordings in the workspace (null = never deleted); since 2.0.0-ap with [$instead]:
     * what would apply on that plan.
     */
    public function effectiveDays(User $user, int $workspaceId, ?Plan $instead = null): ?int
    {
        $limits = $this->limits($workspaceId, $instead);

        return $this->apply($user->retention_days, $limits);
    }

    /**
     * The setting as the apps read it (GET /api/account `retention`, GET /api/settings/retention).
     *
     * @return array<string, mixed>
     */
    public function payload(User $user, int $workspaceId): array
    {
        $limits = $this->limits($workspaceId);
        $options = [];
        foreach ([...self::OPTIONS, self::NEVER] as $days) {
            $available = $this->allowed($days, $limits);
            $options[] = ['days' => $days, 'available' => $available, 'lowest_plan' => $available ? null : $this->lowestPlanFor($days)];
        }

        return [
            'days' => $user->retention_days,
            'scope' => self::scope($user),
            'effective_days' => $this->apply($user->retention_days, $limits),
            'default_days' => $limits['default'],
            'max_days' => $limits['max'],
            'never_allowed' => $limits['never'],
            'options' => $options,
            'custom' => ['min' => 1, 'max' => $limits['max'] ?? self::MAX_DAYS],
            'trash_days' => intdiv(CaptureSession::binHours() + 23, 24),
            'trash_hours' => CaptureSession::binHours(),
        ];
    }

    /** "audio" (the default) or "all". */
    public static function scope(User $user): string
    {
        return $user->retention_scope === 'all' ? 'all' : 'audio';
    }

    /**
     * Saves the person's choice: `days` (null = back to the plan's default) and/or `scope`. `422 validation_failed` for
     * anything else; `403 feature_not_in_plan` (feature `retention`, with `lowest_plan`) for more than the plan allows.
     *
     * @param  array<string, mixed>  $input
     */
    public function set(User $user, int $workspaceId, array $input): void
    {
        $problems = [];
        $days = $input['days'] ?? null;
        if (array_key_exists('days', $input) && $days !== null && ! (is_int($days) && $days >= 0 && $days <= self::MAX_DAYS)) {
            $problems['days'] = [['invalid', 'Choose from 1 to 3650 days, or Never delete.']];
        }
        $scope = $input['scope'] ?? null;
        if (array_key_exists('scope', $input) && ! in_array($scope, self::SCOPES, true)) {
            $problems['scope'] = [['invalid', 'Choose Audio only or Everything.']];
        }
        if (! array_key_exists('days', $input) && ! array_key_exists('scope', $input)) {
            $problems['days'] = [['required', 'Choose how long to keep recordings.']];
        }
        if ($problems !== []) {
            throw FieldErrors::fail($problems);
        }
        if (is_int($days) && ! $this->allowed($days, $this->limits($workspaceId))) {
            throw new ApiError(403, 'feature_not_in_plan', 'Your plan does not keep recordings that long.', [
                'feature' => 'retention',
                'lowest_plan' => $this->lowestPlanFor($days),
            ]);
        }
        $changes = [];
        if (array_key_exists('days', $input)) {
            $changes['retention_days'] = $days;
        }
        if (array_key_exists('scope', $input)) {
            $changes['retention_scope'] = $scope;
        }
        $oldDays = $user->retention_days === null ? null : (int) $user->retention_days;
        $oldScope = self::scope($user);
        $before = $this->previewIds($user, $oldDays, $oldScope);
        $user->forceFill($changes)->save();
        // The person saw what a shorter period (or Everything) moves and confirmed it: that was their warning, so it goes
        // at the next run. What the old choice already moved stays as it was. What the new choice no longer moves loses
        // its warning (a confirm included): a shorter limit later warns again first.
        $now = $this->previewIds($user, $user->retention_days === null ? null : (int) $user->retention_days, self::scope($user));
        $this->policy->forgetWarnings(array_values(array_diff($before, $now)));
        if (self::longer($oldDays, $user->retention_days === null ? null : (int) $user->retention_days) || ($oldScope === 'all' && self::scope($user) === 'audio')) {
            // Longer (or less to lose): what was warned and is not past the new date waits for a new warning.
            $this->policy->forgetWarningsOfPerson((int) $user->id, $now);
        }
        $this->policy->confirmed(array_values(array_diff($now, $before)));
    }

    /** Whether [$new] keeps recordings longer than [$old] (null = the plan's default, NEVER = never deleted). */
    private static function longer(?int $old, ?int $new): bool
    {
        if ($old === $new || $old === self::NEVER) {
            return false;
        }

        return $new === self::NEVER || $old === null || $new === null || $new > $old;
    }

    /**
     * What the person's recordings would lose at the next run with [$days] and [$scope]: how many and their audio's
     * bytes. Only their own recordings, with the same exceptions as the run (RetentionPolicy::leaveOut), and never one
     * they sent to a teammate.
     *
     * @return array{days: int, scope: string, recordings: int, bytes: int, trash_days: int}
     */
    public function preview(User $user, ?int $days, string $scope): array
    {
        $count = 0;
        $bytes = 0;
        foreach ($this->previewQueries($user, $days, $scope) as $query) {
            $ids = (clone $query)->select('capture_sessions.id');
            $count += $query->count();
            $bytes += (int) Recording::query()->whereIn('capture_session_id', $ids)->whereNotNull('stored_path')->sum('stored_size_bytes');
        }

        return ['days' => $days ?? 0, 'scope' => $scope, 'recordings' => $count, 'bytes' => $bytes, 'trash_days' => intdiv(CaptureSession::binHours() + 23, 24)];
    }

    /**
     * Since 2.0.0-ap: what the person's own choice would move to Trash in [$workspaceId] on [$plan] (a plan change's
     * preview): their recordings there past the days that would apply, with the run's own exceptions.
     *
     * @return array{recordings: int, bytes: int}
     */
    public function previewOnPlan(User $user, int $workspaceId, Plan $plan): array
    {
        $count = 0;
        $bytes = 0;
        foreach ($this->previewQueries($user, $user->retention_days, self::scope($user), $workspaceId, $plan) as $query) {
            $ids = (clone $query)->select('capture_sessions.id');
            $count += $query->count();
            $bytes += (int) Recording::query()->whereIn('capture_session_id', $ids)->whereNotNull('stored_path')->sum('stored_size_bytes');
        }

        return ['recordings' => $count, 'bytes' => $bytes];
    }

    /** @return list<string> the recordings preview() counts */
    private function previewIds(User $user, ?int $days, string $scope): array
    {
        $ids = [];
        foreach ($this->previewQueries($user, $days, $scope) as $query) {
            array_push($ids, ...$query->pluck('capture_sessions.id')->map(fn ($id): string => (string) $id)->all());
        }

        return $ids;
    }

    /**
     * One query per workspace the person has recordings in: theirs past [$days] (held to the plan), with the run's own
     * exceptions (RetentionPolicy::leaveOut), never one they sent to a teammate (those keep the longer period). Since
     * 2.0.0-ap only [$only], held to [$instead], when given.
     *
     * @return list<Builder<CaptureSession>>
     */
    private function previewQueries(User $user, ?int $days, string $scope, ?int $only = null, ?Plan $instead = null): array
    {
        $queries = [];
        $workspaces = CaptureSession::query()->withoutGlobalScopes()->where('user_id', $user->id)->whereNull('deleted_at')
            ->when($only !== null, fn (Builder $q) => $q->where('workspace_id', $only))->distinct()->pluck('workspace_id');
        $shared = $workspaces->isEmpty() ? [] : app(Teammates::class)->sentSessionIdsOf((int) $user->id);
        foreach ($workspaces as $workspaceId) {
            $effective = $this->apply($days, $this->limits((int) $workspaceId, $instead));
            if ($effective === null) {
                continue;
            }
            $cutoff = now()->subDays($effective);
            // Since 2.0.0-ap, on another plan as the keeping run will treat it there (RetentionPolicy::dueBy()): unless
            // the person chose fewer days themselves, recordings made before the plan's rules began (`retention_from`)
            // keep the console's days at least.
            $from = $instead?->retention_from;
            $held = $days === null || $days === self::NEVER || $days > $effective;
            $older = $instead !== null && $from !== null && $held ? now()->subDays(max($effective, $this->settings->retentionDays())) : null;
            $queries[] = $this->policy->leaveOut(CaptureSession::query()->withoutGlobalScopes()->whereNull('capture_sessions.deleted_at')
                ->where('user_id', $user->id)->where('workspace_id', $workspaceId)
                ->when($older === null, fn (Builder $q) => $q->where('created_at', '<', $cutoff))
                ->when($older !== null, fn (Builder $q) => $q->where(fn (Builder $w) => $w
                    ->where(fn (Builder $since) => $since->where('created_at', '>=', $from)->where('created_at', '<', $cutoff))
                    ->orWhere(fn (Builder $before) => $before->where('created_at', '<', $from)->where('created_at', '<', $older))))
                ->when($shared !== [], fn (Builder $q) => $q->whereNotIn('capture_sessions.id', $shared)), $scope === 'all' ? [(int) $user->id] : []);
        }

        return $queries;
    }

    /**
     * @param  array{max: int|null, never: bool, default: int|null}  $limits
     */
    private function apply(?int $choice, array $limits): ?int
    {
        if ($choice === null) {
            return $limits['default'];
        }
        if ($choice === self::NEVER) {
            return $limits['never'] ? null : ($limits['max'] ?? $limits['default']);
        }

        return $limits['max'] !== null ? min($choice, $limits['max']) : $choice;
    }

    /** @param array{max: int|null, never: bool, default: int|null} $limits */
    private function allowed(int $days, array $limits): bool
    {
        return $days === self::NEVER ? $limits['never'] : ($limits['max'] === null || $days <= $limits['max']);
    }

    /** The cheapest plan on offer that allows [$days] (0 = Never delete); null when none does. */
    private function lowestPlanFor(int $days): ?string
    {
        foreach ($this->entitlements->offered() as $plan) {
            /** @var Plan $plan */
            $max = $plan->max_retention_days ?? min($plan->retention_days ?? PHP_INT_MAX, $this->settings->retentionDays());
            $ok = $days === self::NEVER ? $plan->never_delete_allowed === true : $max >= $days;
            if ($ok) {
                return $plan->key;
            }
        }

        return null;
    }

    /**
     * The super admin's retention for the workspace's owner, when there is one (Entitlements' rule: retention belongs
     * to the workspace).
     *
     * @return array{0: bool, 1: int|null}
     */
    private function ownerOverride(int $workspaceId): array
    {
        $owner = Entitlements::ownerOf($workspaceId);
        $limits = $this->entitlements->overrides($owner)['limits'];

        return array_key_exists('retention_days', $limits) ? [true, $limits['retention_days'] === null ? null : (int) $limits['retention_days']] : [false, null];
    }
}
