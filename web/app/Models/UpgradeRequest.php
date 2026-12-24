<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A person's request for a plan (since v1.6, P1.4, docs/API.md "Upgrade requests"): pending until the super admin
 * approves it (the plan, until a date or not) or declines it with a reply. Since STO-D also a request for a storage
 * add-on (`kind` storage), paid and decided the same way (App\Services\Storage\StorageAddons).
 *
 * @property string $id
 * @property int $user_id
 * @property int $workspace_id
 * @property string $plan
 * @property string|null $message
 * @property string|null $promo_code since v1.6.2
 * @property int|null $percent the promo code's discount (since PR-H06 the student offer's, when `offer` says so)
 * @property string|null $offer since PR-H06: `student` when the price is the student offer's (no promo code), else null
 * @property string|null $amount_due the price after the discount, as shown
 * @property string $status
 * @property string|null $reply
 * @property string|null $approved_plan
 * @property Carbon|null $approved_until
 * @property int|null $decided_by
 * @property Carbon|null $decided_at
 * @property Carbon $created_at
 * @property string|null $reference_code since v1.7: "EL-" and 6 characters, for the bank transfer's note
 * @property int|null $amount_due_pkr whole rupees to pay, after the promo code
 * @property string|null $payment_reference the bank's transaction ID the customer gave (upper case, no spaces)
 * @property string|null $payer_name the name the money came from
 * @property Carbon|null $paid_at when the customer last said they paid (a receipt or a transaction ID sent)
 * @property Carbon|null $proof_requested_at when staff last asked for a new receipt
 * @property string|null $proof_request_note
 * @property Carbon|null $cancelled_at the customer cancelled it (status declined)
 * @property string $kind since STO-D: `plan`, or `storage` for a storage add-on (then `plan` is the plan they were on)
 * @property int|null $storage_addon_id the pack of a storage request
 * @property int|null $addon_bytes the pack's size when it was asked for
 * @property string|null $addon_period `month` or `year`, of a storage request
 * @property string|null $currency the currency of the amount when asked for (since STO-D; null before: PKR)
 * @property string|null $direction since 2.0.0-ap: `higher` or `lower` than the plan the workspace was on when asked
 * @property Carbon|null $starts_at since 2.0.0-ap: when the approved plan starts (a lower plan: when the paid one ends)
 * @property Carbon|null $started_at since 2.0.0-ap: when it was switched on
 * @property string|null $card_plan_id card payments: the Freemius plan the person started paying for by card
 * @property Carbon|null $card_started_at card payments: when they last went to Freemius's checkout for it
 * @property bool $card_sandbox card payments: a checkout for it was opened in test mode (its payments count only then)
 * @property-read StorageAddon|null $storageAddon
 * @property-read User $user
 * @property-read Workspace $workspace
 * @property-read Collection<int, UpgradeRequestProof> $proofs
 */
class UpgradeRequest extends Model
{
    use HasUlids;

    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const DECLINED = 'declined';

    /** Since STO-D: what is asked for. */
    public const KIND_PLAN = 'plan';

    public const KIND_STORAGE = 'storage';

    /** Since 2.0.0-ap: a plan request for a plan ranked above the one the workspace was on (or beside it). */
    public const HIGHER = 'higher';

    /** Since 2.0.0-ap: a plan request for a plan ranked below the one the workspace was on. */
    public const LOWER = 'lower';

    /** Since v1.7, `payment.stage` (computed, never stored; docs/API.md "Payment receipts"). */
    public const STAGE_APPROVED = 'approved';

    public const STAGE_CANCELLED = 'cancelled';

    public const STAGE_DECLINED = 'declined';

    public const STAGE_NEEDS_RECEIPT = 'needs_receipt';

    public const STAGE_IN_REVIEW = 'in_review';

    public const STAGE_AWAITING_PAYMENT = 'awaiting_payment';

    /** The reference code's characters: easy to read aloud, no 0, 1, I, L, O or U. */
    public const REFERENCE_ALPHABET = '23456789ABCDEFGHJKMNPQRSTVWXYZ';

    public const REFERENCE_PATTERN = '/^EL-[2-9A-HJKMNP-TV-Z]{6}$/';

