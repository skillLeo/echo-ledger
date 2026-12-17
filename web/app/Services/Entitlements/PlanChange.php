<?php

declare(strict_types=1);

namespace App\Services\Entitlements;

use App\Models\CaptureSession;
use App\Models\Plan;
use App\Models\User;
use App\Services\Retention\RetentionChoice;
use App\Services\RetentionPolicy;
use App\Services\SettingsRepository;
use App\Services\Storage\StorageAccount;
use App\Services\Storage\StorageAlerts;
use App\Services\Usage\UsagePeriod;
use App\Services\Workspaces\PlanLimits;
use App\Support\Formats;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * What changing plan would do (since 2.0.0-ap, docs/API.md "Changing plan"), so the apps can say it before the person
 * asks: whether the plan is higher or lower, when it would start, whether there is anything to pay, and for the
 * person's own storage (on the day the plan starts), the workspace's minutes and seats, the person's devices, how long
 * the workspace's recordings are kept and the features, where the new plan is below what they use now. Nothing is changed or deleted here, and a lower plan never deletes anything either: over
 * the new storage, new recordings wait on the device.
 */
final class PlanChange
{
    public function __construct(
        private readonly Entitlements $entitlements,
        private readonly StorageAccount $storage,
        private readonly PlanLimits $limits,
        private readonly RetentionChoice $retention,
        private readonly SettingsRepository $settings,
    ) {}

    /**
     * The plan on offer with [$key] that the workspace may move to, else `422 validation_failed` (`errors.plan`): not
     * the one it is on, nor one at the same place and price (Plan::changeBetween()).
     */
    public function target(int $workspaceId, string $key): Plan
    {
        $plan = Plan::query()->where('key', $key)->where('on_offer', true)->whereNull('archived_at')->first();
        if (! $plan instanceof Plan) {
            throw ValidationException::withMessages(['plan' => 'Choose one of the plans on offer.']);
        }
        $current = $this->entitlements->paidPlan($workspaceId);
        if (Plan::changeBetween($current, $plan) === Plan::SAME) {
            throw ValidationException::withMessages(['plan' => $current->is($plan) ? "You are on {$plan->name} already." : 'Choose one of the plans on offer.']);
        }

        return $plan;
    }

    /**
     * `GET /api/v1/plan-change?plan=`: the preview for [$user] in [$workspaceId].
     *
     * @return array<string, mixed>
     */
    public function preview(User $user, int $workspaceId, Plan $plan): array
    {
        $current = $this->entitlements->paidPlan($workspaceId);
        $change = Plan::changeBetween($current, $plan);
        $lower = $change === Plan::LOWER;
        $userId = (int) $user->id;
        // What the new plan gives is counted on the day it starts (a lower plan when the paid one ends), else now.
        $startsAt = $lower ? UpgradeRequests::paidEnd($workspaceId) : null;

        $used = $this->storage->usedBytes($userId);
        $total = $this->storage->totalBytes($userId, $workspaceId, $plan, $startsAt);
        $minutesUsed = (int) round($this->limits->minutesUsed($workspaceId));
        $minutes = $this->entitlements->limitOn($plan, $userId, 'monthly_minutes');
        // This month's minutes matter only when the plan starts within this month.
        $thisMonth = $startsAt === null || $startsAt->lt(UsagePeriod::current($this->settings)['end']);
        $devicesUsed = $this->limits->devicesUsed($workspaceId, $userId);
        $devices = $this->entitlements->limitOn($plan, $userId, 'devices');
        $seatsUsed = $this->limits->seatsUsed($workspaceId);
        $seats = $this->entitlements->limitOn($plan, $userId, 'seats');
        $allowed = UpgradeRequests::mayChange($user, $workspaceId);
        // Only the owner or an admin sees the workspace's figures; anyone else only their own.
        $keeping = $this->keeping($user, $workspaceId, $plan, $allowed);
        $lost = array_values(array_filter(Features::paid(), fn (string $f): bool => $this->entitlements->allows($workspaceId, $userId, $f)
            && ! $this->entitlements->allowsOn($plan, $userId, $f)));

        return [
            'plan' => [...Entitlements::planCard($plan, StorageAlerts::language($user)), 'change' => $change],
            'change' => $change,
            'current' => ['key' => $current->key, 'name' => $current->name, 'expires_at' => UpgradeRequests::paidEnd($workspaceId)?->toAtomString()],
            // A plan change is the workspace's owner's or an admin's to ask for (else `403 not_allowed`).
            'allowed' => $allowed,
            // true: asking needs `confirm_retention` (any change that keeps the workspace's recordings for fewer days).
            'needs_confirm' => $keeping['shorter'],
            // false: nothing to pay, the request is approved at once.
            'payment' => ! UpgradeRequests::approvedAtOnce($current, $plan),
            // A lower plan starts when the paid plan ends; null: once approved.
            'starts_at' => $startsAt?->toAtomString(),
            // An approved change already waiting to start (a new request is then `409 plan_change_waiting`).
            'waiting' => Entitlements::nextPayload($workspaceId),
            'storage' => ['used_bytes' => $used, 'total_bytes' => $total, 'over' => $total !== null && $used >= $total,
                'over_bytes' => $total === null ? 0 : max(0, $used - $total),
                // The new plan takes no storage add-ons: the ones running keep counting until they end, none can be
                // bought or renewed.
                'addons_lost' => ! $plan->addons_allowed && $this->storage->hasAddonsFrom($userId, $startsAt)],
            'monthly_minutes' => ['used' => $minutesUsed, 'limit' => self::whole($minutes), 'over' => $minutes !== null && $thisMonth && $minutesUsed > $minutes],
            'devices' => ['used' => $devicesUsed, 'limit' => self::whole($devices), 'over' => $devices !== null && $devicesUsed > $devices],
            'seats' => ['used' => $seatsUsed, 'limit' => self::whole($seats), 'over' => $seats !== null && $seatsUsed > $seats],
            'retention_days' => $keeping,
            'features_lost' => $lost,
        ];
    }

