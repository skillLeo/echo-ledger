<?php

declare(strict_types=1);

namespace App\Services\Assist;

use App\Models\AssistUsage;
use App\Models\UsageLedgerEntry;
use App\Services\Assist\Http\Pricing;
use Illuminate\Support\Str;

/**
 * What a Get ready model call cost (V23-14): one usage row with the prep (no session), kinds `prep_read`, `prep_build`
 * and `prep_update`, and the same cost in the usage ledger, so the month's totals include it. Numbers and ids only.
 */
final class PrepUsage
{
    /**
     * @param  array{model: string, tokens: array{input: int, cached: int, written: int, output: int}}  $usage
     */
    public static function record(int $workspaceId, int $userId, ?string $prepId, string $kind, string $tier, array $usage, string $outcome = 'done'): AssistUsage
    {
        $tokens = $usage['tokens'];
        $cost = Pricing::cost($usage['model'], $tokens) / 1_000_000;
        $id = 'prep-'.$kind.'-'.Str::ulid();
        $row = AssistUsage::query()->create([
            'assist_session_id' => null,
            'assist_prep_id' => $prepId,
            'workspace_id' => $workspaceId,
            'user_id' => $userId,
            'suggestion_id' => $id,
            'provider' => 'anthropic',
            'model' => mb_substr($usage['model'], 0, 128),
            'mode' => $tier,
            'kind' => $kind,
            'outcome' => $outcome,
            'input_tokens' => $tokens['input'],
            'cached_tokens' => $tokens['cached'],
            'written_tokens' => $tokens['written'],
            'output_tokens' => $tokens['output'],
            'cost_usd' => round($cost, 6),
            'occurred_at' => now(),
        ]);
        UsageLedgerEntry::query()->create([
            'workspace_id' => $workspaceId,
            'user_id' => $userId,
            'report_id' => 'assist/'.$id,
            'source' => UsageLedgerEntry::SOURCE_SERVER,
            'use_case' => 'assist_prep',
            'provider' => 'anthropic',
            'model' => mb_substr($usage['model'], 0, 64),
            'duration_ms' => 0,
            'channels' => 1,
            'billed_ms' => 0,
            'input_tokens' => $tokens['input'] + $tokens['cached'] + $tokens['written'],
            'output_tokens' => $tokens['output'],
            'unit_price_usd' => 0,
            'cost_usd' => round($cost, 6),
            'billable' => true,
            'occurred_at' => now(),
        ]);

        return $row;
    }
}
