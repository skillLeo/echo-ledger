<?php

declare(strict_types=1);

use App\Filament\Admin\Pages\ServerUsage;
use App\Filament\Support\NoticeTargets;
use App\Models\AssistSession;
use App\Models\Plan;
use App\Models\StaffRole;
use App\Models\User;
use App\Services\ActivityFeed;
use App\Services\Assist\AssistBudget;
use App\Services\Assist\AssistBudgetAlerts;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/assist_helpers.php';

/*
 * The Live Assist budget alert (PR-C02): when a person's spend on live calls, or on Practice, passes 80% of that
 * month's budget, the staff who see usage get one notification about them that month, whatever spent it (the relay's
 * suggestions, the server's own calls); the person, and staff who don't see usage, get nothing.
 */

beforeEach(fn () => assistRelaySetUp());

/** The relay reporting what one call of [$session] cost, signed as services/assist-relay/src/internal.rs signs it. */
function budgetAlertSpend(object $test, AssistSession $session, string $id, float $usd): TestResponse
{
    $body = (string) json_encode(['suggestion_id' => $id, 'session_id' => $session->id, 'model' => 'claude-haiku-5-5', 'provider' => 'anthropic',
        'mode' => 'fast', 'kind' => $session->practice ? 'practice_question' : 'answer', 'tokens' => ['input' => 900, 'cached' => 0, 'written' => 0, 'output' => 60],
        'cost_usd' => $usd, 'at' => now()->toAtomString()]);
    $path = '/api/internal/assist/usage';

    return $test->call('POST', $path, [], [], [], test()->transformHeadersToServerVars(relayHeaders('POST', $path, $body)), $body)->assertOk()->assertJsonPath('stored', true);
}

/** A session of [$person] that is on now. */
function budgetAlertSession(User $person, int $workspaceId, bool $practice = false): AssistSession
{
    return AssistSession::query()->create(['workspace_id' => $workspaceId, 'user_id' => $person->id, 'mode' => 'fast', 'practice' => $practice,
        'platform' => 'desktop', 'status' => 'active', 'started_at' => now()]);
}

/** The Live Assist budget alerts [$user] has. */
function budgetAlerts(User $user): Collection
{
    return $user->notifications()->get()->filter(fn (DatabaseNotification $n): bool => ActivityFeed::kindOf($n) === 'assist_budget')->values();
}

/**
 * Staff: the super admin, Billing (customers and usage), someone who sees usage only, and someone who doesn't see it.
 *
 * @return array{0: User, 1: User, 2: User, 3: User}
 */
function budgetAlertStaff(): array
{
    $boss = Fx::superAdmin(['email' => 'boss@example.test']);
    $role = fn (string $key, array $permissions): int => (int) StaffRole::query()->create(['key' => $key, 'name' => ucfirst($key), 'permissions' => $permissions])->id;
    $billing = Fx::user(['email' => 'billing@example.test']);
    $billing->forceFill(['staff_role_id' => StaffRole::query()->where('key', 'billing')->value('id')])->save();
    $counter = Fx::user(['email' => 'counter@example.test']);
    $counter->forceFill(['staff_role_id' => $role('counter', ['usage.view'])])->save();
    $blind = Fx::user(['email' => 'blind@example.test']);
    $blind->forceFill(['staff_role_id' => $role('notes', ['customers.view'])])->save();

    return [$boss, $billing, $counter, $blind];
}

