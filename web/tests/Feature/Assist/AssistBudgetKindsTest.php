<?php

declare(strict_types=1);

use App\Models\AssistSession;
use App\Models\AssistUsage;
use App\Models\Plan;
use App\Services\Assist\AssistPlans;
use App\Services\Assist\PrepLimits;
use App\Services\Assist\PrepUsage;
use App\Services\SettingsRepository;

require_once __DIR__.'/Support/assist_helpers.php';

/*
 * V23-15: every usage kind draws from one named budget (config/assist.php `budgets`): the plan's live cents, Practice's,
 * Get ready's money (prep_usd), or the session it belongs to (the report and Ask). And each plan's counts, at their worst
 * unit cost, fit its budgets (docs/API_ASSIST.md "Worst case per person").
 */

it('puts every usage kind in exactly one budget', function () {
    $budgets = (array) config('assist.budgets');
    $kinds = array_merge(...array_values($budgets));

    expect(array_keys($budgets))->toBe(['live', 'practice', 'prep', 'report'])
        ->and(array_count_values($kinds))->each->toBe(1)
        ->and(collect($kinds)->sort()->values()->all())->toBe(collect((array) config('assist.usage_kinds'))->sort()->values()->all());
});

it('draws each kind from its budget: live answers and Go deeper from the live cents, Practice from its own, Get ready from prep money', function () {
    $device = assistPerson('pro');
    $session = fn (bool $practice): AssistSession => AssistSession::query()->create(['workspace_id' => $device->workspace_id, 'user_id' => $device->user_id,
        'mode' => 'fast', 'practice' => $practice, 'platform' => 'desktop', 'status' => 'ended', 'started_at' => now()->subHour(), 'ended_at' => now(), 'seconds_used' => 60]);
    $live = $session(false);
    $practice = $session(true);
    $n = 0;
    $use = function (?AssistSession $s, string $kind, float $usd) use ($device, &$n): void {
        AssistUsage::query()->create(['assist_session_id' => $s?->id, 'workspace_id' => $device->workspace_id, 'user_id' => $device->user_id,
            'suggestion_id' => 'kind-'.(++$n), 'provider' => 'anthropic', 'model' => 'claude-haiku-5-5', 'mode' => 'fast', 'kind' => $kind,
            'outcome' => 'done', 'cost_usd' => $usd, 'occurred_at' => now()]);
    };
    foreach ((array) config('assist.budgets.live') as $kind) {
        $use($live, $kind, 0.01);
    }
    foreach ((array) config('assist.budgets.practice') as $kind) {
        $use($practice, $kind, 0.02);
    }
    foreach ((array) config('assist.budgets.prep') as $kind) {
        PrepUsage::record((int) $device->workspace_id, (int) $device->user_id, null, $kind, 'light',
            ['model' => 'claude-haiku-5-5', 'tokens' => ['input' => 10000, 'cached' => 0, 'written' => 0, 'output' => 1000]]);
    }
    $plans = app(AssistPlans::class);

    expect($plans->spent((int) $device->user_id, false))->toBe(round(0.01 * count((array) config('assist.budgets.live')), 6))
        ->and($plans->spent((int) $device->user_id, true))->toBe(round(0.02 * count((array) config('assist.budgets.practice')), 6))
        ->and(app(PrepLimits::class)->spentCents((int) $device->user_id))->toBeGreaterThan(0.0);
    // Get ready's money is never the live budget's, nor the other way round.
    $prep = (float) AssistUsage::query()->whereNull('assist_session_id')->sum('cost_usd');
    expect(app(PrepLimits::class)->spentCents((int) $device->user_id))->toBe($prep * 100);
});

it('fits every plan\'s counts, at their worst unit cost, in its budgets', function () {
    $worst = (array) config('assist.worst_usd');
    $settings = app(SettingsRepository::class);
    foreach (['free', 'pro', 'business', 'personal'] as $key) {
        $row = Plan::query()->where('key', $key)->first();
        $plan = AssistPlans::config($key, $row);
        $liveUsd = $plan['seconds'] / 60 * $worst['live_minute'] + $worst['grace_minutes'] * $worst['live_minute']
            + $plan['screen_looks'] * $worst['look'] + $plan['deeper_units'] * $worst['deeper_unit'];
        expect($liveUsd)->toBeLessThanOrEqual($plan['cents'] / 100, "{$key}: live");

        $tier = PrepLimits::planTiers($key)['default'];
        $prepCents = $row?->prep_usd !== null ? (int) round((float) $row->prep_usd * 100) : (int) config("assist_prep.budget_cents.{$key}");
        expect($plan['prep_builds'] * $worst['prep_build'][$tier])->toBeLessThanOrEqual($prepCents / 100, "{$key}: Get ready on {$tier}");
    }
    // The trial: Pro's live time with its own counts.
    $pro = AssistPlans::config('pro', Plan::query()->where('key', 'pro')->first());
    $trial = AssistPlans::trialCounts($settings);
    expect($pro['seconds'] / 60 * $worst['live_minute'] + $trial['screen_looks'] * $worst['look'] + $trial['deeper_units'] * $worst['deeper_unit'])
        ->toBeLessThanOrEqual($pro['cents'] / 100);
});

it('seeds the counts the owner decided on the plans on offer, Personal from the file', function () {
    $plans = Plan::query()->whereIn('key', ['free', 'pro', 'business'])->get()->keyBy('key');
    $row = fn (string $key): array => ['prep_builds' => $plans[$key]->prep_builds, 'deeper_units' => $plans[$key]->deeper_units, 'prep_usd' => (string) $plans[$key]->prep_usd];

    expect($row('free'))->toBe(['prep_builds' => 3, 'deeper_units' => 0, 'prep_usd' => '0.15'])
        ->and($row('pro'))->toBe(['prep_builds' => 30, 'deeper_units' => 30, 'prep_usd' => '1.50'])
        ->and($row('business'))->toBe(['prep_builds' => 40, 'deeper_units' => 60, 'prep_usd' => '2.00'])
        ->and(AssistPlans::config('personal'))->toMatchArray(['prep_builds' => 100, 'deeper_units' => 100])
        ->and((int) config('assist_prep.budget_cents.personal'))->toBe(500);
});
