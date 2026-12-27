<?php

declare(strict_types=1);

use App\Enums\SessionStatus;
use App\Filament\Admin\Pages\CallChecksPage;
use App\Models\AuditEvent;
use App\Models\Device;
use App\Models\MadadCall;
use App\Models\MadadCheckNumber;
use App\Models\UsageLedgerEntry;
use App\Models\User;
use App\Services\Accounts\WebProof;
use App\Services\Madad\CallNumbers;
use App\Services\Madad\CallTicket;
use App\Services\Madad\CheckSwitches;
use App\Services\SettingsRepository;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| A check that is wrong too often (docs/MADAD_API.md, "MM-07a"): when it goes off, for whom, how the next ticket says so, and
| the super admin's page.
*/

require_once dirname(__DIR__).'/Assist/Support/assist_helpers.php';
require_once __DIR__.'/Support/madad_routes.php';
require_once __DIR__.'/Support/call_tickets.php';

uses(ApiClient::class);

beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2027-03-10 09:00:00', 'UTC')); // a Wednesday
    assistRelaySetUp();
    madadOpen(base_path('routes/madad'));
});

/** What was counted of a check in one week. */
function checkWeek(int $check, int $shown, int $wrong, int $calls, int $weeksAgo = 0, string $language = 'ur'): void
{
    MadadCheckNumber::query()->create(['week' => CallNumbers::week(now()->subWeeks($weeksAgo)), 'language' => $language, 'check' => $check,
        'shown' => $shown, 'wrong' => $wrong, 'calls' => $shown, 'calls_wrong' => $calls]);
}

function caller(): Device
{
    $device = Fx::device();
    callChecksFor($device);

    return $device;
}

/** What the ticket of a new call of [$device] says is off; null when it says nothing. */
function quietIn(Device $device): ?array
{
    callTicketsSetUp();
    $call = Fx::session($device->user, $device, ['status' => SessionStatus::Recording, 'workspace_id' => $device->workspace_id]);
    $ticket = test()->api(Fx::token($device))->postJson("/api/madad/calls/{$call->id}/ticket")->assertOk()->json('token');
    $call->update(['status' => SessionStatus::Completed]); // over, so the next call has its money

    return callClaims($ticket)['quiet'] ?? null;
}

/**
 * What the relay sends about the cards of a call of [$device]: check => [shown, wrong]. A new call, or one more part of [$call].
 *
 * @param  array<int, array{int, int}>  $checks
 */
function relaySays(Device $device, array $checks, int $part = 1, ?string $call = null): string
{
    if ($call === null) {
        $call = Fx::session($device->user, $device, ['workspace_id' => $device->workspace_id])->id;
        MadadCall::query()->create(['capture_session_id' => $call, 'workspace_id' => $device->workspace_id, 'user_id' => $device->user_id, 'tickets' => 1,
            'held_cents' => 0, 'ticket_ends_at' => now()->addMinutes(10)]);
    }
    $rows = array_map(fn (int $check, array $counts): array => ['language' => 'ar-AE', 'check' => $check, 'shown' => $counts[0], 'wrong' => $counts[1]], array_keys($checks), $checks);
    callQuestion('POST', '/api/internal/madad/calls/numbers', (string) json_encode(['call' => $call, 'part' => $part, 'checks' => $rows]))->assertOk()->assertExactJson(['counted' => true]);

    return $call;
}

/** The night after: the rule looks at the counts. */
function checksNight(): void
{
    test()->travelTo(now()->addDay()->startOfDay());
    app(CheckSwitches::class)->look();
    test()->travel(9)->hours();
}

function checksPage(?User $admin = null): Testable
{
    Filament::setCurrentPanel('admin');

    return Livewire::actingAs($admin ?? Fx::user(['is_super_admin' => true]))->test(CallChecksPage::class);
}

