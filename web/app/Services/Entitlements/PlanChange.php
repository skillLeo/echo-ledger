<?php

declare(strict_types=1);

namespace App\Services\Entitlements;

use App\Models\Plan;
use App\Models\User;
use App\Services\Retention\RetentionChoice;
use App\Services\Storage\StorageAccount;
use App\Services\Workspaces\PlanLimits;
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
        $lost = array_values(array_filter(Features::paid(), fn (string $f): bool => $this->entitlements->allows($workspaceId, $userId, $f)
            && ! $this->entitlements->allowsOn($plan, $userId, $f)));

        return [
            'plan' => [...Entitlements::planCard($plan), 'change' => $change],
            'change' => $change,
            'current' => ['key' => $current->key, 'name' => $current->name, 'expires_at' => UpgradeRequests::paidEnd($workspaceId)?->toAtomString()],
            // A lower plan is the workspace's owner's or an admin's to ask for (else `403 not_allowed`).
            'allowed' => ! $lower || UpgradeRequests::mayChange($user, $workspaceId),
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
            'retention_days' => ['now' => $daysNow, 'new' => $daysNew, 'shorter' => $daysNew !== null && ($daysNow === null || $daysNew < $daysNow)],
            'features_lost' => $lost,
        ];
    }

    private static function whole(int|float|null $limit): ?int
    {
        return $limit === null ? null : (int) $limit;
    }
}
