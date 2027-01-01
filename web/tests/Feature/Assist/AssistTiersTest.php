<?php

declare(strict_types=1);

use App\Filament\Admin\Pages\Plans;
use App\Models\AssistSession;
use App\Models\AssistUncharged;
use App\Models\AssistUsage;
use App\Models\AuditEvent;
use App\Models\Device;
use App\Models\Plan;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Assist\AssistBudget;
use App\Services\Assist\AssistPlans;
use App\Services\Assist\AssistRoutes;
use App\Services\Assist\PrepLimits;
use App\Services\AuditLog;
use App\Services\InterfaceFlags;
use App\Services\Workspaces\Workspaces;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/prep_helpers.php';

uses(ApiClient::class);

/*
 * Call Assistant's plans and tiers (V23-15, docs/API_ASSIST.md "Plans"; services/assist-relay/PROTOCOL.md "Plan claims"
 * and 9): the Go deeper tiers and features a plan gives, the month's counts per person (Go deeper units, Get ready
 * builds), the grace after the live minutes, and the seconds lost to our own failures. Minted into the relay token,
 * counted from the relay's usage records, and shown to the apps in GET /api/me/entitlements.
 */

beforeEach(function () {
    // In the middle of a month, so a session that began an hour or two before (tierSession()) counts in the same month.
    $this->travelTo(Carbon::parse('2026-12-15 08:00:00', 'UTC'));
    $this->provesOnSignIn = true; // admin changes ask Confirm it's you (Admin/AdminProofTest)
    assistRelaySetUp();
    Storage::fake('recordings');
});

/** The internal API as the relay calls it. */
function tierRelayCall(object $test, string $path, array $body, string $secret = ASSIST_SECRET): TestResponse
{
    $raw = (string) json_encode($body);

    return $test->call('POST', $path, [], [], [], test()->transformHeadersToServerVars(relayHeaders('POST', $path, $raw, $secret)), $raw);
}

/** A live session of [$device]'s person, [$seconds] long, started [$minutesAgo] minutes ago. */
function tierSession(Device $device, int $seconds = 300, int $minutesAgo = 60, string $status = 'ended'): AssistSession
{
    $at = now()->subMinutes($minutesAgo);

    return AssistSession::query()->create(['workspace_id' => $device->workspace_id, 'user_id' => $device->user_id, 'device_id' => $device->id,
        'mode' => 'fast', 'practice' => false, 'platform' => 'desktop', 'status' => $status, 'started_at' => $at,
        'ended_at' => $status === 'ended' ? $at->copy()->addSeconds($seconds) : null, 'seconds_used' => $seconds]);
}

/** One relay usage record of [$session] with [$extra] (deeper_units, grace, outcome…). */
function tierUsage(AssistSession $session, array $extra): AssistUsage
{
    static $n = 0;

    return AssistUsage::query()->create(['assist_session_id' => $session->id, 'workspace_id' => $session->workspace_id, 'user_id' => $session->user_id,
        'suggestion_id' => 'tier-'.(++$n), 'provider' => 'anthropic', 'model' => 'claude-sonnet-5-5', 'mode' => 'balanced', 'kind' => 'deeper',
        'outcome' => 'done', 'cost_usd' => 0.01, 'occurred_at' => now(), ...$extra]);
}

/** [$device]'s own API client, from a helper outside the test. */
function tierApi(object $test, Device $device): object
{
    return (fn () => $this->api(Fx::token($device)))->call($test);
}

/** The claims of a fresh live session's token for [$device]. */
function tierClaims(object $test, Device $device, string $mode = 'fast'): array
{
    $answer = tierApi($test, $device)->postJson('/api/assist/sessions', ['platform' => 'desktop', 'mode' => $mode])->assertCreated();

    return relayClaims($answer->json('relay.token'));
}

