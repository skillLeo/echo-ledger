<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One streaming speech grant a device was given (App\Services\Usage\SttGrants, since launch, 2.3): a speech token for
 * live captions, dictation or a practice, or a Live Translate key. Its full length is [$length_seconds] on each of its
 * [$channels] (a speech token's longest session, a Live Translate key's lifetime); a usage report counts against it
 * until [$open_until]. Reported when a report came under it, charged at its full length when none came by then. Times and numbers only. Kept KEEP_DAYS, then pruned by `model:prune`; it
 * goes earlier with its device, person or workspace.
 *
 * @property string $id
 * @property int $user_id
 * @property int $workspace_id
 * @property string|null $device_id null once the device was removed (its grants are still charged)
 * @property string $kind captions | dictation | practice | translate
 * @property string $use_case the usage ledger's use case a charge is written as
 * @property string $provider
 * @property int $channels
 * @property int $length_seconds
 * @property bool $reports_all since 2.0.0-bx: its app reports every grant (0 ms for one it never used), so it may be charged
 * @property Carbon $minted_at
 * @property Carbon $open_until
 * @property Carbon|null $reported_at
 * @property int $reported_ms
 * @property Carbon|null $charged_at
 * @property int $charged_ms
 */
final class SttGrant extends Model
{
    use HasUlids, MassPrunable;

    /** Days a grant is kept: longer than a month, so a month's charges can be looked into. */
    public const KEEP_DAYS = 40;

    public $timestamps = false;

    protected $fillable = ['user_id', 'workspace_id', 'device_id', 'kind', 'use_case', 'provider', 'channels', 'length_seconds', 'reports_all', 'minted_at', 'open_until',
        'reported_at', 'reported_ms', 'charged_at', 'charged_ms'];

    /** Whether a report may still close it: neither reported nor charged. */
    public function unsettled(): bool
    {
        return $this->reported_at === null && $this->charged_at === null;
    }

    /**
     * Grants minted more than KEEP_DAYS ago (the daily `model:prune`).
     *
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        return self::query()->where('minted_at', '<', now()->subDays(self::KEEP_DAYS));
    }

    protected function casts(): array
    {
        return [
            'minted_at' => 'datetime', 'open_until' => 'datetime', 'reported_at' => 'datetime', 'charged_at' => 'datetime',
            'channels' => 'integer', 'length_seconds' => 'integer', 'reported_ms' => 'integer', 'charged_ms' => 'integer', 'reports_all' => 'boolean',
        ];
    }
}
