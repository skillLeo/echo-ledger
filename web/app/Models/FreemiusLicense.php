<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A Freemius license paid by card (App\Services\CardPayments\CardPaymentEvents), as its signed webhooks last described
 * it: the account and workspace it was matched to, our plan for its Freemius plan, until when, and whether its renewal
 * was cancelled. `last_event_at` is the time of the newest event applied, so an older one arriving late is ignored;
 * `ended_at` the time it expired or was deleted (only a newer event granting it again brings it back).
 *
 * @property int $id
 * @property string $fs_license_id
 * @property int|null $user_id null: told of before it was matched (an end or a payment only)
 * @property int|null $workspace_id
 * @property string|null $upgrade_request_id the plan request it paid for
 * @property string|null $plan_key our plan for the license's Freemius plan
 * @property string|null $applied_plan_key the plan the workspace was on when this license last changed it (null: it never did)
 * @property string|null $fs_plan_id
 * @property string|null $fs_user_id
 * @property Carbon|null $expiration null: it does not expire
 * @property bool $is_cancelled
 * @property Carbon|null $last_event_at
 * @property Carbon|null $ended_at
 * @property bool $sandbox a test license (Freemius's sandbox): applied only while test mode is on
 * @property string|null $last_payment_id
 * @property float|null $last_payment_gross the last payment's amount, to tell a full refund from a partial one
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read User|null $user
 * @property-read Workspace|null $workspace
 * @property-read UpgradeRequest|null $upgradeRequest
 */
class FreemiusLicense extends Model
{
    protected $fillable = ['fs_license_id', 'user_id', 'workspace_id', 'upgrade_request_id', 'plan_key', 'applied_plan_key', 'fs_plan_id', 'fs_user_id', 'expiration', 'is_cancelled', 'last_event_at', 'ended_at', 'sandbox', 'last_payment_id', 'last_payment_gross'];

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Workspace, $this> */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /** @return BelongsTo<UpgradeRequest, $this> */
    public function upgradeRequest(): BelongsTo
    {
        return $this->belongsTo(UpgradeRequest::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['expiration' => 'datetime', 'is_cancelled' => 'boolean', 'last_event_at' => 'datetime', 'ended_at' => 'datetime', 'sandbox' => 'boolean', 'last_payment_gross' => 'float'];
    }
}