describe('the relay token', function () {
    beforeEach(fn () => screenHelpOn());

    it('names the tiers and features each plan gives, with its Go deeper units and grace', function (string $plan, array $tiers, array $features, float $units) {
        $claims = tierClaims($this, assistPerson($plan));

        expect($claims['tiers'])->toBe($tiers)->and($claims['features'])->toBe($features)
            ->and((float) $claims['deeper_left'])->toBe($units)->and($claims['grace_left_secs'])->toBe(600);
    })->with([
        'free' => ['free', ['light'], ['screen_help'], 0.0],
        'pro' => ['pro', ['light', 'standard'], ['screen_help'], 30.0],
        'business' => ['business', ['light', 'standard', 'best'], ['screen_help', 'project_folder'], 100.0],
    ]);

    it('counts Go deeper units from the relay\'s records, a Best one as 2.5, whatever the outcome, each person their own', function () {
        $alice = assistPerson('business');
        $bob = assistPerson('free');
        app(Workspaces::class)->addMember(Workspace::query()->findOrFail($alice->workspace_id), $bob->user);
        $bob = Fx::device($bob->user->fresh(), ['workspace_id' => $alice->workspace_id]);
        $session = tierSession($alice);
        tierUsage($session, ['deeper_units' => 1]);
        tierUsage($session, ['deeper_units' => 2.5, 'mode' => 'max', 'outcome' => 'partial']);
        // A card has no partial outcome: a Go deeper cancelled after its first words carries its units and counts.
        tierUsage($session, ['deeper_units' => 1, 'outcome' => 'cancelled']);
        // The relay sends no units for an answer whose words were never shown, nor for a Light one: those count 0.
        tierUsage($session, ['deeper_units' => null, 'outcome' => 'error']);
        tierUsage($session, ['deeper_units' => null, 'model' => 'claude-haiku-5-5']);
        tierUsage($session, ['deeper_units' => 2.5, 'occurred_at' => now()->subMonthNoOverflow()->startOfMonth()]);
        tierUsage(tierSession($bob), ['deeper_units' => 1]);

        $plans = app(AssistPlans::class);
        expect($plans->deeperUsed((int) $alice->user_id))->toBe(4.5)
            ->and((float) tierClaims($this, $alice)['deeper_left'])->toBe(95.5)
            ->and((float) tierClaims($this, $bob)['deeper_left'])->toBe(99.0);
        $this->api(Fx::token($alice))->getJson('/api/me/entitlements')->assertOk()
            ->assertJsonPath('limits.go_deeper.limit', 100)->assertJsonPath('limits.go_deeper.used', 4.5);
    });

    it('puts the month\'s Light line in the token, from the one setting HTTP mode reads too', function () {
        $plans = app(AssistPlans::class);
        $budget = fn (Device $device): int => $plans->allowance($device->workspace_id, false, $device->user_id)['cents'];
        // A tenth of the live budget left (90% spent): Pro's $3.00 goes Light from $0.30 left.
        $pro = assistPerson('pro');
        expect(tierClaims($this, $pro)['budget']['light_at_cents'])->toBe((int) round($budget($pro) * 0.1))->toBeGreaterThan(0)
            ->and($plans->lightAtCents($pro->workspace_id, $pro->user_id, true))->toBeNull();
        config(['assist.light_from' => 0.8]);
        $business = assistPerson('business');
        expect(tierClaims($this, $business)['budget']['light_at_cents'])->toBe((int) round($budget($business) * 0.2));

        // Free has nothing above Light, Practice no deep jobs and the super admin no limit: no line.
        expect(tierClaims($this, assistPerson('free'))['budget'])->not->toHaveKey('light_at_cents');
        $practice = tierApi($this, assistPerson('pro'))->postJson('/api/assist/sessions', ['platform' => 'desktop', 'practice' => true])->assertCreated();
        expect(relayClaims($practice->json('relay.token'))['budget'])->not->toHaveKey('light_at_cents');
        $admin = assistPerson('business');
        $admin->user->forceFill(['is_super_admin' => true])->save();
        expect(tierClaims($this, $admin->fresh())['budget'])->not->toHaveKey('light_at_cents');
    });

    it('gives the super admin every tier and feature and no counts, and shows no limit', function () {
        $device = assistPerson('free');
        $device->user->forceFill(['is_super_admin' => true])->save();
        $device = $device->fresh();
        tierUsage(tierSession($device), ['deeper_units' => 2.5]);

        $claims = tierClaims($this, $device);
        expect($claims['tiers'])->toBe(['light', 'standard', 'best'])->and($claims['features'])->toBe(['screen_help', 'project_folder'])
            ->and($claims)->not->toHaveKey('deeper_left')->not->toHaveKey('grace_left_secs');
        $this->api(Fx::token($device))->getJson('/api/me/entitlements')->assertOk()
            ->assertJsonPath('limits.go_deeper', ['limit' => null, 'used' => 2.5, 'resets_at' => app(AssistPlans::class)->resetsAt()->toAtomString()])
            ->assertJsonPath('call_assistant.tiers', ['light', 'standard', 'best'])->assertJsonPath('call_assistant.trial', false);
    });

    it('lets an admin change a plan\'s counts in Admin › Plans, audited, and the token follows', function () {
        $this->actingAs(Fx::superAdmin(), 'web');
        Filament::setCurrentPanel('admin');
        $pro = Plan::query()->where('key', 'pro')->firstOrFail();
        Livewire::test(Plans::class)->callTableAction('edit', $pro, ['deeper_units' => -1])->assertHasTableActionErrors(['deeper_units']);
        Livewire::test(Plans::class)->callTableAction('edit', $pro, ['prep_usd' => 10001])->assertHasTableActionErrors(['prep_usd']);
        Livewire::test(Plans::class)->callTableAction('edit', $pro, ['deeper_units' => 45, 'prep_builds' => 12, 'prep_usd' => 2.25])->assertHasNoTableActionErrors();

        expect($pro->fresh()->only(['deeper_units', 'prep_builds']))->toBe(['deeper_units' => 45, 'prep_builds' => 12])
            ->and((string) $pro->fresh()->prep_usd)->toBe('2.25')
            ->and(AuditEvent::query()->where('event', 'plan_changed')->latest('id')->value('meta')['changes']['deeper_units'] ?? null)->toBe(['from' => 30, 'to' => 45]);
        auth('web')->logout();
        expect((float) tierClaims($this, assistPerson('pro'))['deeper_left'])->toBe(45.0);
    });
});

