<?php

declare(strict_types=1);

use App\Filament\Admin\Pages\Plans;
use App\Models\AuditEvent;
use App\Models\Device;
use App\Models\Plan;
use App\Models\Workspace;
use App\Services\Assist\AssistPlans;
use App\Services\SettingsRepository;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/assist_helpers.php';

uses(ApiClient::class);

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
