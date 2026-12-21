<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One speech token a device was given for a practice (App\Services\Assist\PracticeSpeech, docs/API.md 2.0.0-aw): the
 * device's reports of use case `practice` count against it, up to [$lifetime_ms] in all and only until [$open_until]
 * (the token's lifetime plus a grace). Times and numbers only. Kept KEEP_DAYS after it closed, then pruned by
 * `model:prune`; it goes earlier with its practice, device or person.
 *
 * @property string $id
 * @property int $user_id
 * @property string $device_id
 * @property string $assist_session_id
 * @property string $provider
 * @property Carbon $minted_at
 * @property int $lifetime_ms
 * @property Carbon $open_until
 * @property int $used_ms
 */
final class PracticeSpeechGrant extends Model
{
    use HasUlids, MassPrunable;

    /** Days a closed grant is kept: a practice is over long before (4 hours at most). */
    public const KEEP_DAYS = 7;

    public $timestamps = false;

    protected $fillable = ['user_id', 'device_id', 'assist_session_id', 'provider', 'minted_at', 'lifetime_ms', 'open_until', 'used_ms'];

    /** Milliseconds of streaming this grant can still take. */
    public function left(): int
    {
        return max(0, $this->lifetime_ms - $this->used_ms);
    }

    /**
     * Grants closed more than KEEP_DAYS ago (the daily `model:prune`).
     *
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        return self::query()->where('open_until', '<', now()->subDays(self::KEEP_DAYS));
    }

    protected function casts(): array
    {
        return ['minted_at' => 'datetime', 'open_until' => 'datetime', 'lifetime_ms' => 'integer', 'used_ms' => 'integer'];
    }
}