describe('the plan\'s Call Assistant features (Admin › Plans)', function () {
    it('switches screen help and the project folder per plan, audited, and the token and entitlements follow', function () {
        $pro = Plan::query()->where('key', 'pro')->firstOrFail();
        // Never set: the server's defaults (screen help on every plan, the project folder on Business and Personal).
        expect(AssistPlans::config('pro', $pro)['features'])->toBe(['screen_help'])
            ->and(AssistPlans::config('business', Plan::query()->where('key', 'business')->first())['features'])->toBe(['screen_help', 'project_folder']);

        $this->actingAs(Fx::superAdmin(), 'web');
        Filament::setCurrentPanel('admin');
        Livewire::test(Plans::class)->mountTableAction('edit', $pro)
            ->assertTableActionDataSet(['assist_feature_screen_help' => true, 'assist_feature_project_folder' => false])
            ->setTableActionData(['assist_feature_project_folder' => true, 'assist_feature_screen_help' => false])
            ->callMountedTableAction()->assertHasNoTableActionErrors();
        expect($pro->fresh()->features)->toMatchArray(['screen_help' => false, 'project_folder' => true, 'views' => true])
            ->and(AuditEvent::query()->where('event', 'plan_changed')->latest('id')->value('meta')['changes'] ?? [])->toHaveKey('features');

        // A paid feature's box in the matrix keeps them.
        $this->actingAs(Fx::superAdmin(), 'web');
        Livewire::test(Plans::class)->call('toggleFeature', $pro->id, 'views');
        expect($pro->fresh()->features)->toMatchArray(['screen_help' => false, 'project_folder' => true, 'views' => false]);
        auth('web')->logout();

        // Without screen help the plan has no looks; with the project folder the token names it.
        $device = assistPerson('pro');
        $claims = tierClaims($this, $device);
        expect($claims['features'])->toBe(['project_folder'])->and($claims['screen_looks_left'])->toBe(0);
        tierApi($this, $device)->getJson('/api/me/entitlements')->assertOk()
            ->assertJsonPath('call_assistant.features', ['project_folder'])->assertJsonPath('limits.screen_looks.limit', 0);
    });
});