it('calls a check wrong too often only when more than 1 in 20 is proven, from five calls', function (int $shown, int $wrong, int $calls, bool $tooOften): void {
    expect(CheckSwitches::tooOftenWrong($shown, $wrong, $calls))->toBe($tooOften);
})->with([
    'nothing shown' => [0, 0, 0, false],
    '1 of 20' => [20, 1, 1, false],
    '4 of 20 is proven, but only four calls say so' => [20, 4, 4, false],
    '4 of 20, all from one call' => [20, 4, 1, false],
    '5 of 20 from five calls' => [20, 5, 5, true],
    '5 of 20, all from one call' => [20, 5, 1, false],
    '5 of 35 is more than 1 in 20, but not proven' => [35, 5, 5, false],
    '16 of 200: 4.6% or more' => [200, 16, 16, false],
    '17 of 200: 5.03% or more' => [200, 17, 17, true],
    'wrong this week, shown the week before' => [3, 5, 5, true],
]);

it('goes off for new people, and stays for everybody who had calls before', function (): void {
    [$old, $new] = [caller(), caller()];
    expect(quietIn($old))->toBeNull();
    checkWeek(4, shown: 20, wrong: 5, calls: 5);
    checkWeek(1, shown: 400, wrong: 3, calls: 3);
    checksNight();

    expect(quietIn($new))->toBe([4])->and(quietIn($old))->toBeNull()
        // Their next call says the same: the first one was after the check went off.
        ->and(quietIn($new))->toBe([4])
        ->and(AuditEvent::query()->where('event', 'settings_changed')->sole()->summary)->toBe('Check 4, That day is a day off, is off for new people: 5 of 20 cards were wrong, in 5 calls or more');
});

it('goes the whole way: from what the relay sends to the next ticket', function (): void {
    $old = caller();
    expect(quietIn($old))->toBeNull();
    // Five people, one call each: check 4 is wrong once in each (5 of 20), check 1 only in the first (1 of 20).
    foreach ([1, 0, 0, 0, 0] as $wrong) {
        relaySays(Fx::device(), [4 => [4, 1], 1 => [4, $wrong]]);
    }
    // One call says of check 2 four times that it is wrong (4 of 20).
    relaySays($old, [2 => [0, 1]], 2, relaySays($old, [2 => [20, 3]]));
    expect(MadadCheckNumber::query()->orderBy('check')->get(['check', 'shown', 'wrong', 'calls_wrong'])->map(fn (MadadCheckNumber $n): array => array_values($n->getAttributes()))->all())
        ->toEqual([[1, 20, 1, 1], [2, 20, 4, 1], [4, 20, 5, 5]]);
    checksNight();

    expect(quietIn(caller()))->toBe([4])->and(quietIn($old))->toBeNull();
});

it('stays on when one person alone says that it is wrong, in six calls over four weeks, every card', function (): void {
    $angry = Fx::device();
    foreach (['2027-02-17' => 2, '2027-02-24' => 1, '2027-03-03' => 1, '2027-03-10' => 2] as $day => $calls) {
        $this->travelTo(Carbon::parse($day.' 09:00:00', 'UTC'));
        for ($i = 0; $i < $calls; $i++) {
            relaySays($angry, [4 => [3, 3]]);
        }
        checksNight();
    }

    expect(MadadCheckNumber::query()->where('week', '>=', '2027-02-15')->get()->reduce(fn (array $sum, MadadCheckNumber $n): array => [$sum[0] + $n->shown, $sum[1] + $n->wrong, $sum[2] + $n->calls_wrong], [0, 0, 0]))->toEqual([18, 18, 4])
        ->and(AuditEvent::query()->where('event', 'settings_changed')->count())->toBe(0)
        ->and(quietIn(caller()))->toBeNull();
});

it('goes off when the fifth person says so, not when the fourth says it once more', function (): void {
    $people = [Fx::device(), Fx::device(), Fx::device(), Fx::device()];
    foreach ([...$people, $people[3], $people[3]] as $device) {
        relaySays($device, [4 => [4, 1]]);
    }
    checksNight();
    expect(quietIn(caller()))->toBeNull();

    relaySays(Fx::device(), [4 => [1, 1]]);
    checksNight();
    expect(quietIn(caller()))->toBe([4]);
});

it('looks at fewer weeks than it needs calls, for a person counts once a week and must never be enough alone', function (): void {
    expect(config('madad.MM-07a.weeks'))->toBeLessThan(config('madad.MM-07a.calls_wrong'));
});

