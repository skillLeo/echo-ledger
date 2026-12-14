<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Storage a person bought (STO-D, docs/PLAN_STORAGE.md §5): `bytes` on top of the plan from `starts_at` until `ends_at`.
 * It counts while `ends_at` is in the future (App\Services\Storage\StorageAccount::addonBytes). When it ends, by its date
 * or a refund, `ended_reason` says why (`expired`, `refunded`, `ended`); nothing the person stored is deleted for it.
 * A renewal is a new row starting at the end of the one before (no gap, no overlap).
 *
 * @property int $id
 * @property int $user_id
 * @property int|null $storage_addon_id
 * @property string|null $upgrade_request_id
 * @property int $bytes
 * @property string $period month | year
 * @property Carbon $starts_at
 * @property Carbon|null $ends_at
 * @property string|null $ended_reason
 * @property int|null $ended_by
 * @property Carbon|null $ending_notice_at
 * @property Carbon|null $ended_notice_at
 * @property Carbon $created_at
 * @property-read StorageAddon|null $pack
 * @property-read User $user
 */
class UserAddon extends Model
{
    public const REASONS = ['expired', 'refunded', 'ended'];

    protected $fillable = ['user_id', 'storage_addon_id', 'upgrade_request_id', 'bytes', 'period', 'starts_at', 'ends_at', 'ended_reason', 'ended_by', 'ending_notice_at', 'ended_notice_at'];

    /**
     * Counting now: started, and not ended.
     *
     * @param  Builder<UserAddon>  $query
     * @return Builder<UserAddon>
     */
    public function scopeRunning(Builder $query): Builder
    {
        return $query->where('starts_at', '<=', now())->where(fn (Builder $q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()));
    }

    public function isRunning(): bool
    {
        return $this->starts_at->lessThanOrEqualTo(now()) && ($this->ends_at === null || $this->ends_at->isFuture());
    }

    /** @return BelongsTo<StorageAddon, $this> */
    public function pack(): BelongsTo
    {
        return $this->belongsTo(StorageAddon::class, 'storage_addon_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['bytes' => 'integer', 'starts_at' => 'datetime', 'ends_at' => 'datetime', 'ending_notice_at' => 'datetime', 'ended_notice_at' => 'datetime'];
    }
}