describe('the plan\'s models and the Light line (Admin › Plans)', function () {
    it('has every CA-A10 number with its default: Get ready, Go deeper and screen looks per plan', function () {
        $value = fn (string $key, string $field): int => AssistPlans::config($key, Plan::query()->where('key', $key)->first())[$field];

        expect(array_map(fn (string $key): array => [$value($key, 'prep_builds'), $value($key, 'deeper_units'), $value($key, 'screen_looks')], ['free', 'pro', 'business']))
            ->toBe([[3, 0, 5], [30, 30, 60], [100, 100, 200]]);
        $this->actingAs(Fx::superAdmin(), 'web');
        Filament::setCurrentPanel('admin');
        Livewire::test(Plans::class)->mountTableAction('edit', Plan::query()->where('key', 'free')->firstOrFail())
            ->assertTableActionDataSet(['assist_tier_standard' => false, 'assist_tier_best' => false])
            ->callMountedTableAction()->assertHasNoTableActionErrors();
        // Saved as they were: still the defaults.
        expect(AssistPlans::config('free', Plan::query()->where('key', 'free')->first())['tiers'])->toBe(['light']);
    });

    it('switches a plan\'s Standard and Best models, audited; Go deeper, Get ready and the token follow, the live modes stay', function () {
        $pro = Plan::query()->where('key', 'pro')->firstOrFail();
        $business = Plan::query()->where('key', 'business')->firstOrFail();
        expect(AssistPlans::config('pro', $pro)['tiers'])->toBe(['light', 'standard'])
            ->and(AssistPlans::config('business', $business)['tiers'])->toBe(['light', 'standard', 'best']);

        $this->actingAs($admin = Fx::superAdmin(), 'web');
        Filament::setCurrentPanel('admin');
        Livewire::test(Plans::class)->mountTableAction('edit', $pro)
            ->assertTableActionDataSet(['assist_tier_standard' => true, 'assist_tier_best' => false])
            ->setTableActionData(['assist_tier_best' => true])
            ->callMountedTableAction()->assertHasNoTableActionErrors();
        Livewire::test(Plans::class)->mountTableAction('edit', $business)
            ->setTableActionData(['assist_tier_best' => false])
            ->callMountedTableAction()->assertHasNoTableActionErrors();
        auth('web')->logout();

        $pro = $pro->fresh();
        expect($pro->features)->toMatchArray(['tier_standard' => true, 'tier_best' => true])
            ->and(AuditEvent::query()->where('event', 'plan_changed')->latest('id')->value('meta')['changes'] ?? [])->toHaveKey('features')
            // The live modes are the plan's either way: the relay allows them by the token's plan.
            ->and(AssistPlans::config('pro', $pro))->toMatchArray(['tiers' => ['light', 'standard', 'best'], 'live_modes' => ['fast', 'balanced']])
            ->and(AssistPlans::config('business', $business->fresh()))->toMatchArray(['tiers' => ['light', 'standard'], 'live_modes' => ['fast', 'balanced', 'deep', 'max']])
            ->and(PrepLimits::planTiers('pro', $pro))->toBe(['tiers' => ['light', 'standard', 'best'], 'default' => 'standard'])
            ->and(PrepLimits::planTiers('business', $business->fresh())['tiers'])->toBe(['light', 'standard']);
        // A box of the plans' matrix leaves them as they are.
        $this->actingAs($admin, 'web');
        Livewire::test(Plans::class)->call('toggleFeature', $pro->id, Plan::FEATURES[0])->call('toggleFeature', $pro->id, Plan::FEATURES[0]);
        auth('web')->logout();
        expect($pro->fresh()->features)->toMatchArray(['tier_standard' => true, 'tier_best' => true]);
        $device = assistPerson('pro');
        // The relay runs a Go deeper only on a model the token allows: Best's now, while the modes stay Pro's.
        $claims = tierClaims($this, $device);
        expect($claims['tiers'])->toBe(['light', 'standard', 'best'])->and($claims['modes'])->toBe(['fast', 'balanced'])
            ->and($claims['models'])->toContain(AssistRoutes::model('deeper', 'best'), AssistRoutes::model('deeper', 'standard'));
        tierApi($this, $device)->getJson('/api/me/entitlements')->assertOk()->assertJsonPath('call_assistant.tiers', ['light', 'standard', 'best']);
    });

    it('gives a plan made in Admin one default for its model tiers, Get ready\'s (Light and Standard), in the form, Go deeper and Get ready', function () {
        $this->actingAs(Fx::superAdmin(), 'web');
        Filament::setCurrentPanel('admin');
        Livewire::test(Plans::class)->mountTableAction('create')
            ->assertTableActionDataSet(['assist_tier_standard' => true, 'assist_tier_best' => false])
            ->setTableActionData(['key' => 'team', 'name' => 'Team', 'price_usd' => 0])
            ->callMountedTableAction()->assertHasNoTableActionErrors();
        $team = Plan::query()->where('key', 'team')->firstOrFail();
        expect($team->features)->toMatchArray(['tier_standard' => true, 'tier_best' => false])
            ->and(AssistPlans::config('team', $team)['tiers'])->toBe(['light', 'standard'])
            ->and(PrepLimits::planTiers('team', $team))->toBe(['tiers' => ['light', 'standard'], 'default' => 'standard']);

        // A plan whose switches were never set (made before them): the form shows what Get ready and Go deeper use.
        $older = Plan::query()->create(['key' => 'older', 'name' => 'Older', 'price_usd' => 0, 'features' => []]);
        expect(AssistPlans::config('older', $older)['tiers'])->toBe(PrepLimits::planTiers('older', $older)['tiers'])->toBe(['light', 'standard']);
        Livewire::test(Plans::class)->mountTableAction('edit', $older)
            ->assertTableActionDataSet(['assist_tier_standard' => true, 'assist_tier_best' => false]);
    });

    it('moves the Light line of live calls and of Get ready, audited, and the token follows', function () {
        $this->actingAs(Fx::superAdmin(), 'web');
        Filament::setCurrentPanel('admin');
        expect(AssistPlans::lightFrom(AssistPlans::LIGHT_LIVE))->toBe(0.9)->and(AssistPlans::lightFrom(AssistPlans::LIGHT_PREP))->toBe(0.9);
        Livewire::test(Plans::class)->callTableAction('lightLine', data: ['live' => 40, 'prep' => 90])->assertHasTableActionErrors(['live']);
        Livewire::test(Plans::class)->callTableAction('lightLine', data: ['live' => 80, 'prep' => 75])->assertHasNoTableActionErrors();
        auth('web')->logout();

        expect(AssistPlans::lightFrom(AssistPlans::LIGHT_LIVE))->toBe(0.8)->and(AssistPlans::lightFrom(AssistPlans::LIGHT_PREP))->toBe(0.75)
            ->and(AuditEvent::query()->where('event', 'light_line_changed')->latest('id')->value('meta')['changes'] ?? [])
            ->toBe(['live' => ['from' => 0.9, 'to' => 0.8], 'prep' => ['from' => 0.9, 'to' => 0.75]])
            // Named in the activity log in words, as the other events.
            ->and(AuditLog::label('light_line_changed'))->toBe('Light line changed');
        $pro = assistPerson('pro');
        $budget = app(AssistPlans::class)->allowance($pro->workspace_id, false, $pro->user_id)['cents'];
        expect(tierClaims($this, $pro)['budget']['light_at_cents'])->toBe((int) round($budget * 0.2));
    });
});

