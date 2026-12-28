<?php

declare(strict_types=1);

use App\Filament\Admin\Pages\PageNumbersPage;
use App\Models\ClientAgreement;
use App\Models\ClientAgreementLink;
use App\Models\UsageLedgerEntry;
use App\Models\Workspace;
use App\Services\InterfaceFlags;
use App\Services\Madad\PageLinks;
use App\Services\Madad\PageNumbers;
use App\Services\Madad\PagesAMonth;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/check_world.php';

/*
| Admin › Usage › Pages after a call (AG-14): for each day how many were made, sent, opened and answered, how long the answer took and
| what a page cost. Counts and times only: no name, no words, no price of a page.
*/

beforeEach(function () {
    madadOpen(base_path('routes/madad'));
    madadFlag([InterfaceFlags::MD_PEOPLE, InterfaceFlags::MD_PAGE], true);
    Queue::fake();
    $this->travelTo('2027-01-05 10:00:00');
});

/** A counted call as the numbers see it, with the minutes after it was made. */
function pageNumbersRow(array $w, array $minutes = [], string $made = '2027-01-05 10:00:00'): void
{
    $at = Carbon::parse($made, 'UTC');
    DB::table('madad_pages_made')->insert(['workspace_id' => $w['client']->workspace_id, 'user_id' => $w['user']->id, 'capture_session_id' => (string) Str::ulid(), 'made_at' => $at,
        ...array_map(fn (int $after) => $at->copy()->addMinutes($after), $minutes)]);
}

function pageNumbersPaid(array $w, string $useCase, float $usd, ?string $call = null, string $at = '2027-01-05 10:00:00'): void
{
    UsageLedgerEntry::query()->withoutGlobalScopes()->forceCreate(['workspace_id' => $w['client']->workspace_id, 'user_id' => $w['user']->id, 'capture_session_id' => $call, 'provider' => 'anthropic', 'use_case' => $useCase, 'model' => 'claude-opus-5-5',
        'source' => 'server', 'report_id' => (string) Str::ulid(), 'billable' => false, 'duration_ms' => 0, 'channels' => 1, 'billed_ms' => 0, 'unit_price_usd' => 0, 'cost_usd' => $usd, 'occurred_at' => $at]);
}

/** @return array<string, mixed> the row of [$day] */
function pageNumbersOn(string $day): array
{
    return array_find(app(PageNumbers::class)->days(), fn (array $row): bool => $row['day'] === $day) ?? [];
}

// ---- From the press to the number -------------------------------------------------------------------------------------------------

it('counts a page from Next to the yes of the other person, each step once and with its first time', function () {
    $w = checkWorld([checkLine('l1')]);
    checkNext($w)->assertStatus(303);
    $row = fn (): object => DB::table('madad_pages_made')->sole();
    $page = ClientAgreement::query()->withoutGlobalScopes()->sole();
    expect($row()->page_id)->toBe($page->id)->and($row()->capture_session_id)->toBe($w['session']->id)->and($row()->sent_at)->toBeNull();

    $this->travel(5)->minutes();
    $seen = Str::match('/name="seen" value="([0-9a-f]{64})"/', (string) $this->get("/madad/pages/{$page->id}/send")->assertOk()->getContent());
    $this->post("/madad/pages/{$page->id}/send", ['how' => 'link', 'to' => 'them', 'answers' => ['them'], 'has_lock' => '1', 'language' => 'en', 'message' => '', 'seen' => $seen])->assertRedirect();
    expect($row()->sent_at)->toBe('2027-01-05 10:05:00')->and($row()->opened_at)->toBeNull();
    auth()->logout();

    $token = Str::afterLast((string) app(PageLinks::class)->address(ClientAgreementLink::acrossPeople()->sole()), '/');
    $this->travel(20)->minutes();
    pagePress($token, ['answer' => 'opened']);
    $this->travel(20)->minutes();
    pagePress($token, ['answer' => 'yes', 'name' => 'James Miller'])->assertOk();
    expect($row()->opened_at)->not->toBeNull()->and($row()->yes_at)->toBe('2027-01-05 10:45:00')->and($row()->changes_at)->toBeNull()->and($row()->no_at)->toBeNull();
    // Later presses change no first time, and the numbers stay when the project goes.
    $first = $row();
    $w['client']->forceDelete();
    expect($row())->toEqual($first)
        ->and(pageNumbersOn('2027-01-05'))->toMatchArray(['pages' => 1, 'sent' => 1, 'opened' => 1, 'yes' => 1, 'changes' => 0, 'no' => 0, 'minutes' => 40]);
});

