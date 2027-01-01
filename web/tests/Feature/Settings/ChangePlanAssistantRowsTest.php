<?php

declare(strict_types=1);

use App\Filament\Pages\Upgrade\ChoosePlan;
use App\Filament\Support\AssistantPlanRows;
use App\Filament\Support\SettingsContext;
use App\Models\AssistSession;
use App\Models\AssistUsage;
use App\Models\Plan;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Assist\AssistPlans;
use App\Services\InterfaceFlags;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * Change plan's Call Assistant rows (the apps' Change plan sheet, behind ca_tiers): Get ready, Go deeper and Screen
 * help's looks as the plan in use counts them this month; another plan's own counts a month, then its Best model and
 * Project folder, under its name.
 */

beforeEach(function () {
    // In the middle of a month, so what was used an hour before counts in the same month.
    $this->travelTo(Carbon::parse('2026-12-15 08:00:00', 'UTC'));
    $this->person = Fx::user();
    $this->flags = app(InterfaceFlags::class);
    $this->flags->set(InterfaceFlags::CA_TIERS, false, 0, [], [$this->person->id]);
    $this->flags->set(InterfaceFlags::CA_SCREEN_HELP, true, 0, [], []);
    $this->flags->set('ca_project_folder', true, 0, [], []);
});

function changePlanOn(User $user, string $plan): void
{
    Workspace::query()->whereKey($user->current_workspace_id)->update(['plan_id' => Plan::query()->where('key', $plan)->value('id'),
        'plan_expires_at' => $plan === Plan::FREE ? null : now()->addDays(30)]);
    Filament::setCurrentPanel('app');
    SettingsContext::forget();
    test()->actingAs($user->fresh(), 'web');
}

/** @return array<string, array<string, string>> each group's title => its rows' "title" => "value · sub" */
function changePlanRows(User $user, ?string $chosen): array
{
    $plan = $chosen !== null ? Plan::query()->where('key', $chosen)->firstOrFail() : null;
    $out = [];
    foreach (AssistantPlanRows::for(new SettingsContext($user->fresh()), $plan) as $group) {
        foreach ($group['rows'] as $row) {
            $out[$group['title']][$row['title']] = $row['value'].($row['sub'] !== null ? ' · '.$row['sub'] : '');
        }
    }

    return $out;
}

it('counts the plan in use and names the chosen plan\'s own, looking down from Business', function () {
    changePlanOn($this->person, 'business');
    $session = AssistSession::query()->create(['workspace_id' => $this->person->current_workspace_id, 'user_id' => $this->person->id,
        'mode' => 'fast', 'practice' => false, 'platform' => 'desktop', 'status' => 'ended', 'started_at' => now()->subHour(), 'ended_at' => now()->subMinutes(50), 'seconds_used' => 600]);
    foreach ([2.5, 1.0] as $n => $units) {
        AssistUsage::query()->create(['assist_session_id' => $session->id, 'workspace_id' => $session->workspace_id, 'user_id' => $this->person->id,
            'suggestion_id' => 'deeper-'.$n, 'provider' => 'anthropic', 'model' => 'claude-sonnet-5-5', 'mode' => 'balanced', 'kind' => 'deeper',
            'outcome' => 'done', 'cost_usd' => 0.01, 'occurred_at' => now()->subMinutes(55), 'deeper_units' => $units]);
    }

    expect(changePlanRows($this->person, 'pro'))->toBe([
        'Call Assistant on your plan' => ['Get ready' => '0 of 100 used', 'Go deeper' => '3.5 of 100 used', 'Screen help' => '0 of 200 used'],
        'Call Assistant on Pro' => ['Get ready' => '30 a month', 'Go deeper' => '30 a month', 'Screen help' => '60 a month', 'Best model' => 'Not included', 'Project folder' => 'Not included'],
    ])->and(changePlanRows($this->person, 'free')['Call Assistant on Free']['Go deeper'])->toBe('Not included');

    // The page: the nearest plan below chosen, each row where the apps have it.
    Livewire::test(ChoosePlan::class)->assertSet('plan', 'pro')
        ->assertSeeInOrder(['What changes', 'data-plan-assistant="yours"', 'data-row="assistant-get_ready"', 'data-row="assistant-go_deeper"', '3.5 of 100 used',
            'data-plan-assistant="chosen"', 'Call Assistant on Pro', 'data-row="assistant-get_ready"', '30 a month', 'data-row="assistant-best"', 'Not included'], false)
        ->assertDontSee('On Pro: 30 a month');
});

it('says what a higher plan adds, and that Free has no Go deeper', function () {
    changePlanOn($this->person, 'pro');
    expect(changePlanRows($this->person, 'business'))->toBe([
        'Call Assistant on your plan' => ['Get ready' => '0 of 30 used', 'Go deeper' => '0 of 30 used', 'Screen help' => '0 of 60 used'],
        'Call Assistant on Business' => ['Get ready' => '100 a month', 'Go deeper' => '100 a month', 'Screen help' => '200 a month', 'Best model' => 'Included', 'Project folder' => 'Included'],
    ]);

    changePlanOn($this->person, Plan::FREE);
    expect(changePlanRows($this->person, 'pro')['Call Assistant on your plan'])->toBe(['Get ready' => '0 of 3 used', 'Go deeper' => 'Not in your plan', 'Screen help' => '0 of 5 used'])
        // With no plan chosen, the plan in use's own, under one heading.
        ->and(changePlanRows($this->person, null))->toBe(['Call Assistant on your plan' => ['Get ready' => '0 of 3 used', 'Go deeper' => 'Not in your plan',
            'Screen help' => '0 of 5 used', 'Best model' => 'Not included', 'Project folder' => 'Not included']]);
});