/** Settings › Plan's matrix rows of Call Assistant for [$user]: the label, then each plan's cell (true, false or words). */
function consoleAssistRows(object $test, User $user): array
{
    $test->actingAs($user, 'web');
    Filament::setCurrentPanel('app');
    $html = (string) $test->get('/app/settings/plan')->assertOk()->getContent();
    expect($html)->toContain('class="el-matrix"');
    preg_match_all('/<tr data-assist-row>(.*?)<\/tr>/s', $html, $rows);

    return array_map(function (string $row): array {
        preg_match_all('/<td>(.*?)<\/td>/s', $row, $cells);

        return array_map(fn (string $cell): string|bool => match (true) {
            str_contains($cell, 'aria-label="Included"') => true,
            str_contains($cell, 'Not included') => false,
            default => trim(html_entity_decode(strip_tags($cell), ENT_QUOTES)),
        }, $cells[1]);
    }, $rows[1]);
}

describe('the console\'s plan comparison (the ca_tiers flag, contract 2.0.0-aw)', function () {
    it('shows the counts only to the people the flag is on for, each plan\'s own', function () {
        $user = assistPerson('pro')->user;
        $other = Fx::user();
        // Screen help and the project folder on for everyone, so all five rows show (their own test is below).
        app(InterfaceFlags::class)->set(InterfaceFlags::CA_SCREEN_HELP, true, 0, [], []);
        app(InterfaceFlags::class)->set('ca_project_folder', true, 0, [], []);
        // Free, Pro and Business (each person their own on a team's plan).
        $business = Plan::query()->where('key', 'business')->firstOrFail();
        $per = fn (string $n): string => ($business->seats ?? 1) > 1 ? $n.' per person' : $n;
        $rows = [
            ['Get ready (prepare from your files and voice notes)', '3', '30', $per('100')],
            ['Go deeper (fuller answers from a stronger model)', false, '30', $per('100')],
            ['Screen help (looks a month)', '5', '60', $per('200')],
            ['Best model', false, false, true],
            ['Project folder', false, false, true],
        ];
        // None while the flag is off, as it starts; all of them once it is on for everyone (the flags-on run).
        expect(consoleAssistRows($this, $user))->toBe(rowsNow(InterfaceFlags::CA_TIERS, $rows));
        app(InterfaceFlags::class)->set(InterfaceFlags::CA_TIERS, false, 0, [], [$other->id]);
        expect(consoleAssistRows($this, $user))->toBe([]);

        app(InterfaceFlags::class)->set(InterfaceFlags::CA_TIERS, false, 0, [], [$user->id]);
        expect(consoleAssistRows($this, $user))->toBe($rows);
    });

    it('shows Screen help and the project folder only while their own flags are on for everyone', function () {
        $user = assistPerson('pro')->user;
        $flags = app(InterfaceFlags::class);
        $flags->set(InterfaceFlags::CA_TIERS, false, 0, [], [$user->id]);
        $labels = fn (): array => array_column(consoleAssistRows($this, $user), 0);
        $always = ['Get ready (prepare from your files and voice notes)', 'Go deeper (fuller answers from a stronger model)', 'Best model'];

        // Off, as at launch: no plan offers what nobody can use.
        $flags->set(InterfaceFlags::CA_SCREEN_HELP, false, 0, [], [], 'off');
        $flags->set('ca_project_folder', false, 0, [], [], 'off');
        expect($labels())->toBe($always);
        // On for this person only is not enough: the matrix compares every plan, for everyone.
        $flags->set(InterfaceFlags::CA_SCREEN_HELP, false, 0, [(int) $user->current_workspace_id], [$user->id]);
        $flags->set('ca_project_folder', false, 0, [(int) $user->current_workspace_id], [$user->id]);
        expect($labels())->toBe($always);

        $flags->set(InterfaceFlags::CA_SCREEN_HELP, true, 0, [], []);
        expect($labels())->toBe([$always[0], $always[1], 'Screen help (looks a month)', 'Best model']);
        $flags->set('ca_project_folder', true, 0, [], []);
        expect($labels())->toBe([$always[0], $always[1], 'Screen help (looks a month)', 'Best model', 'Project folder']);
    });
});

