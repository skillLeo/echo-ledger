<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Bonus storage staff gave one person (STO-B, docs/PLAN_STORAGE.md §6): bytes on top of the plan until `expires_at`
 * (null = no end), with the reason. Every grant is in the audit log too.
 *
 * @property int $id
 * @property int $user_id
 * @property int $bytes
 * @property Carbon|null $expires_at
 * @property string $reason
 * @property int|null $granted_by
 * @property Carbon $created_at
 * @property-read User|null $grantedBy
 */
class StorageBonus extends Model
{
    protected $fillable = ['user_id', 'bytes', 'expires_at', 'reason', 'granted_by'];

    /** @return BelongsTo<User, $this> */
    public function grantedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'granted_by');
    }

    /**
     * @param  Builder<StorageBonus>  $query
     * @return Builder<StorageBonus>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()));
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['bytes' => 'integer', 'expires_at' => 'datetime'];
    }
}