it('knows who had calls before, also when their recordings are gone', function (): void {
    $old = caller();
    quietIn($old);
    UsageLedgerEntry::query()->create(['workspace_id' => $old->workspace_id, 'user_id' => $old->user_id, 'source' => 'server', 'report_id' => 'checks/x/1', 'use_case' => CallTicket::USE_CASE,
        'provider' => 'azure_mai', 'duration_ms' => 0, 'channels' => 1, 'billed_ms' => 0, 'unit_price_usd' => 0, 'cost_usd' => 0, 'billable' => true, 'occurred_at' => now()]);
    checkWeek(4, shown: 20, wrong: 5, calls: 5);
    checksNight();
    // The call's own row outlives the recording; when that is gone too, the paid minutes still say it.
    DB::table('capture_sessions')->where('user_id', $old->user_id)->delete();
    expect(quietIn($old))->toBeNull();
    DB::table('capture_sessions')->where('user_id', $old->user_id)->delete();
    DB::table('madad_calls')->where('user_id', $old->user_id)->delete();

    expect(DB::table('madad_calls')->count())->toBe(0)->and(quietIn($old))->toBeNull();
});

it('looks at this week and the three before it', function (int $weeksAgo, ?array $quiet): void {
    checkWeek(4, shown: 20, wrong: 5, calls: 5, weeksAgo: $weeksAgo);
    checksNight();

    expect(quietIn(caller()))->toBe($quiet);
})->with([[0, [4]], [3, [4]], [4, null]]);

it('adds up the languages and the weeks', function (): void {
    checkWeek(2, shown: 10, wrong: 3, calls: 3, language: 'ur');
    checkWeek(2, shown: 10, wrong: 2, calls: 2, weeksAgo: 1, language: 'ar-AE');
    checksNight();

    expect(quietIn(caller()))->toBe([2]);
});

it('never comes back by itself', function (): void {
    checkWeek(4, shown: 20, wrong: 5, calls: 5);
    checksNight();
    $this->travel(60)->days();
    checkWeek(4, shown: 500, wrong: 0, calls: 0);
    checksNight();

    expect(quietIn(caller()))->toBe([4]);
});

it('is off for everybody at the very next ticket when somebody switches it off, and on again the same way', function (): void {
    $old = caller();
    expect(quietIn($old))->toBeNull();
    $switches = app(CheckSwitches::class);
    $switches->switchOff(6);
    $switches->switchOff(3);
    expect(quietIn($old))->toBe([3, 6])->and(quietIn(caller()))->toBe([3, 6]);

    $switches->switchOn(6);
    expect(quietIn($old))->toBe([3])->and(quietIn(caller()))->toBe([3]);
});

it('stays off for everybody when the rule looks at the moment somebody switches it off', function (): void {
    $old = caller();
    quietIn($old);
    $switches = app(CheckSwitches::class);
    $switches->switchOff(4);
    $this->travel(1)->minutes();
    $switches->switchOff(4, CheckSwitches::BY_RULE, 'too late');

    expect(quietIn($old))->toBe([4])->and($switches->report()[4]['by'])->toBe(CheckSwitches::BY_HAND)
        ->and(AuditEvent::query()->where('event', 'settings_changed')->sole()->summary)->toBe('Check 4, That day is a day off, is off for everybody');
});

it('counts a check anew from the next Monday after somebody switched it on again', function (): void {
    checkWeek(4, shown: 20, wrong: 5, calls: 5);
    checksNight();
    app(CheckSwitches::class)->switchOn(4);
    checksNight();
    expect(quietIn(caller()))->toBeNull();

    $this->travelTo(Carbon::parse('2027-03-16 09:00:00', 'UTC'));
    checkWeek(4, shown: 20, wrong: 5, calls: 5);
    checksNight();
    expect(quietIn(caller()))->toBe([4]);
});

it('looks once a day, at midnight', function (): void {
    $event = collect(app(Schedule::class)->events())->first(fn ($e): bool => $e->description === 'madad-check-switches');

    expect($event)->not->toBeNull()->and($event->expression)->toBe('0 0 * * *');
});