it('counts Screen help\'s looks on every plan: Free\'s used, and how many a higher plan has a month', function () {
    changePlanOn($this->person, Plan::FREE);
    $session = AssistSession::query()->create(['workspace_id' => $this->person->current_workspace_id, 'user_id' => $this->person->id,
        'mode' => 'fast', 'practice' => false, 'platform' => 'desktop', 'status' => 'ended', 'started_at' => now()->subHour(), 'ended_at' => now()->subMinutes(50), 'seconds_used' => 600]);
    foreach (range(1, 2) as $n) {
        AssistUsage::query()->create(['assist_session_id' => $session->id, 'workspace_id' => $session->workspace_id, 'user_id' => $this->person->id,
            'suggestion_id' => 'look-'.$n, 'provider' => 'anthropic', 'model' => 'claude-sonnet-5-5', 'mode' => 'fast', 'kind' => 'suggestion',
            'trigger' => AssistPlans::SCREEN_LOOK, 'outcome' => 'done', 'cost_usd' => 0.01, 'occurred_at' => now()->subMinutes(55)]);
    }

    expect(changePlanRows($this->person, 'pro'))->toMatchArray([
        'Call Assistant on your plan' => ['Get ready' => '0 of 3 used', 'Go deeper' => 'Not in your plan', 'Screen help' => '2 of 5 used'],
    ])->and(changePlanRows($this->person, 'pro')['Call Assistant on Pro']['Screen help'])->toBe('60 a month')
        ->and(changePlanRows($this->person, 'business')['Call Assistant on Business']['Screen help'])->toBe('200 a month')
        // The plan in use chosen: its own count, and the month's amount under it.
        ->and(changePlanRows($this->person, Plan::FREE)['Call Assistant on your plan']['Screen help'])->toBe('2 of 5 used · On Free: 5 a month');

    Livewire::test(ChoosePlan::class)->assertSet('plan', 'pro')
        ->assertSeeInOrder(['data-plan-assistant="yours"', 'data-row="assistant-screen_help"', '2 of 5 used', 'data-plan-assistant="chosen"', 'data-row="assistant-screen_help"', '60 a month'], false)
        ->assertDontSee('>Included<', false);
});

it('shows none while ca_tiers is off for the person, and Screen help and Project folder only while their flags are on for everyone', function () {
    changePlanOn($this->person, 'pro');
    $this->flags->set(InterfaceFlags::CA_SCREEN_HELP, false, 0, [], [], 'off');
    $this->flags->set('ca_project_folder', false, 0, [(int) $this->person->current_workspace_id], [$this->person->id]);
    // With both not shown yet (launch), the plan still says its own counts: never a lone Best model.
    expect(changePlanRows($this->person, 'business')['Call Assistant on Business'])->toBe(['Get ready' => '100 a month', 'Go deeper' => '100 a month', 'Best model' => 'Included']);

    $this->flags->set(InterfaceFlags::CA_TIERS, false, 0, [], [Fx::user()->id]);
    expect(changePlanRows($this->person, 'business'))->toBe([]);
    Livewire::test(ChoosePlan::class)->assertSet('plan', 'business')->assertDontSee('data-plan-assistant', false)->assertDontSee('Call Assistant on your plan');
});

it('says so in Urdu', function () {
    changePlanOn($this->person, 'business');
    app()->setLocale('ur');

    // The plan's name and the numbers keep their own direction inside the line (isolates), as everywhere in Urdu.
    $rows = changePlanRows($this->person, 'pro');
    expect(array_keys($rows)[1])->toBe("\u{2068}Pro\u{2069} پلان میں کال اسسٹنٹ");
    $plain = fn (string $s): string => (string) preg_replace('/[\x{2066}-\x{2069}]/u', '', $s);
    $rows = array_combine(array_map($plain, array_keys($rows)), array_map(fn (array $group): array => array_map($plain, $group), $rows));

    expect($rows)->toBe([
        'آپ کے پلان میں کال اسسٹنٹ' => ['تیاری کریں' => '100 میں سے 0 استعمال ہو چکے', 'گہرائی میں' => '100 میں سے 0 استعمال ہو چکے', 'اسکرین مدد' => '200 میں سے 0 استعمال ہو چکے'],
        'Pro پلان میں کال اسسٹنٹ' => ['تیاری کریں' => '30 ماہانہ', 'گہرائی میں' => '30 ماہانہ', 'اسکرین مدد' => '60 ماہانہ', 'بہترین ماڈل' => 'شامل نہیں', 'پروجیکٹ فولڈر' => 'شامل نہیں'],
    ]);
});