it('tells the staff who see usage once a month when a person passes 80% of their live budget, and nobody else', function () {
    // In the middle of a month: the 30 days of Pro (assistPerson()) go on past the 2nd of the next month, below.
    $this->travelTo(Carbon::parse('2026-12-15 08:00:00', 'UTC'));
    [$boss, $billing, $counter, $blind] = budgetAlertStaff();
    // Pro: $15 of live budget a month.
    $device = assistPerson('pro');
    $person = $device->user;
    $person->forceFill(['name' => 'Sara Khan', 'email' => 'sara@example.test'])->save();
    $live = budgetAlertSession($person, $device->workspace_id);

    budgetAlertSpend($this, $live, 'sug-1', 11.00);
    expect(budgetAlerts($boss))->toHaveCount(0);

    budgetAlertSpend($this, $live, 'sug-2', 1.00);
    foreach ([$boss, $billing, $counter] as $staff) {
        expect(budgetAlerts($staff))->toHaveCount(1);
    }
    // The person themselves hears nothing of it (their device's own sign-in item is all they have).
    expect(budgetAlerts($blind))->toHaveCount(0)->and(budgetAlerts($person))->toHaveCount(0)
        ->and($person->notifications()->get()->map(fn (DatabaseNotification $n): ?string => ActivityFeed::kindOf($n))->all())->toBe(['device_paired']);
    $item = ActivityFeed::payload(budgetAlerts($boss)->sole());
    expect($item)->toMatchArray(['title' => 'Call Assistant at 80% of a monthly budget', 'body' => 'Sara Khan (sara@example.test) used $12.00 of $15.00 on live calls this month.', 'read' => false]);
    // It opens the person's page for staff who see customers, Server usage for the others.
    expect(NoticeTargets::forNotification(budgetAlerts($boss)->sole(), $boss))->toEndWith('/admin/customers/'.$person->id)
        ->and(NoticeTargets::forNotification(budgetAlerts($counter)->sole(), $counter))->toBe(ServerUsage::getUrl(panel: 'admin'));
    // In an Urdu console it reads in Urdu, the names and sums isolated; the stored words and the apps stay English.
    app()->setLocale('ur');
    $isolated = fn (string $words): string => "\u{2068}{$words}\u{2069}";
    expect(ActivityFeed::localized(budgetAlerts($boss)->sole()))->toBe([
        'title' => 'کال اسسٹنٹ ماہانہ بجٹ کے '.$isolated('80%').' پر',
        'body' => 'اس مہینے '.$isolated('Sara Khan').' ('.$isolated('sara@example.test').') نے لائیو کالز پر '.$isolated('$15.00').' میں سے '.$isolated('$12.00').' استعمال کیے۔',
    ]);
    app()->setLocale('en');
    // On Activity it reads as the other 80% warnings: an amber tile, not the person's face.
    $this->actingAs($boss, 'web');
    $html = (string) $this->get('/app/activity')->assertOk()->assertSee('Call Assistant at 80% of a monthly budget')->getContent();
    expect($html)->toMatch('#<span class="el-tile el-tile-amber">(?:(?!</span>).)*</span>\s*(?:(?!el-tile).)*?Call Assistant at 80% of a monthly budget#s')
        // On a phone its line wraps rather than cut off the sums at its end.
        ->and($html)->toContain('<span class="el-row-meta el-row-meta-wraps">Sara Khan (sara@example.test) used $12.00 of $15.00 on live calls this month.</span>');
    auth()->logout();

    // More spending, and Practice past 80% of its own $5 the same month: still the one alert.
    budgetAlertSpend($this, $live, 'sug-3', 2.00);
    $live->forceFill(['status' => 'ended', 'ended_at' => now(), 'seconds_used' => 600])->save();
    budgetAlertSpend($this, budgetAlertSession($person, $device->workspace_id, practice: true), 'pq-1', 4.50);
    foreach ([$boss, $billing, $counter] as $staff) {
        expect(budgetAlerts($staff))->toHaveCount(1);
    }

    // A new month starts again from nothing.
    $this->travelTo(now()->addMonthNoOverflow()->startOfMonth()->addDay());
    $next = budgetAlertSession($person, $device->workspace_id);
    budgetAlertSpend($this, $next, 'sug-4', 11.99);
    expect(budgetAlerts($boss))->toHaveCount(1);
    budgetAlertSpend($this, $next, 'sug-5', 0.01);
    expect(budgetAlerts($boss))->toHaveCount(2)->and(budgetAlerts($blind))->toHaveCount(0);
});