    /**
     * How long recordings are kept in the workspace now and on [$plan] (null = never deleted), for every person with
     * recordings there (each with their own choice, within the plan's limits). Shorter for anyone: what would move to
     * Trash today, summed over them, the warning before and a sentence in [$user]'s app language; asking then needs
     * `confirm_retention` (UpgradeRequests::create()). `now` and `new` are [$user]'s own, or when the keeping gets
     * shorter, those of the shortest new period. Without [$everyone] (someone who may not change the plan) only
     * [$user]'s own recordings count: other people's figures are not theirs to see.
     *
     * @return array{now: int|null, new: int|null, shorter: bool, scope: string, recordings: int, bytes: int, warn_days: int, trash_days: int, message: string|null}
     */
    public function keeping(User $user, int $workspaceId, Plan $plan, bool $everyone = true): array
    {
        $now = $this->retention->effectiveDays($user, $workspaceId);
        $new = $this->retention->effectiveDays($user, $workspaceId, $plan);
        $scope = null;
        $shorter = false;
        $recordings = 0;
        $bytes = 0;
        foreach ($everyone ? $this->people($user, $workspaceId) : [$user] as $person) {
            $theirNow = $this->retention->effectiveDays($person, $workspaceId);
            $theirNew = $this->retention->effectiveDays($person, $workspaceId, $plan);
            if ($theirNew === null || ($theirNow !== null && $theirNew >= $theirNow)) {
                continue;
            }
            $due = $this->retention->previewOnPlan($person, $workspaceId, $plan);
            $recordings += $due['recordings'];
            $bytes += $due['bytes'];
            if (! $shorter || $theirNew < (int) $new) {
                [$now, $new] = [$theirNow, $theirNew];
            }
            // "Recordings" when anyone's whole recordings move, else "the audio of recordings".
            $scope = $scope === 'all' || RetentionChoice::scope($person) === 'all' ? 'all' : 'audio';
            $shorter = true;
        }
        $scope ??= RetentionChoice::scope($user);

        return [
            'now' => $now, 'new' => $new, 'shorter' => $shorter, 'scope' => $scope,
            'recordings' => $recordings, 'bytes' => $bytes,
            'warn_days' => RetentionPolicy::WARN_DAYS, 'trash_days' => intdiv(CaptureSession::binHours() + 23, 24),
            'message' => $shorter && $new !== null ? self::keepingLine($new, $scope, $recordings, $bytes, StorageAlerts::language($user)) : null,
        ];
    }

    /**
     * The workspace's people whose recordings the keeping run treats there: its members and anyone with recordings
     * in it (someone who left keeps theirs), [$user] first.
     *
     * @return list<User>
     */
    private function people(User $user, int $workspaceId): array
    {
        $ids = DB::table('workspace_user')->where('workspace_id', $workspaceId)->pluck('user_id')
            ->merge(CaptureSession::query()->withoutGlobalScopes()->where('workspace_id', $workspaceId)->whereNull('deleted_at')->distinct()->pluck('user_id'))
            ->map(fn ($id): int => (int) $id)->reject(fn (int $id): bool => $id === (int) $user->id)->unique()->values()->all();

        return [$user, ...User::query()->whereIn('id', $ids)->orderBy('id')->get()->all()];
    }

    /** "Recordings older than 30 days will move to Trash (we tell you 3 days before). Today that is 42 recordings, 3.1 GB." */
    public static function keepingLine(int $days, string $scope, int $count, int $bytes, string $locale): string
    {
        $warn = RetentionPolicy::WARN_DAYS;
        $first = $scope === 'all'
            ? __('Recordings older than :days days will move to Trash (we tell you :warn days before).', ['days' => $days, 'warn' => $warn], $locale)
            : __('The audio of recordings older than :days days will move to Trash (we tell you :warn days before).', ['days' => $days, 'warn' => $warn], $locale);
        $second = $count === 0
            ? __('None are that old today.', [], $locale)
            : trans_choice('Today that is :count recording, :size.|Today that is :count recordings, :size.', $count, ['count' => $count, 'size' => Formats::size($bytes)], $locale);

        return $first.' '.$second;
    }

    private static function whole(int|float|null $limit): ?int
    {
        return $limit === null ? null : (int) $limit;
    }
}