describe('Go deeper off the relay (settleCall)', function () {
    it('leaves the units to V23-07\'s marks(): settleCall writes none, whatever the model or outcome', function () {
        $device = assistPerson('pro');
        $session = tierSession($device);
        $budget = app(AssistBudget::class);
        $tokens = ['input' => 300, 'cached' => 0, 'written' => 0, 'output' => 40];
        $settle = function (string $kind, string $model, string $outcome, string $id) use ($budget, $session, $tokens): ?float {
            $reservation = $budget->reserve($session, $kind, $model, 5, $id, 'balanced');
            $budget->settleCall($reservation, $model, $tokens, 0.01, false, $outcome);

            return AssistUsage::query()->where('suggestion_id', $id)->sole()->deeper_units;
        };

        expect($settle('deeper', 'claude-sonnet-5-5', 'done', 'http-1'))->toBeNull()
            ->and($settle('deeper', 'claude-opus-5-5', 'done', 'http-2'))->toBeNull()
            ->and($settle('deeper', 'claude-haiku-5-5', 'done', 'http-3'))->toBeNull()
            ->and($settle('deeper', 'claude-opus-5-5', 'cancelled', 'http-4'))->toBeNull()
            ->and(app(AssistPlans::class)->deeperLeft((int) $device->workspace_id, (int) $device->user_id))->toBe(30.0);
    });

    it('prices a Go deeper by the relay\'s rule: Standard 1, Best 2.5, Light 0 (Get ready keeps Light at 1)', function () {
        expect(AssistPlans::deeperUnits('claude-sonnet-5-5'))->toBe(1.0)
            ->and(AssistPlans::deeperUnits('claude-opus-5-5'))->toBe(2.5)
            ->and(AssistPlans::deeperUnits('claude-haiku-5-5'))->toBe(0.0)
            ->and((float) config('assist.tier_units.light'))->toBe(1.0);
    });
});

