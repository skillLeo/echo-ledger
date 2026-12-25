<?php

declare(strict_types=1);

use App\Filament\Admin\Pages\Plans;
use App\Models\AssistSession;
use App\Models\AssistUsage;
use App\Models\AuditEvent;
use App\Models\Device;
use App\Models\Plan;
use App\Models\StaffRole;
use App\Models\UpgradeRequest;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Assist\AssistPlans;
use App\Services\Entitlements\Entitlements;
use App\Services\SettingsRepository;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/assist_helpers.php';

uses(ApiClient::class);

beforeEach(function () {
    $this->provesOnSignIn = true; // admin changes ask Confirm it's you (Admin/AdminProofTest)
});

/*
 * V23-15: the 7-day Pro trial has its own Call Assistant counts (Get ready 5, Go deeper 5, screen looks 10), in place of
 * Pro's while it runs, and Admin › Plans › Trial changes them. Its tiers, features, minutes and budgets are Pro's.
 */

beforeEach(fn () => assistRelaySetUp());

/** A person on Free whose workspace is on the Pro trial (it ends in 5 days). */
function trialPerson(): Device
{
    $device = assistPerson('free');
    Plan::query()->where('key', 'pro')->update(['on_offer' => true]);
    Workspace::query()->whereKey($device->workspace_id)->update(['trial_started_at' => now()->subDays(2), 'trial_ends_at' => now()->addDays(5)]);

    return $device->fresh();
}

it('gives the trial its own counts, with Pro\'s tiers and features, in the token and the entitlements', function () {
    screenHelpOn();
    $device = trialPerson();
    $api = $this->api(Fx::token($device));

    $claims = relayClaims($api->postJson('/api/assist/sessions', ['platform' => 'desktop', 'mode' => 'balanced'])->assertCreated()->json('relay.token'));
    expect($claims['plan'])->toBe('pro')->and($claims['tiers'])->toBe(['light', 'standard'])
        ->and((float) $claims['deeper_left'])->toBe(5.0)->and($claims['screen_looks_left'])->toBe(10);
    $api->getJson('/api/me/entitlements')->assertOk()
        ->assertJsonPath('call_assistant.trial', true)
        ->assertJsonPath('limits.go_deeper.limit', 5)->assertJsonPath('limits.get_ready.limit', 5)->assertJsonPath('limits.screen_looks.limit', 10);
});

it('goes back to the plan\'s counts when the trial ends', function () {
    $device = trialPerson();
    Workspace::query()->whereKey($device->workspace_id)->update(['trial_ends_at' => now()->subMinute()]);

    expect(app(AssistPlans::class)->counts((int) $device->workspace_id))->toBe(['screen_looks' => 5, 'deeper_units' => 0, 'prep_builds' => 3, 'trial' => false]);
});

it('lets an admin change the trial\'s counts in Admin › Plans, audited', function () {
    $this->actingAs(Fx::superAdmin(), 'web');
    Filament::setCurrentPanel('admin');

    Livewire::test(Plans::class)->mountTableAction('trialCounts')->assertTableActionDataSet(['prep_builds' => 5, 'deeper_units' => 5, 'screen_looks' => 10]);
    Livewire::test(Plans::class)->callTableAction('trialCounts', data: ['prep_builds' => 8, 'deeper_units' => -1, 'screen_looks' => 12])->assertHasTableActionErrors(['deeper_units']);
    Livewire::test(Plans::class)->callTableAction('trialCounts', data: ['prep_builds' => 8, 'deeper_units' => 6, 'screen_looks' => 12])->assertHasNoTableActionErrors();

    expect(AssistPlans::trialCounts(app(SettingsRepository::class)))->toBe(['screen_looks' => 12, 'deeper_units' => 6, 'prep_builds' => 8])
        ->and(AuditEvent::query()->where('event', 'trial_counts_changed')->latest('id')->value('meta')['changes'] ?? null)
        ->toBe(['screen_looks' => ['from' => 10, 'to' => 12], 'deeper_units' => ['from' => 5, 'to' => 6], 'prep_builds' => ['from' => 5, 'to' => 8]]);
    auth('web')->logout();
    expect(app(AssistPlans::class)->counts((int) trialPerson()->workspace_id))->toMatchArray(['deeper_units' => 6, 'trial' => true]);
});

/** A usage record of [$device]'s person at [$at]: a screen look, or a Go deeper of [$units]. */
function trialUse(Device $device, string $at, ?float $units = null): void
{
    $session = AssistSession::query()->withoutGlobalScopes()->where('user_id', $device->user_id)->first()
        ?? AssistSession::query()->create(['workspace_id' => $device->workspace_id, 'user_id' => $device->user_id, 'device_id' => $device->id, 'mode' => 'balanced',
            'practice' => false, 'platform' => 'desktop', 'status' => 'ended', 'started_at' => $at, 'ended_at' => $at]);
    AssistUsage::query()->create(['assist_session_id' => $session->id, 'workspace_id' => $device->workspace_id, 'user_id' => $device->user_id,
        'suggestion_id' => 'trial-'.uniqid(), 'provider' => 'anthropic', 'model' => 'claude-sonnet-5-5', 'mode' => 'balanced',
        'kind' => $units === null ? 'screen_help' : 'deeper', 'trigger' => $units === null ? 'screen_look' : 'tap', 'outcome' => 'done',
        'deeper_units' => $units, 'cost_usd' => 0.001, 'occurred_at' => $at]);
}

