<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * What one Live Assist suggestion cost, as the relay reported it (numbers and ids only). The usage ledger gets the
 * same cost as one row, so the month's totals include it.
 *
 * @property int $id
 * @property string|null $assist_session_id null for a prep's usage (Get ready, reading its files)
 * @property string|null $assist_prep_id
 * @property int $workspace_id
 * @property int $user_id
 * @property string $suggestion_id
 * @property string $provider
 * @property string $model
 * @property string $mode
 * @property string|null $plan the sold plan's key the call ran on (its session's)
 * @property string $kind
 * @property string|null $outcome
 * @property string $deeper_units since V23-15: the Go deeper units the answer took (1 Standard, 2.5 Best; 0 otherwise)
 * @property bool $grace since V23-15: answered in the grace after the month's live minutes ran out
 * @property string|null $route since V23-15: the relay's route (answer, go_deeper, screen…)
 * @property array<string, mixed>|null $latency the relay's latency stages in ms (AssistStats::STAGES)
 * @property string $cost_usd
 * @property Carbon $occurred_at
 */
final class AssistUsage extends Model
{
    protected $table = 'assist_usage';

    protected $fillable = [
        'assist_session_id', 'assist_prep_id', 'workspace_id', 'user_id', 'suggestion_id', 'provider', 'model', 'mode', 'plan', 'kind', 'trigger', 'outcome',
        'fallback', 'input_tokens', 'cached_tokens', 'written_tokens', 'output_tokens', 'cost_usd', 'estimated', 'latency', 'occurred_at',
        'deeper_units', 'grace', 'route',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'fallback' => 'boolean', 'estimated' => 'boolean', 'grace' => 'boolean', 'deeper_units' => 'decimal:1', 'latency' => 'array', 'occurred_at' => 'datetime', 'cost_usd' => 'decimal:6',
            'input_tokens' => 'integer', 'cached_tokens' => 'integer', 'written_tokens' => 'integer', 'output_tokens' => 'integer',
        ];
    }
}