describe('the grace', function () {
    it('counts the live time past the month\'s minutes, only once the relay answered in the grace', function () {
        $device = assistPerson('free'); // 15 live minutes a month
        $plans = app(AssistPlans::class);
        // 17 minutes of live time, and no answer in the grace (captions went on): none of it used.
        $session = tierSession($device, 17 * 60, 120);
        expect($plans->graceLeft((int) $device->workspace_id, (int) $device->user_id, false))->toBe(600);

        tierUsage($session, ['kind' => 'answer', 'mode' => 'fast', 'grace' => true]);
        expect($plans->graceUsed((int) $device->workspace_id, (int) $device->user_id))->toBe(120)
            ->and($plans->graceLeft((int) $device->workspace_id, (int) $device->user_id, false))->toBe(480);

        // Past the plan's grace, it is all used: the token grants none, and Practice never has any.
        tierSession($device, 20 * 60, 30);
        expect($plans->graceLeft((int) $device->workspace_id, (int) $device->user_id, false))->toBe(0)
            ->and($plans->graceLeft((int) $device->workspace_id, (int) $device->user_id, true))->toBe(0);
    });

    it('puts the grace left in a running call\'s token, and refuses a new call once the month\'s minutes are used', function () {
        $device = assistPerson('free');
        $api = $this->api(Fx::token($device));
        $id = $api->postJson('/api/assist/sessions', ['platform' => 'desktop', 'mode' => 'fast'])->assertCreated()->json('session.id');
        $session = AssistSession::query()->withoutGlobalScopes()->findOrFail($id);
        // Sixteen minutes in: a minute past the month's fifteen, answered in the grace.
        $session->forceFill(['started_at' => now()->subMinutes(16)])->save();
        tierUsage($session, ['kind' => 'answer', 'mode' => 'fast', 'grace' => true]);

        $claims = relayClaims($api->postJson("/api/assist/sessions/{$id}/token")->assertOk()->json('relay.token'));
        expect($claims['budget']['seconds_left'])->toBe(0)->and($claims['grace_left_secs'])->toBeLessThanOrEqual(540)->toBeGreaterThanOrEqual(530);

        $api->postJson("/api/assist/sessions/{$id}/end")->assertOk();
        $api->postJson('/api/assist/sessions', ['platform' => 'desktop', 'mode' => 'fast'])
            ->assertStatus(402)->assertJsonPath('code', 'budget_exhausted')->assertJsonPath('fallback', 'captions_only');
    });
});

describe('seconds lost to our own failures', function () {
    it('leaves them out of the month\'s time, once per id, at most 30 minutes a session', function () {
        $device = assistPerson('pro');
        $session = tierSession($device, 3600);
        $used = fn (): int => 5 * 3600 - app(AssistPlans::class)->left((int) $device->workspace_id, (int) $device->user_id, false)['seconds_left'];
        expect($used())->toBe(3600);

        $body = ['id' => 'uncharged-1', 'session_id' => $session->id, 'seconds' => 600, 'reason' => 'provider_outage', 'at' => now()->toAtomString()];
        tierRelayCall($this, '/api/internal/assist/uncharged', $body)->assertOk()->assertJsonPath('stored', true);
        tierRelayCall($this, '/api/internal/assist/uncharged', $body)->assertOk()->assertJsonPath('stored', false);
        expect($used())->toBe(3000);

        // A restart and more outages: never more than 1,800 s of one session, whatever the relay sends.
        tierRelayCall($this, '/api/internal/assist/uncharged', [...$body, 'id' => 'uncharged-2', 'seconds' => 1500, 'reason' => 'relay_restart'])->assertOk();
        expect($used())->toBe(1800)->and((int) AssistUncharged::query()->where('assist_session_id', $session->id)->sum('seconds'))->toBe(1800);
        $this->api(Fx::token($device))->getJson('/api/me/entitlements')->assertOk()->assertJsonPath('limits.assist_seconds.used', 1800);
    });

    it('goes with its session, its person and its workspace (foreign keys)', function () {
        $rows = [];
        foreach (['session', 'person', 'workspace'] as $by) {
            $device = assistPerson('pro');
            $session = tierSession($device);
            tierRelayCall($this, '/api/internal/assist/uncharged', ['id' => "gone-{$by}", 'session_id' => $session->id, 'seconds' => 60,
                'reason' => 'provider_outage', 'at' => now()->toAtomString()])->assertOk()->assertJsonPath('stored', true);
            $rows[$by] = [$device, $session];
        }
        expect(AssistUncharged::query()->count())->toBe(3);

        $rows['session'][1]->forceDelete();
        expect(AssistUncharged::query()->pluck('id')->sort()->values()->all())->toBe(['gone-person', 'gone-workspace']);
        DB::table('users')->where('id', $rows['person'][0]->user_id)->delete();
        expect(AssistUncharged::query()->pluck('id')->all())->toBe(['gone-workspace']);
        // And with its workspace, as the session and the person (a workspace is taken away by its eraser, whose other
        // tables hold it here).
        $keys = collect(Schema::getForeignKeys('assist_uncharged'))->mapWithKeys(fn (array $k): array => [$k['columns'][0] => [$k['foreign_table'], $k['on_delete']]])->all();
        expect($keys)->toEqual(['assist_session_id' => ['assist_sessions', 'cascade'], 'workspace_id' => ['workspaces', 'cascade'], 'user_id' => ['users', 'cascade']]);
    });
});

