<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Seconds of a Call Assistant session lost to our own failures (a provider outage or a relay restart), as the relay
 * reported them (POST /api/internal/assist/uncharged, services/assist-relay/PROTOCOL.md 9): the month's time leaves
 * them out (AssistPlans). One row per id, so a retry counts once. Numbers and ids only.
 *
 * @property string $id
 * @property string $assist_session_id
 * @property int $workspace_id
 * @property int $user_id
 * @property int $seconds
 * @property string $reason provider_outage | relay_restart
 * @property Carbon $occurred_at
 */
final class AssistUncharged extends Model
{
    /** What one session can give back, whatever the relay sends (its own `uncharged_per_session_secs`). */
    public const PER_SESSION_SECONDS = 1800;

    public const REASONS = ['provider_outage', 'relay_restart'];

    public const UPDATED_AT = null;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $table = 'assist_uncharged';

    protected $fillable = ['id', 'assist_session_id', 'workspace_id', 'user_id', 'seconds', 'reason', 'occurred_at'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['seconds' => 'integer', 'occurred_at' => 'datetime'];
    }
}