it('never stops a press when it cannot count it', function () {
    $w = pageWorld();
    DB::statement('ALTER TABLE madad_pages_made RENAME TO madad_pages_gone');
    $token = pageLink($w, last4: null);
    pagePress($token, ['answer' => 'no', 'reason' => 'talk first'])->assertOk();
    DB::statement('ALTER TABLE madad_pages_gone RENAME TO madad_pages_made');
    expect(pagePresses($w))->toContain('no');
});

it('gives no page back that has gone to Next', function () {
    $w = checkWorld([checkLine('l1')]);
    checkNext($w)->assertStatus(303);
    app(PagesAMonth::class)->giveBack($w['session']->id);
    expect(DB::table('madad_pages_made')->count())->toBe(1);
});

// ---- The numbers of a day ----------------------------------------------------------------------------------------------------------

it('counts each step on its own day, the newest day first, and takes the middle of the times until the answer', function () {
    $w = readJobFile();
    pageNumbersRow($w, ['sent_at' => 5, 'opened_at' => 10, 'yes_at' => 25], '2027-01-04 10:00:00');
    pageNumbersRow($w, ['sent_at' => 5, 'opened_at' => 10, 'changes_at' => 65, 'yes_at' => 500], '2027-01-04 10:00:00');
    pageNumbersRow($w, ['sent_at' => 5, 'opened_at' => 1450, 'no_at' => 1505], '2027-01-04 10:00:00');
    pageNumbersRow($w, [], '2027-01-05 09:00:00');
    pageNumbersRow($w, [], '2026-12-01 09:00:00'); // too long ago

    $days = app(PageNumbers::class)->days();
    expect($days)->toHaveCount(30)->and($days[0]['day'])->toBe('2027-01-05')->and($days[29]['day'])->toBe('2026-12-07')
        // 20 and 60 minutes: the one in the middle of two is their half.
        ->and(pageNumbersOn('2027-01-04'))->toMatchArray(['pages' => 3, 'sent' => 3, 'opened' => 2, 'yes' => 2, 'changes' => 1, 'no' => 0, 'minutes' => 40])
        ->and(pageNumbersOn('2027-01-05'))->toMatchArray(['pages' => 1, 'sent' => 0, 'opened' => 1, 'yes' => 0, 'no' => 1, 'minutes' => 1500])
        ->and(app(PageNumbers::class)->total())->toMatchArray(['pages' => 4, 'sent' => 3, 'opened' => 3, 'yes' => 2, 'changes' => 1, 'no' => 1, 'minutes' => 60]);
});

it('says what a page cost, and the reading of its call beside it', function () {
    $w = checkWorld([checkLine('l1')]);
    app(PagesAMonth::class)->take($w['session']->id, $w['user'], (int) $w['client']->workspace_id);
    pageNumbersRow($w);
    foreach (['client_page_write' => 0.07, 'client_page_check' => 0.11, 'client_page_voice' => 0.02] as $useCase => $usd) {
        pageNumbersPaid($w, $useCase, $usd, $w['session']->id);
    }
    pageNumbersPaid($w, 'client_call_facts', 0.14, $w['session']->id);
    pageNumbersPaid($w, 'client_call_facts', 5.0); // a call without a page
    pageNumbersPaid($w, 'client_ask', 5.0, $w['session']->id); // something else
    $day = pageNumbersOn('2027-01-05');
    expect(round($day['cents_a_page'], 4))->toBe(10.0)->and(round($day['reading_cents'], 4))->toBe(14.0)
        ->and(pageNumbersOn('2027-01-04')['cents_a_page'])->toBeNull();
});

