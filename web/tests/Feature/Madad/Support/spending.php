<?php

declare(strict_types=1);

use App\Models\CaptureSession;
use App\Models\Plan;
use App\Models\UsageLedgerEntry;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Entitlements\Entitlements;
use Illuminate\Support\Str;

/** For the tests of what Madad's AI may cost: a plan with enough of the other limits, and money that was spent already. */
function spendPlan(User $user, int $workspaceId, string $plan): void
{
    $row = Plan::query()->where('key', $plan)->firstOrFail();
    // AI notes and credits are another question, with tests of their own.
    $row->update(['ai_credits_usd' => 500, 'features' => [...(array) $row->features, 'ai_notes' => true]]);
    Workspace::query()->whereKey($workspaceId)->update(['plan_id' => $row->id, 'plan_expires_at' => null]);
    app(Entitlements::class)->forget();
}

/** [$cents] that somebody booked, of [$useCase]. */
function spendBooked(array $w, string $useCase, float $cents, ?CaptureSession $call = null, array $more = []): void
{
    UsageLedgerEntry::query()->withoutGlobalScopes()->create(['workspace_id' => $w['client']->workspace_id, 'user_id' => $w['user']->id, 'source' => 'server', 'report_id' => 'made-up/'.Str::ulid(), 'use_case' => $useCase,
        'provider' => 'claude', 'duration_ms' => 0, 'channels' => 1, 'billed_ms' => 0, 'unit_price_usd' => 0, 'cost_usd' => $cents / 100, 'billable' => true, 'occurred_at' => now(), 'capture_session_id' => $call?->id, ...$more]);
}