it('counts the trial\'s Go deeper and looks from the trial\'s start, across the month\'s turn, and the plan\'s from the trial\'s end after it', function () {
    Carbon::setTestNow(Carbon::parse('2027-01-02 10:00:00', 'UTC'));
    $device = trialPerson();
    Workspace::query()->whereKey($device->workspace_id)->update(['trial_started_at' => '2026-12-30 09:00:00', 'trial_ends_at' => '2027-01-06 09:00:00']);
    trialUse($device, '2026-12-29 12:00:00');
    trialUse($device, '2026-12-31 12:00:00');
    trialUse($device, '2027-01-01 12:00:00');
    trialUse($device, '2026-12-31 13:00:00', 2.5);
    // A record without units (the relay sent none) counts nothing.
    trialUse($device, '2027-01-01 13:00:00', null);
    AssistUsage::query()->latest('id')->first()?->forceFill(['kind' => 'deeper', 'trigger' => 'tap'])->save();
    $plans = app(AssistPlans::class);
    $workspace = (int) $device->workspace_id;
    $user = (int) $device->user_id;

    // The trial's 10 looks and 5 Go deeper, used since 30 December: two looks and 2.5 units, not the 29th's look.
    expect($plans->screenLooksLeft($workspace, $user))->toBe(8)->and($plans->deeperLeft($workspace, $user))->toBe(2.5)
        ->and($plans->screenMeter($workspace, $user)['used'])->toBe(2)
        ->and($plans->counterMeter($workspace, $user, 'deeper_units')['used'])->toBe(2.5);

    // Once it ends, Free's counts start fresh at the trial's end (6 January 09:00), not on the 1st: the trial's looks
    // stay the trial's, before and after the hourly run closes it.
    Carbon::setTestNow(Carbon::parse('2027-01-07 10:00:00', 'UTC'));
    trialUse($device, '2027-01-06 08:00:00');
    trialUse($device, '2027-01-06 10:00:00');
    $fresh = function (): AssistPlans {
        app()->forgetInstance(Entitlements::class);
        app()->forgetInstance(AssistPlans::class);

        return app(AssistPlans::class);
    };
    $plans = $fresh();
    expect($plans->counts($workspace, $user))->toMatchArray(['trial' => false, 'screen_looks' => 5])
        ->and($plans->screenLooksLeft($workspace, $user))->toBe(4);
    Workspace::query()->whereKey($workspace)->update(['trial_ended_at' => '2027-01-06 09:40:00']);
    expect($fresh()->screenLooksLeft($workspace, $user))->toBe(4);

    // A trial that ended last month leaves this month's counts from the 1st.
    Carbon::setTestNow(Carbon::parse('2027-02-03 10:00:00', 'UTC'));
    trialUse($device, '2027-02-01 12:00:00');
    expect($fresh()->screenLooksLeft($workspace, $user))->toBe(4);
});

it('starts a plan bought during the trial fresh: Pro\'s counts from when it was switched on, not the trial\'s use', function () {
    Carbon::setTestNow(Carbon::parse('2027-01-04 10:00:00', 'UTC'));
    $device = trialPerson();
    $workspace = (int) $device->workspace_id;
    $user = (int) $device->user_id;
    Workspace::query()->whereKey($workspace)->update(['trial_started_at' => '2027-01-01 09:00:00', 'trial_ends_at' => '2027-01-08 09:00:00']);
    trialUse($device, '2027-01-02 12:00:00', 2.5);
    trialUse($device, '2027-01-02 13:00:00');
    // Pro is bought on the 3rd at 15:00, while the trial still runs by its dates.
    Workspace::query()->whereKey($workspace)->update(['plan_id' => Plan::query()->where('key', 'pro')->value('id')]);
    UpgradeRequest::query()->create(['user_id' => $user, 'workspace_id' => $workspace, 'plan' => 'pro', 'status' => UpgradeRequest::APPROVED,
        'approved_plan' => 'pro', 'decided_at' => '2027-01-03 15:00:00', 'started_at' => '2027-01-03 15:00:00']);
    trialUse($device, '2027-01-03 16:00:00', 1.0);
    app()->forgetInstance(Entitlements::class);
    app()->forgetInstance(AssistPlans::class);
    $plans = app(AssistPlans::class);

    // Pro's 30 Go deeper and 60 looks, less only what was used on Pro.
    expect($plans->counts($workspace, $user))->toMatchArray(['trial' => false, 'deeper_units' => 30, 'screen_looks' => 60])
        ->and($plans->deeperLeft($workspace, $user))->toBe(29.0)
        ->and($plans->screenLooksLeft($workspace, $user))->toBe(60);
});

it('lets only staff who may change plans set the trial\'s counts', function () {
    Filament::setCurrentPanel('admin');
    $staff = function (array $permissions): User {
        $role = StaffRole::query()->create(['key' => 'k'.uniqid(), 'name' => 'Role '.uniqid(), 'permissions' => $permissions, 'is_system' => false]);
        $user = Fx::user();
        $user->forceFill(['staff_role_id' => $role->id, 'app_authentication_secret' => Fx::STAFF_TOTP_SECRET])->save();

        return $user->fresh();
    };

    $this->actingAs($staff(['plans.view', 'settings.manage']), 'web');
    Livewire::test(Plans::class)->assertTableActionHidden('trialCounts');
    auth('web')->logout();
    $this->actingAs($staff(['plans.view', 'plans.manage']), 'web');
    Livewire::test(Plans::class)->assertTableActionVisible('trialCounts')
        ->callTableAction('trialCounts', data: ['prep_builds' => 6, 'deeper_units' => 5, 'screen_looks' => 10])->assertHasNoTableActionErrors();
    expect(AssistPlans::trialCounts(app(SettingsRepository::class))['prep_builds'])->toBe(6);
});