it('puts the cost of a page on the day it was made, also when it was paid after midnight', function () {
    $w = checkWorld([checkLine('l1')]);
    $made = function (string $at) use ($w): string {
        $call = readJobCall($w)['session']->id;
        DB::table('madad_pages_made')->insert(['workspace_id' => $w['client']->workspace_id, 'user_id' => $w['user']->id, 'capture_session_id' => $call, 'made_at' => $at]);

        return $call;
    };
    $late = $made('2027-01-03 23:58:00');
    pageNumbersPaid($w, 'client_page_write', 0.07, $late, '2027-01-03 23:59:00');
    pageNumbersPaid($w, 'client_page_check', 0.11, $late, '2027-01-04 00:01:00');
    pageNumbersPaid($w, 'client_page_write', 0.06, $made('2027-01-04 10:00:00'), '2027-01-04 10:01:00');
    pageNumbersPaid($w, 'client_page_write', 0.04, readJobCall($w)['session']->id, '2027-01-04 11:00:00'); // a try that gave no page
    pageNumbersPaid($w, 'client_page_voice', 0.5, $made('2026-11-20 10:00:00'), '2027-01-04 12:00:00'); // its page is too long ago
    expect(round(pageNumbersOn('2027-01-03')['cents_a_page'], 4))->toBe(18.0)->and(round(pageNumbersOn('2027-01-04')['cents_a_page'], 4))->toBe(10.0)
        ->and(round(app(PageNumbers::class)->total()['cents_a_page'], 4))->toBe(14.0);
});

it('leaves our own test accounts out', function () {
    $w = readJobFile();
    pageNumbersRow($w, ['sent_at' => 1]);
    pageNumbersPaid($w, 'client_page_write', 0.5);
    Workspace::query()->whereKey($w['client']->workspace_id)->update(['is_test' => true]);
    expect(app(PageNumbers::class)->total())->toMatchArray(['pages' => 0, 'sent' => 0, 'cents_a_page' => null]);
});

// ---- The screen ---------------------------------------------------------------------------------------------------------------------

it('shows the days to the super admin only, with nothing of anybody', function () {
    $w = checkWorld([checkLine('l1')]);
    checkNext($w)->assertStatus(303);
    $w['client']->forceFill(['name' => 'Marked Trading'])->save();
    pageNumbersRow($w, ['sent_at' => 5, 'opened_at' => 10, 'yes_at' => 130]);
    pageNumbersPaid($w, 'client_page_write', 0.182);
    Filament::setCurrentPanel('admin');
    $html = Livewire::actingAs(Fx::user(['is_super_admin' => true]))->test(PageNumbersPage::class)->assertOk()->assertSee('Tue 5 Jan')->assertSee('2 h 5 min')->assertSee('9.1 ¢')->html();
    foreach (['Marked Trading', 'James', 'Miller', 'Website', '5,000', $w['user']->name, $w['user']->email, $w['session']->id] as $word) {
        expect($html)->not->toContain($word);
    }
    foreach ([[], ['is_super_admin' => true, 'suspended_at' => now()]] as $no) {
        $this->actingAs(Fx::user($no));
        expect(PageNumbersPage::canAccess())->toBeFalse();
    }
    $this->actingAs(Fx::user(['is_super_admin' => true]));
    config(['madad.open' => false]);
    expect(PageNumbersPage::canAccess())->toBeFalse();
});

it('says so when there is nothing yet', function () {
    Filament::setCurrentPanel('admin');
    Livewire::actingAs(Fx::user(['is_super_admin' => true]))->test(PageNumbersPage::class)->assertOk()->assertSee('No page was made in the last 30 days.');
});