it('counts Practice against its own budget, from the server\'s own calls too, and never what is only reserved', function () {
    [$boss] = budgetAlertStaff();
    $device = assistPerson('pro');
    $person = $device->user;
    $person->forceFill(['name' => 'Omar Ali', 'email' => 'omar@example.test'])->save();
    $practice = budgetAlertSession($person, $device->workspace_id, practice: true);
    $budget = app(AssistBudget::class);

    // The report's worst case, reserved: past 80% of Practice's $5, but nothing is spent yet.
    $reservation = $budget->reserve($practice, 'report', 'claude-sonnet-5-5', 450, 'report-1');
    expect($reservation)->not->toBeNull()->and(budgetAlerts($boss))->toHaveCount(0);

    // What it really cost is under 80%: still nothing.
    $budget->settleCall($reservation, 'claude-sonnet-5-5', ['input' => 9000, 'cached' => 0, 'written' => 0, 'output' => 900], 3.90, false, 'done');
    expect(budgetAlerts($boss))->toHaveCount(0);

    // The next call takes it to 80%: told once, about Practice.
    $next = $budget->reserve($practice, 'ask', 'claude-haiku-5-5', 20, 'ask-1');
    $budget->settleCall($next, 'claude-haiku-5-5', ['input' => 900, 'cached' => 0, 'written' => 0, 'output' => 90], 0.10, false, 'done');
    expect(budgetAlerts($boss))->toHaveCount(1)
        ->and(ActivityFeed::payload(budgetAlerts($boss)->sole())['body'])->toBe('Omar Ali (omar@example.test) used $4.00 of $5.00 on Practice this month.');
});

it('tells once even when the cache is emptied (a deploy) or two calls are counted at once', function () {
    [$boss, $billing] = budgetAlertStaff();
    $device = assistPerson('pro');
    $live = budgetAlertSession($device->user, $device->workspace_id);

    budgetAlertSpend($this, $live, 'sug-1', 12.50);
    expect(budgetAlerts($boss))->toHaveCount(1);

    Cache::flush();
    budgetAlertSpend($this, $live, 'sug-2', 0.50);
    // Two requests that both found nothing told yet: the item's key still makes one each.
    Cache::flush();
    app(AssistBudgetAlerts::class)->checkCall('sug-2');
    expect(budgetAlerts($boss))->toHaveCount(1)->and(budgetAlerts($billing))->toHaveCount(1)
        ->and(app(ActivityFeed::class)->once($boss, 'assist_budget', 'assist_budget:'.$device->user_id.':'.now()->format('Y-m'), ActivityFeed::line('x'), ActivityFeed::line('y'), 'heroicon-o-chart-bar'))->toBeFalse();
});

it('tells everyone who is not told yet, also after somebody who is', function () {
    [$boss, $billing, $counter] = budgetAlertStaff();
    $device = assistPerson('pro');
    $live = budgetAlertSession($device->user, $device->workspace_id);
    budgetAlertSpend($this, $live, 'sug-1', 12.50);

    // One of them lost the item (or joined the staff since), and the next call is counted.
    budgetAlerts($billing)->sole()->delete();
    Cache::flush();
    budgetAlertSpend($this, $live, 'sug-2', 0.50);

    foreach ([$boss, $billing, $counter] as $staff) {
        expect(budgetAlerts($staff))->toHaveCount(1);
    }
});

it('tells about a Free person too, on Free\'s own small budget', function () {
    [$boss] = budgetAlertStaff();
    $device = assistPerson('free');
    $live = budgetAlertSession($device->user, $device->workspace_id);

    budgetAlertSpend($this, $live, 'sug-1', 0.19);
    expect(budgetAlerts($boss))->toHaveCount(0);
    budgetAlertSpend($this, $live, 'sug-2', 0.01);
    expect(budgetAlerts($boss))->toHaveCount(1)
        ->and(ActivityFeed::payload(budgetAlerts($boss)->sole())['body'])->toEndWith('used $0.20 of $0.25 on live calls this month.');
});

it('never alerts when there is no budget to measure, and never breaks the usage it follows', function () {
    [$boss] = budgetAlertStaff();
    $device = assistPerson('free');
    // An admin set Free's live budget to nothing; usage that still arrives (a late post) is stored as ever.
    Plan::query()->where('key', 'free')->update(['assist_usd' => 0]);
    $live = budgetAlertSession($device->user, $device->workspace_id);

    budgetAlertSpend($this, $live, 'sug-1', 0.50);
    expect(budgetAlerts($boss))->toHaveCount(0);
});