it('shows the nine checks with what was shown, what was wrong, how sure that is and what held them back', function (): void {
    checkWeek(4, shown: 15, wrong: 4, calls: 4, language: 'ar-AE');
    checkWeek(4, shown: 5, wrong: 1, calls: 1, weeksAgo: 1);
    checkWeek(1, shown: 300, wrong: 0, calls: 0);
    foreach ([[4, 'range', 9], [4, 'roughly', 12], [4, 'year', 1], [4, 'not_now', 2], [0, 'two_meanings', 7]] as [$check, $rule, $times]) {
        DB::table('madad_quiet_numbers')->insert(['week' => CallNumbers::week(now()), 'language' => 'ur', 'check' => $check, 'rule' => $rule, 'times' => $times]);
    }
    checksNight();
    $html = (string) preg_replace('/<(script|style)\b.*?<\/\1>/s', '', checksPage()->assertOk()->html());
    // A space before each tag, so the lines of a list do not run together.
    $text = trim((string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(str_replace('<', ' <', $html)))));

    foreach (config('madad.MM-07a.checks') as $name) {
        expect($text)->toContain($name);
    }
    expect($text)->toContain('Wrong in Arabic, Emirates 4 of 15, Urdu 1 of 5')->toContain('in 5 calls or more')->toContain('8.7 to 49.1%')
        ->toContain('said roughly 12 a range 9 not about now 2')->not->toContain('a year 1')
        ->toContain('Off for new people since 11 March 2027')->toContain('0.0 to 1.2%')
        ->toContain('Numbers held back before any check looked at them, most often: two meanings 7.');
});

it('switches a check off and on again on the page, after the code only', function (): void {
    $button = fn (string $name): TestAction => TestAction::make($name)->table('5');
    $admin = Fx::user(['is_super_admin' => true]);
    checksPage($admin)->assertActionHidden($button('on'))->callAction($button('off'))->assertHasActionErrors(['proof' => 'required']);
    expect(app(CheckSwitches::class)->offFor(Fx::user()))->toBe([]);

    WebProof::remember(); // for the person who is signed in, so the page is opened again as the same one
    $page = checksPage($admin)->callAction($button('off'))->assertHasNoActionErrors()->assertNotified('"A promise that was not kept" is off for everybody')
        ->assertActionHidden($button('off'))->assertSee('Off for everybody');
    expect(app(CheckSwitches::class)->offFor(Fx::user()))->toBe([5])
        ->and(AuditEvent::query()->where('event', 'settings_changed')->latest('id')->firstOrFail()->only(['user_id', 'summary']))->toBe(['user_id' => $admin->id, 'summary' => 'Check 5, A promise that was not kept, is off for everybody']);

    $page->callAction($button('on'))->assertHasNoActionErrors()->assertNotified('"A promise that was not kept" is on again')->assertActionHidden($button('on'))->assertDontSee('Off for everybody');
    expect(app(CheckSwitches::class)->offFor(Fx::user()))->toBe([]);
});

it('never switches off that a number was not heard for sure, by nobody and by no rule', function (): void {
    // The recording app makes this card, and no ticket keeps it back: "off" would only be said.
    $switches = app(CheckSwitches::class);
    checkWeek(7, shown: 20, wrong: 20, calls: 20);
    checkWeek(5, shown: 20, wrong: 20, calls: 20);
    checksNight();
    $switches->switchOff(7);
    expect(quietIn(caller()))->toBe([5])->and($switches->report()[7]['off'])->toBeNull()
        ->and(AuditEvent::query()->where('event', 'settings_changed')->pluck('summary')->filter(fn (string $said): bool => str_contains($said, 'Check 7'))->all())->toBe([]);

    // One that was switched off before this rule is on again, and says so.
    app(SettingsRepository::class)->set(CheckSwitches::SETTING, [7 => ['off' => now()->toAtomString(), 'by' => CheckSwitches::BY_HAND]]);
    expect(quietIn(caller()))->toBeNull()->and($switches->report()[7]['off'])->toBeNull();
});

it('has no button to switch that off, and says that it is always on', function (): void {
    checksPage()->assertActionHidden(TestAction::make('off')->table('7'))->assertActionHidden(TestAction::make('on')->table('7'))
        ->assertActionVisible(TestAction::make('off')->table('1'))->assertSee('Always on');
});

it('is for the super admin only, and only while the door is open', function (): void {
    Filament::setCurrentPanel('admin');
    Livewire::actingAs(Fx::user())->test(CallChecksPage::class)->assertForbidden();
    config(['madad.open' => false]);
    Livewire::actingAs(Fx::user(['is_super_admin' => true]))->test(CallChecksPage::class)->assertForbidden();
    expect(CallChecksPage::canAccess())->toBeFalse();
});