describe('Get ready', function () {
    /** A prep of [$device]'s person with one thing to read. */
    function tierPrep(object $test, Device $device): array
    {
        $api = tierApi($test, $device);
        $id = $api->postJson('/api/assist/preps', ['meeting_type' => 'interview'])->json('id');
        $api->postJson("/api/assist/preps/{$id}/items", ['section' => 'job', 'text' => 'Sales Executive at Mehran Foods, Faisalabad.'])->assertCreated();

        return [$api, $id];
    }

    it('counts a month\'s builds per person, and stops at the plan\'s with the plan that has more', function () {
        fakePrepAi();
        Plan::query()->where('key', 'free')->update(['prep_builds' => 2]);
        [$api, $id] = tierPrep($this, assistPerson('free'));
        $api->postJson("/api/assist/preps/{$id}/prepare", [])->assertStatus(202)->assertJsonPath('prep.tier', 'light');
        $api->postJson("/api/assist/preps/{$id}/prepare", [])->assertStatus(202);
        $api->getJson('/api/me/entitlements')->assertOk()->assertJsonPath('limits.get_ready.limit', 2)->assertJsonPath('limits.get_ready.used', 2);

        $api->postJson("/api/assist/preps/{$id}/prepare", [])->assertStatus(403)->assertJsonPath('code', 'limit_reached')
            ->assertJsonPath('limit', 'prep_builds')->assertJsonPath('value', 2)->assertJsonPath('lowest_plan', 'pro');
    });

    it('counts a Best build as 2.5, and takes Standard when only that fits', function () {
        fakePrepAi();
        Plan::query()->where('key', 'business')->update(['prep_builds' => 4]);
        $device = assistPerson('business');
        [$api, $id] = tierPrep($this, $device);
        $api->postJson("/api/assist/preps/{$id}/prepare", ['tier' => 'best'])->assertStatus(202)->assertJsonPath('prep.tier', 'best');
        expect(app(AssistPlans::class)->prepBuildsUsed((int) $device->user_id))->toBe(2.5);

        $api->postJson("/api/assist/preps/{$id}/prepare", ['tier' => 'best'])->assertStatus(202)->assertJsonPath('prep.tier', 'standard');
        expect(app(AssistPlans::class)->prepBuildsUsed((int) $device->user_id))->toBe(3.5);
        $api->postJson("/api/assist/preps/{$id}/prepare", [])->assertStatus(403)->assertJsonPath('limit', 'prep_builds');
    });

    it('takes the plan\'s own money for preparing, not the file\'s', function () {
        fakePrepAi();
        $device = assistPerson('pro');
        Plan::query()->where('key', 'pro')->update(['prep_usd' => 0.0]);
        [$api, $id] = tierPrep($this, $device);
        $api->postJson("/api/assist/preps/{$id}/prepare", [])->assertStatus(402)->assertJsonPath('code', 'budget_exhausted');
        // Empty again: config/assist_prep.php's money (another person: a request keeps the plan it read).
        Plan::query()->where('key', 'pro')->update(['prep_usd' => null]);
        [$other, $otherId] = tierPrep($this, assistPerson('pro'));
        $other->postJson("/api/assist/preps/{$otherId}/prepare", [])->assertStatus(202);
    });
});
