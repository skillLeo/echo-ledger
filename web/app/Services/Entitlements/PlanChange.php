<?php

declare(strict_types=1);

namespace App\Services\Entitlements;

use App\Models\CaptureSession;
use App\Models\Plan;
use App\Models\User;
use App\Services\Retention\RetentionChoice;
use App\Services\Storage\StorageAccount;
use App\Services\Storage\StorageAlerts;
use App\Services\Workspaces\PlanLimits;
use App\Support\Formats;
use Illuminate\Validation\ValidationException;

/**
 * What changing plan would do (since 2.0.0-ap, docs/API.md "Changing plan"), so the apps can say it before the person
 * asks: whether the plan is higher or lower, when it would start, whether there is anything to pay, and for the
 * person's own storage, minutes, devices, seats, how long recordings are kept and the features, where the new plan
 * is below what they use now. Nothing is changed or deleted here, and a lower plan never deletes anything either: over
 * the new storage, new recordings wait on the device.
 */
final class PlanChange
{
    /** Days the keeping run warns before it moves anything it was not told to move (docs/API.md "Keeping recordings"). */
    public const WARN_DAYS = 3;

    public function __construct(
        private readonly Entitlements $entitlements,
        private readonly StorageAccount $storage,
        private readonly PlanLimits $limits,
        private readonly RetentionChoice $retention,
    ) {}

    /** The plan on offer with [$key] that the workspace is not on, else `422 validation_failed` (`errors.plan`). */
    public function target(int $workspaceId, string $key): Plan
    {
        $plan = Plan::query()->where('key', $key)->where('on_offer', true)->whereNull('archived_at')->first();
        if (! $plan instanceof Plan) {
            throw ValidationException::withMessages(['plan' => 'Choose one of the plans on offer.']);
        }
        if ($this->entitlements->plan($workspaceId)->is($plan)) {
            throw ValidationException::withMessages(['plan' => "You are on {$plan->name} already."]);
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
        $current = $this->entitlements->plan($workspaceId);
        $change = Entitlements::change($current, $plan);
        $lower = $change === 'lower';
        $userId = (int) $user->id;

        $used = $this->storage->usedBytes($userId);
        $total = $this->storage->totalBytes($userId, $workspaceId, $plan);
        $minutesUsed = (int) round($this->limits->minutesUsed($workspaceId));
        $minutes = $this->entitlements->limitOn($plan, $userId, 'monthly_minutes');
        $devicesUsed = $this->limits->devicesUsed($workspaceId, $userId);
        $devices = $this->entitlements->limitOn($plan, $userId, 'devices');
        $seatsUsed = $this->limits->seatsUsed($workspaceId);
        $seats = $this->entitlements->limitOn($plan, $userId, 'seats');
        $daysNow = $this->retention->effectiveDays($user, $workspaceId);
        $daysNew = $this->retention->effectiveDays($user, $workspaceId, $plan);
        $shorter = $daysNew !== null && ($daysNow === null || $daysNew < $daysNow);
        $lost = array_values(array_filter(Features::paid(), fn (string $f): bool => $this->entitlements->allows($workspaceId, $userId, $f)
            && ! $this->entitlements->allowsOn($plan, $userId, $f)));

        return [
            'plan' => [...Entitlements::planCard($plan), 'change' => $change],
            'change' => $change,
            'current' => ['key' => $current->key, 'name' => $current->name, 'expires_at' => UpgradeRequests::paidEnd($workspaceId)?->toAtomString()],
            // A plan change is the workspace's owner's or an admin's to ask for (else `403 not_allowed`).
            'allowed' => UpgradeRequests::mayChange($user, $workspaceId),
            // true: asking needs `confirm_retention` (a lower plan that keeps recordings for fewer days).
            'needs_confirm' => $lower && $shorter,
            // false: nothing to pay, the request is approved at once.
            'payment' => ! ($lower && $plan->costsNothing()),
            // A lower plan starts when the paid plan ends; null: once approved.
            'starts_at' => $lower ? UpgradeRequests::paidEnd($workspaceId)?->toAtomString() : null,
            // An approved change already waiting to start (a new request is then `409 plan_change_waiting`).
            'waiting' => Entitlements::nextPayload($workspaceId),
            'storage' => ['used_bytes' => $used, 'total_bytes' => $total, 'over' => $total !== null && $used >= $total,
                'over_bytes' => $total === null ? 0 : max(0, $used - $total)],
            'monthly_minutes' => ['used' => $minutesUsed, 'limit' => self::whole($minutes), 'over' => $minutes !== null && $minutesUsed > $minutes],
            'devices' => ['used' => $devicesUsed, 'limit' => self::whole($devices), 'over' => $devices !== null && $devicesUsed > $devices],
            'seats' => ['used' => $seatsUsed, 'limit' => self::whole($seats), 'over' => $seats !== null && $seatsUsed > $seats],
            'retention_days' => $this->keeping($user, $workspaceId, $plan, $daysNow, $daysNew, $shorter),
            'features_lost' => $lost,
        ];
    }

    /**
     * How long recordings are kept now and on [$plan] (null = never deleted). Shorter: what would move to Trash today,
     * the warning before and the person's own sentence for it (their app language); a lower plan then needs
     * `confirm_retention` (UpgradeRequests::create()).
     *
     * @return array<string, mixed>
     */
    private function keeping(User $user, int $workspaceId, Plan $plan, ?int $daysNow, ?int $daysNew, bool $shorter): array
    {
        $scope = RetentionChoice::scope($user);
        $due = $shorter ? $this->retention->previewOnPlan($user, $workspaceId, $plan) : ['recordings' => 0, 'bytes' => 0];

        return [
            'now' => $daysNow, 'new' => $daysNew, 'shorter' => $shorter, 'scope' => $scope,
            'recordings' => $due['recordings'], 'bytes' => $due['bytes'],
            'warn_days' => self::WARN_DAYS, 'trash_days' => intdiv(CaptureSession::binHours() + 23, 24),
            'message' => $shorter && $daysNew !== null ? self::keepingLine($daysNew, $scope, $due['recordings'], $due['bytes'], StorageAlerts::language($user)) : null,
        ];
    }

    /** "Recordings older than 30 days will move to Trash (we tell you 3 days before). Today that is 42 recordings, 3.1 GB." */
    public static function keepingLine(int $days, string $scope, int $count, int $bytes, string $locale): string
    {
        $first = $scope === 'all'
            ? __('Recordings older than :days days will move to Trash (we tell you 3 days before).', ['days' => $days], $locale)
            : __('The audio of recordings older than :days days will move to Trash (we tell you 3 days before).', ['days' => $days], $locale);
        $second = $count === 0
            ? __('None are that old today.', [], $locale)
            : trans_choice('Today that is :count recording, :size.|Today that is :count recordings, :size.', $count, ['count' => $count, 'size' => Formats::bytes($bytes)], $locale);

        return $first.' '.$second;
    }

    private static function whole(int|float|null $limit): ?int
    {
        return $limit === null ? null : (int) $limit;
    }
}