    protected $fillable = ['user_id', 'workspace_id', 'plan', 'message', 'promo_code', 'percent', 'amount_due', 'status', 'reply', 'approved_plan', 'approved_until', 'decided_by', 'decided_at',
        'reference_code', 'amount_due_pkr', 'payment_reference', 'payer_name', 'paid_at', 'proof_requested_at', 'proof_request_note', 'cancelled_at',
        'kind', 'storage_addon_id', 'addon_bytes', 'addon_period', 'currency', 'direction', 'starts_at', 'started_at', 'offer'];

    /** @var array<string, mixed> */
    protected $attributes = ['kind' => self::KIND_PLAN];

    protected static function booted(): void
    {
        // Every request has its reference from the start, whichever path makes it.
        static::creating(function (self $request): void {
            if (blank($request->reference_code)) {
                $request->reference_code = self::newReferenceCode();
            }
        });
    }

    /** A reference code no request has yet: "EL-" and 6 characters of REFERENCE_ALPHABET. */
    public static function newReferenceCode(): string
    {
        do {
            $code = 'EL-';
            for ($i = 0; $i < 6; $i++) {
                $code .= self::REFERENCE_ALPHABET[random_int(0, strlen(self::REFERENCE_ALPHABET) - 1)];
            }
        } while (self::query()->where('reference_code', $code)->exists());

        return $code;
    }

    /**
     * Where the request is (since v1.7), first match wins: approved, cancelled, declined, needs_receipt (staff asked
     * for a new receipt after the last one was sent), in_review (a receipt or transaction ID was sent),
     * awaiting_payment.
     */
    public function stage(): string
    {
        return match (true) {
            $this->status === self::APPROVED => self::STAGE_APPROVED,
            $this->cancelled_at !== null => self::STAGE_CANCELLED,
            $this->status === self::DECLINED => self::STAGE_DECLINED,
            $this->proof_requested_at !== null && ($this->paid_at === null || $this->proof_requested_at->greaterThan($this->paid_at)) => self::STAGE_NEEDS_RECEIPT,
            $this->paid_at !== null => self::STAGE_IN_REVIEW,
            default => self::STAGE_AWAITING_PAYMENT,
        };
    }

    /** Approved, declined or cancelled: nothing more can be sent, removed or decided. */
    public function isDecided(): bool
    {
        return $this->status !== self::PENDING || $this->cancelled_at !== null;
    }

    /** Since STO-D: a request for a storage add-on, not a plan. */
    public function isStorage(): bool
    {
        return $this->kind === self::KIND_STORAGE;
    }

    /**
     * Requests for a plan only (every request before STO-D).
     *
     * @param  Builder<UpgradeRequest>  $query
     * @return Builder<UpgradeRequest>
     */
    public function scopeForPlans(Builder $query): Builder
    {
        return $query->where('kind', self::KIND_PLAN);
    }

    /**
     * Requests for storage add-ons only.
     *
     * @param  Builder<UpgradeRequest>  $query
     * @return Builder<UpgradeRequest>
     */
    public function scopeForStorage(Builder $query): Builder
    {
        return $query->where('kind', self::KIND_STORAGE);
    }

    /**
     * Since 2.0.0-ap: approved plan requests waiting for the plan before them to end (a lower plan paid for ahead).
     *
     * @param  Builder<UpgradeRequest>  $query
     * @return Builder<UpgradeRequest>
     */
    public function scopeWaitingToStart(Builder $query): Builder
    {
        return $query->where('kind', self::KIND_PLAN)->where('status', self::APPROVED)->whereNotNull('starts_at')->whereNull('started_at');
    }

    /** A storage request's size: as asked for, else the pack's now; 0 for a plan. */
    public function addonBytes(): int
    {
        return (int) ($this->addon_bytes ?? $this->storageAddon->bytes ?? 0);
    }

    /** @return BelongsTo<StorageAddon, $this> */
    public function storageAddon(): BelongsTo
    {
        return $this->belongsTo(StorageAddon::class);
    }

    /** @return HasMany<UpgradeRequestProof, $this> */
    public function proofs(): HasMany
    {
        return $this->hasMany(UpgradeRequestProof::class)->orderBy('created_at')->orderBy('id');
    }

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

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['approved_until' => 'datetime', 'decided_at' => 'datetime', 'percent' => 'integer', 'amount_due_pkr' => 'integer',
            'paid_at' => 'datetime', 'proof_requested_at' => 'datetime', 'cancelled_at' => 'datetime', 'addon_bytes' => 'integer',
            'starts_at' => 'datetime', 'started_at' => 'datetime', 'card_started_at' => 'datetime', 'card_sandbox' => 'boolean'];
    }
}
