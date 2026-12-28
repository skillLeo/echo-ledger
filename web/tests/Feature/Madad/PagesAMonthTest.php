<?php

declare(strict_types=1);

use App\Filament\Admin\Pages\Plans;
use App\Filament\Resources\CaptureSessions\Pages\ViewCaptureSession;
use App\Jobs\MakePageDraftJob;
use App\Models\ClientAgreement;
use App\Models\ClientAgreementLink;
use App\Models\ClientFact;
use App\Models\ClientPageDraft;
use App\Models\Plan;
use App\Models\User;
use App\Models\Workspace;
use App\Services\CredentialVault;
use App\Services\InterfaceFlags;
use App\Services\Madad\Agreed\Draft\OtherWords;
use App\Services\Madad\Agreed\Draft\PageMaker;
use App\Services\Madad\Agreed\Draft\PageWriter;
use App\Services\Madad\Agreed\Draft\SecondReader;
use App\Services\Madad\Checking\CheckPage;
use App\Services\Madad\Checking\CheckWords;
use App\Services\Madad\Checking\HeardSoFar;
use App\Services\Madad\PageLinks;
use App\Services\Madad\PagesAMonth;
use App\Services\Madad\ProjectFacts;
use App\Services\Madad\Reading\Claims;
use App\Services\Madad\Reading\FactModel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/check_world.php';
require_once __DIR__.'/Support/other_words.php';

/*
| How many pages after a call a plan has in a month (AG-14). One for each call, whatever happens with it later. The owner reads it
| before anything is made; with none left the notes can still be copied, and what is out goes on. The other person never reads of it.
*/

beforeEach(function () {
    madadOpen(base_path('routes/madad'));
    madadFlag([InterfaceFlags::MD_PEOPLE, InterfaceFlags::MD_PAGE], true);
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    app()->instance(FactModel::class, new ReadCallJobModel);
    app()->instance(PageWriter::class, new PretendPageWriter);
    app()->instance(SecondReader::class, new PretendSecondReader);
    app()->instance(OtherWords::class, new PretendOtherWords);
    Queue::fake();
    $this->travelTo('2027-01-05 10:00:00');
});

/** The plan of this workspace gives [$pages] a month; null: no limit is set. */
function monthOf(array $w, ?int $pages): void
{
    Plan::query()->whereKey(Workspace::query()->whereKey($w['client']->workspace_id)->value('plan_id'))->update(['pages_a_month' => $pages]);
    app()->forgetScopedInstances();
}

/** One more call of the same file, two minutes old. */
function monthCall(array $w, array $said = DRAFT_CALL): array
{
    $w = readJobCall($w, $said, ['caller_name' => 'James Miller', 'caller_source' => 'phone']);

    return [...$w, 'at' => '/madad/calls/'.$w['session']->id.'/page'];
}

function monthUsed(): int
{
    return DB::table('madad_pages_made')->count();
}

function monthWant(array $w): TestResponse
{
    return test()->actingAs($w['user'])->post($w['at'].'/want');
}

// ---- As shipped -----------------------------------------------------------------------------------------------------------

it('has no limit until somebody sets one, and says nothing about it', function () {
    expect(Plan::query()->whereNotNull('pages_a_month')->count())->toBe(0);
    $w = monthCall(readJobFile());
    $this->actingAs($w['user'])->get($w['at'])->assertOk()->assertSee('Prepare the page')->assertDontSee('this month');
    monthWant($w)->assertRedirect($w['at']);
    expect(draftRow($w)->state)->toBe('waiting')->and(monthUsed())->toBe(1);
    $this->get($w['at'])->assertOk()->assertDontSee('this month');
});

// ---- One for each call -----------------------------------------------------------------------------------------------------

it('counts a call once: not its versions, a second try, other words of the call or its page made again', function () {
    $w = monthCall(readJobFile());
    monthOf($w, 1);
    monthWant($w)->assertRedirect($w['at']);
    monthWant($w)->assertRedirect($w['at']); // the same press again
    draftRun();
    $w['draft'] = draftRow($w);
    expect($w['draft']->state)->toBe('ready')->and(monthUsed())->toBe(1);

    // "Next", then another line and "Next" again: two pages in the table of agreements, one call.
    foreach (['Deposit', 'Hosting'] as $n => $thing) {
        checkPress($w, 'add', 'new', ['group' => 'price_dates', 'words' => ['en' => $thing], 'money' => '900', 'unit' => 'SAR'])->assertStatus(303);
        checkNext($w)->assertStatus(303);
        expect(checkPages())->toBe($n + 1)->and(monthUsed())->toBe(1);
    }
    // It did not work out later and is asked for once more.
    $w['draft']->forceFill(['state' => 'failed', 'reason' => 'busy'])->save();
    monthWant($w)->assertRedirect($w['at']);
    expect(draftRow($w)->state)->toBe('waiting')->and(monthUsed())->toBe(1);
});

it('gives a page back on which nothing stands', function (Closure $break, string $state) {
    $file = readJobFile();
    $w = monthCall($file, [['Me', 'Hello, how are you?'], ['Client', 'Fine, thank you.']]);
    monthOf($w, 1);
    $break();
    monthWant($w);
    expect(monthUsed())->toBe(1); // held while it is made, so two calls never take the last one
    draftRun();
    expect(draftRow($w)->state)->toBe($state)->and(draftRow($w)->body['lines'] ?? [])->toBe([])->and(monthUsed())->toBe(0);
    // The next call has its page.
    $next = monthCall($file);
    monthWant($next);
    expect(draftRow($next)?->state)->toBe('waiting');
})->with([
    'nothing was found in the call' => [fn () => null, 'ready'],
    'it could not be made' => [fn () => app()->instance(FactModel::class, new class implements FactModel
    {
        public function read(string $source, array $lines, array $topics, Closure $pay): Claims
        {
            throw new RuntimeException('broken');
        }

        public function version(): string
        {
            return 'p-test';
        }
    }), 'failed'],
]);

it('counts a page the owner wrote alone, and never refuses it at the end', function () {
    $file = readJobFile();
    $w = monthCall($file, [['Me', 'Hello, how are you?'], ['Client', 'Fine, thank you.']]);
    monthOf($w, 1);
    monthWant($w);
    draftRun();
    $other = monthCall($file);
    monthWant($other);
    expect(monthUsed())->toBe(1); // the last one went to the other call
    $w['draft'] = draftRow($w);
    checkPress($w, 'add', 'new', ['group' => 'price_dates', 'words' => ['en' => 'Website'], 'money' => '5000', 'unit' => 'SAR'])->assertStatus(303);
    checkNext($w)->assertStatus(303);
    expect(checkPages())->toBe(1)->and(monthUsed())->toBe(2);
    $this->get($other['at'])->assertSee('1 of 1 pages of this month are used.');
});

it('never gives a page back that went to Next, also when it is made again and fails', function () {
    $w = monthCall(readJobFile());
    monthOf($w, 1);
    monthWant($w);
    draftRun();
    $w['draft'] = draftRow($w);
    checkPress($w, 'add', 'new', ['group' => 'price_dates', 'words' => ['en' => 'Hosting'], 'money' => '900', 'unit' => 'SAR'])->assertStatus(303);
    checkNext($w)->assertStatus(303);
    $w['draft']->forceFill(['state' => 'failed', 'body' => null])->save();
    monthWant($w);
    app(PageMaker::class)->gaveUp($w['draft']->id);
    expect(draftRow($w)->state)->toBe('failed')->and(monthUsed())->toBe(1);
});

it('makes a page that was given back only again while one is left', function () {
    $file = readJobFile();
    $w = monthCall($file);
    monthOf($w, 1);
    monthWant($w);
    draftRun();
    // Ready with nothing on it, and given back. Another call takes the last one, then the owner names the other voice of the first.
    draftRow($w)->forceFill(['body' => ['lines' => [], 'left_out' => [], 'not_said' => [], 'now' => ['none', ''], 'changed' => []]])->save();
    app(PagesAMonth::class)->giveBack($w['session']->id);
    monthWant(monthCall($file));
    draftRow($w)->forceFill(['state' => 'waiting', 'body' => null, 'wanted_at' => now()])->save();
    $paid = draftPaid($w);
    MakePageDraftJob::dispatch(draftRow($w)->id);
    draftRun();
    expect(draftRow($w)->only(['state', 'reason']))->toBe(['state' => 'failed', 'reason' => 'month'])->and(draftPaid($w))->toBe($paid)->and(monthUsed())->toBe(1);
    $this->actingAs($w['user'])->get($w['at'])->assertOk()->assertSee('No page is left this month')->assertSee('Copy the notes');
});

it('gives nothing back when a call is deleted, and nothing of the call stays in the count', function () {
    $w = monthCall(readJobFile());
    monthOf($w, 1);
    monthWant($w);
    draftRun();
    $w['session']->forceDelete();
    expect(ClientPageDraft::query()->withoutGlobalScopes()->count())->toBe(0)->and(monthUsed())->toBe(1);
    $row = (array) DB::table('madad_pages_made')->first();
    expect(json_encode($row))->not->toContain('James')->not->toContain('Website');
    $next = monthCall($w);
    monthWant($next);
    expect(draftRow($next))->toBeNull();
});

it('counts for everybody in the workspace together, and for no other workspace', function () {
    $w = monthCall(readJobFile());
    monthOf($w, 1);
    monthWant($w);
    $elsewhere = monthCall(readJobFile());
    monthOf($elsewhere, 1);
    $colleague = User::factory()->create();
    $colleague->workspaces()->attach($w['client']->workspace_id, ['role' => 'member']);
    $month = app(PagesAMonth::class)->of('01KDE0000000000000000000AA', $colleague, (int) $w['client']->workspace_id);
    expect($month['used'])->toBe(1)->and($month['is_full'])->toBeTrue();
    monthWant($elsewhere);
    expect(draftRow($elsewhere)?->state)->toBe('waiting');
});

it('begins again with the next month', function () {
    $file = readJobFile();
    $w = monthCall($file);
    monthOf($w, 1);
    monthWant($w);
    $next = monthCall($file);
    monthWant($next);
    expect(draftRow($next))->toBeNull();
    $this->travelTo('2027-02-01 10:00:00');
    monthWant($next);
    expect(draftRow($next)?->state)->toBe('waiting');
});

// ---- The owner reads it before ----------------------------------------------------------------------------------------------

it('says how many are left before the page is made, and while it is there', function () {
    $file = readJobFile();
    $w = monthCall($file);
    monthOf($w, 3);
    $this->actingAs($w['user'])->get($w['at'])->assertOk()->assertSee('0 of 3 pages of this month are used.')->assertSee('This call takes one.')->assertSee('Prepare the page');
    monthWant($w);
    $this->get($w['at'])->assertSee('1 of 3 pages of this month are used.')->assertDontSee('This call takes one.');
    draftRun();
    $this->get($w['at'])->assertSee('What now?')->assertSee('1 of 3 pages of this month are used.');
});

it('shows the notes to copy when no page is left, and makes, reads and pays nothing', function () {
    $file = readJobFile();
    $w = monthCall($file);
    monthOf($w, 0);
    factsFact($w, ['quote' => 'The website is five thousand riyals', 'status' => 'offered', 'kind' => 'price', 'said_by' => 'me', 'capture_session_id' => $w['session']->id, 'transcript_id' => $w['transcript']->id, 'start_ms' => 61_000]);
    factsFact($w, ['quote' => str_repeat('I will send all the photos ', 12), 'status' => 'said', 'kind' => 'promise', 'said_by' => 'them', 'capture_session_id' => $w['session']->id, 'transcript_id' => $w['transcript']->id, 'start_ms' => 72_000]);

    $page = $this->actingAs($w['user'])->get($w['at'])->assertOk()->assertDontSee('Prepare the page')->assertSee('Copy the notes');
    $notes = html_entity_decode((string) preg_replace('/.*<textarea[^>]*id="notes"[^>]*>(.*?)<\/textarea>.*/s', '$1', (string) $page->getContent()));
    expect($notes)->toContain('1:01 · You: The website is five thousand riyals')->toContain('1:12 · James Miller: '.trim(str_repeat('I will send all the photos ', 12)));

    monthWant($w)->assertRedirect($w['at']);
    $this->withHeaders(['Accept' => 'application/json'])->post($w['at'].'/want')->assertOk()->assertJson(['open' => $w['at']]);
    draftRun();
    expect(draftRow($w))->toBeNull()->and(monthUsed())->toBe(0)->and(draftPaid($w))->toBe([]);
});

it('marks the price that does not fit to another in the notes, and leaves none of the two out', function () {
    $w = monthCall(readJobFile());
    monthOf($w, 0);
    $said = fn (string $quote, string $by, int $at, array $more = []) => factsFact($w, ['quote' => $quote, 'status' => 'offered', 'kind' => 'price', 'said_by' => $by, 'capture_session_id' => $w['session']->id, 'transcript_id' => $w['transcript']->id, 'start_ms' => $at, ...$more]);
    $said('The website is five thousand riyals', 'me', 61_000);
    $said('The website is four thousand riyals', 'them', 72_000, ['proof_state' => 'changed']);
    $said('The app is nine hundred riyals', 'me', 80_000, ['second' => ['500']]);
    foreach (['date', 'promise'] as $kind) { // Two facts in one sentence are one line.
        $said('I pay on Monday', 'them', 90_000, ['kind' => $kind, 'status' => 'said', 'value' => null]);
    }
    $page = (string) $this->actingAs($w['user'])->get($w['at'])->assertOk()->getContent();
    $lines = explode("\n", html_entity_decode((string) preg_replace('/.*<textarea[^>]*id="notes"[^>]*>(.*?)<\/textarea>.*/s', '$1', $page)));
    $mark = ' (not sure: another price was heard too, check it)';
    expect($lines)->toContain('1:01 · You: The website is five thousand riyals', '1:12 · James Miller: The website is four thousand riyals'.$mark, '1:20 · You: The app is nine hundred riyals'.$mark)
        ->and(array_count_values($lines)['1:30 · James Miller: I pay on Monday'])->toBe(1)->and(end($lines))->toStartWith('These are notes, not every word.');
});

it('keeps to what the owner said about a fact in the notes', function () {
    $w = monthCall(readJobFile());
    monthOf($w, 0);
    $door = ProjectFacts::of($w['client']->id, (int) $w['client']->workspace_id, (int) $w['user']->id);
    $said = fn (string $quote, int $at, array $more = []) => factsFact($w, ['quote' => $quote, 'status' => 'offered', 'kind' => 'price', 'capture_session_id' => $w['session']->id, 'transcript_id' => $w['transcript']->id, 'start_ms' => $at, ...$more])->id;
    $sar = fn (int $sum): array => ['kind' => 'amount', 'value' => $sum, 'unit' => 'SAR'];
    $fixed = $said('The website is five thousand riyals', 61_000, ['topic_id' => factsTopic($w)->id]);
    $twice = $said('The logo is one thousand riyals', 62_000, ['topic_id' => factsTopic($w, 'logo-price', name: 'Logo')->id]);
    $gone = $said('My dog is called Rex', 63_000, ['kind' => 'promise', 'status' => 'said', 'value' => null]);
    $shop = factsTopic($w, 'shop-price', name: 'Shop')->id;
    $old = $said('The shop is seven hundred riyals', 64_000, ['topic_id' => $shop, 'status' => 'accepted', 'closed_by' => null, 'value' => $sar(700)]);
    $right = $said('The shop is six hundred riyals', 65_000, ['topic_id' => $shop, 'value' => $sar(600), 'second' => ['900']]);
    $door->fix($fixed, '4,000 SAR', $sar(4000));
    $door->fix((string) $door->fix($twice, '1,100 SAR', $sar(1100)), '1,200 SAR', $sar(1200));
    $door->notImportant($gone);
    $door->choose($shop, $right);

    $page = (string) $this->actingAs($w['user'])->get($w['at'])->assertOk()->getContent();
    $lines = explode("\n", html_entity_decode((string) preg_replace('/.*<textarea[^>]*id="notes"[^>]*>(.*?)<\/textarea>.*/s', '$1', $page)));
    // The owner looked at all of it, so nothing says that they did not.
    expect(array_slice($lines, 1, -2))->toBe(['This was said in this call. What holds today stands on the project page.', '',
        '1:01 · You: The website is five thousand riyals (you corrected this to: 4,000 SAR)', '1:02 · You: The logo is one thousand riyals (you corrected this to: 1,200 SAR)',
        '1:04 · You: The shop is seven hundred riyals', '1:05 · You: The shop is six hundred riyals']);
    // While a page is made, only what stands as it was said.
    expect(array_column(HeardSoFar::of(CheckPage::of($w['session']->id, $w['user'], (int) $w['client']->workspace_id))['lines'], 'words'))->toBe(['The shop is six hundred riyals']);
});

it('says once where the prices of today stand, and of no line in the notes that it holds or not', function () {
    $file = readJobFile();
    [$w, $later] = [monthCall($file), monthCall($file)];
    monthOf($w, 0);
    $door = ProjectFacts::of($w['client']->id, (int) $w['client']->workspace_id, (int) $w['user']->id);
    $said = fn (array $call, string $topic, string $quote, int $sum, int $at, array $more = []) => factsFact($call, ['quote' => $quote, 'topic_id' => $topic, 'status' => 'accepted', 'closed_by' => null, 'value' => ['kind' => 'amount', 'value' => $sum, 'unit' => 'SAR'],
        'capture_session_id' => $call['session']->id, 'transcript_id' => $call['transcript']->id, 'start_ms' => $at, 'happened_at' => now()->subHours(2)->addMilliseconds($at), ...$more])->id;
    $next = ['happened_at' => now()->subMinute()];
    [$web, $app, $logo, $shop, $tax, $cards] = array_map(fn (string $slug): string => factsTopic($w, $slug, name: ucfirst($slug))->id, ['website', 'app', 'logo', 'shop', 'tax', 'cards']);
    // The next call says yes to the same five thousand, to another price of the app, and calls the logo off.
    $door->confirm($said($w, $web, 'The website is five thousand riyals', 5000, 61_000));
    $door->confirm($said($later, $web, 'Yes, five thousand', 5000, 1_000, $next));
    $door->confirm($said($w, $app, 'The app is nine hundred riyals', 900, 62_000));
    $door->confirm($said($later, $app, 'Then eight hundred', 800, 2_000, $next));
    $said($w, $logo, 'The logo is one hundred riyals', 100, 63_000, ['status' => 'agreed', 'closed_by' => 'read_back']);
    $door->addFact([...ClientFact::query()->findOrFail($said($later, $logo, 'No logo for one hundred', 100, 3_000, $next))->only(['topic_id', 'kind', 'value', 'said_by', 'source_type', 'capture_session_id', 'transcript_id', 'happened_at', 'made_by', 'language', 'reader', 'answer', 'speaker', 'segment_index', 'quote_start', 'quote_end']),
        'quote' => 'We do not need the logo', 'start_ms' => 4_000, 'end_ms' => 5_000, 'status' => 'cancelled', 'closed_by' => 'read_back']);
    // Two times the same price and one other in one call, and the owner picks the second.
    $said($w, $shop, 'The shop is seven hundred riyals', 700, 64_000);
    $pick = $said($w, $shop, 'As I said, seven hundred for the shop', 700, 65_000);
    $said($w, $shop, 'Or six hundred for the shop', 600, 66_000);
    $door->choose($shop, $pick);
    // The same sum, but the tax is not in it any more; and an offer that the next call names and takes back.
    $door->confirm($said($w, $tax, 'Two thousand, tax included', 2000, 67_000));
    $door->confirm($said($later, $tax, 'Two thousand plus tax', 2000, 5_000, $next));
    $door->confirm($said($w, $cards, 'The cards are ninety riyals', 90, 68_000, ['status' => 'offered']));
    $door->confirm($said($later, $cards, 'Eighty, not ninety', 80, 6_000, [...$next, 'second' => ['90']]));

    $page = (string) $this->actingAs($w['user'])->get($w['at'])->assertOk()->getContent();
    $lines = explode("\n", html_entity_decode((string) preg_replace('/.*<textarea[^>]*id="notes"[^>]*>(.*?)<\/textarea>.*/s', '$1', $page)));
    // What holds today is told by the project page alone: a mark here would be wrong as soon as another call changes it.
    expect(array_slice($lines, 1, -2))->toBe(['This was said in this call. What holds today stands on the project page.', '',
        '1:01 · You: The website is five thousand riyals', '1:02 · You: The app is nine hundred riyals', '1:03 · You: The logo is one hundred riyals',
        '1:04 · You: The shop is seven hundred riyals', '1:05 · You: As I said, seven hundred for the shop', '1:06 · You: Or six hundred for the shop',
        '1:07 · You: Two thousand, tax included', '1:08 · You: The cards are ninety riyals']);
});

it('says that nobody has checked what was heard, while the page is made and in the notes, until somebody has', function () {
    $w = monthCall(readJobFile());
    $fact = factsFact($w, ['quote' => 'The website is five thousand riyals', 'status' => 'offered', 'topic_id' => factsTopic($w)->id, 'capture_session_id' => $w['session']->id, 'transcript_id' => $w['transcript']->id, 'start_ms' => 61_000]);
    monthWant($w);
    $not = 'Madad heard this. You have not checked all of it yet.';
    $see = fn (): TestResponse => $this->actingAs($w['user'])->get($w['at'])->assertOk()->assertSee('The website is five thousand riyals');
    $see()->assertSee('Heard so far')->assertSee($not);
    ProjectFacts::of($w['client']->id, (int) $w['client']->workspace_id, (int) $w['user']->id)->confirm($fact->id);
    $see()->assertSee('Heard so far')->assertDontSee($not);
    draftRow($w)->delete();
    DB::table('madad_pages_made')->delete();
    monthOf($w, 0);
    $see()->assertSee('Copy the notes')->assertDontSee($not);
    $fact->refresh()->update(['verdict' => null, 'confirmed_at' => null]);
    $see()->assertSee('Copy the notes')->assertSee($not);
});

it('says so in the notes too when a later call took the place of what nobody has checked, and asks nothing about what was picked in this one', function (string $press) {
    $file = readJobFile();
    [$w, $later] = [monthCall($file), monthCall($file)];
    monthOf($w, 0);
    $door = ProjectFacts::of($w['client']->id, (int) $w['client']->workspace_id, (int) $w['user']->id);
    $said = fn (array $call, string $topic, string $quote, int $sum, int $at, array $more = []) => factsFact($call, ['quote' => $quote, 'topic_id' => $topic, 'status' => 'accepted', 'closed_by' => null, 'value' => ['kind' => 'amount', 'value' => $sum, 'unit' => 'SAR'],
        'capture_session_id' => $call['session']->id, 'transcript_id' => $call['transcript']->id, 'start_ms' => $at, 'happened_at' => now()->subHours(2)->addMilliseconds($at), ...$more])->id;
    [$app, $shop] = [factsTopic($w, 'app', name: 'App')->id, factsTopic($w, 'shop', name: 'Shop')->id];
    $lines = function () use ($w): array {
        $page = (string) $this->actingAs($w['user'])->get($w['at'])->assertOk()->getContent();

        return array_slice(explode("\n", html_entity_decode((string) preg_replace('/.*<textarea[^>]*id="notes"[^>]*>(.*?)<\/textarea>.*/s', '$1', $page))), 1, -2);
    };
    // Two prices for the shop in this call, one of them in doubt: the owner picks the other one, so both are answered.
    $pick = $said($w, $shop, 'The shop is nine hundred riyals', 900, 61_000);
    $said($w, $shop, 'Or eight hundred for the shop', 800, 62_000, ['proof_state' => 'changed']);
    $door->choose($shop, $pick);
    $today = 'This was said in this call. What holds today stands on the project page.';
    $both = ['1:01 · You: The shop is nine hundred riyals', '1:02 · You: Or eight hundred for the shop'];
    expect($lines())->toBe([$today, '', ...$both]);

    // The app was never looked at in this call, and the owner says yes to what the next one says.
    $said($w, $app, 'The app is nine hundred riyals', 900, 63_000);
    $new = $said($later, $app, 'Then eight hundred', 800, 2_000, ['happened_at' => now()->subMinute()]);
    $press === 'confirm' ? $door->confirm($new) : $door->choose($app, $new);
    expect($lines())->toBe([$today, 'Madad heard this. You have not checked all of it yet.', '', ...$both, '1:03 · You: The app is nine hundred riyals']);
})->with(['confirm', 'choose']);

it('says nothing of a full month once pages are there again', function () {
    $file = readJobFile();
    $w = monthCall($file);
    monthWant($w);
    draftRow($w)->forceFill(['state' => 'failed', 'reason' => 'month', 'body' => null])->save();
    DB::table('madad_pages_made')->delete();
    monthOf($w, 1);
    $this->actingAs($w['user'])->get($w['at'])->assertOk()->assertDontSee('No page is left this month')->assertDontSee('The page is not ready')
        ->assertSee('0 of 1 pages of this month are used.')->assertSee('Prepare the page');
    monthWant($w)->assertStatus(303);
    draftRun();
    expect(draftRow($w)->state)->toBe('ready')->and(monthUsed())->toBe(1);
});

it('offers no other try that would do nothing, and says why', function () {
    $w = monthCall(readJobFile());
    monthWant($w);
    draftRun();
    draftRow($w)->forceFill(['state' => 'failed', 'reason' => 'words'])->save();
    $this->actingAs($w['user'])->get($w['at'])->assertOk()->assertSee('Try again');
    // A page from before there was a count: it has lines, and none is left for another try.
    DB::table('madad_pages_made')->delete();
    monthOf($w, 0);
    $this->get($w['at'])->assertOk()->assertDontSee('Try again')->assertSee('Your plan has no pages after a call')->assertSee('Summary to confirm');
});

it('leads from the recording to that screen too, and not to a wrong reason', function () {
    $w = monthCall(readJobFile());
    monthOf($w, 0);
    filament()->setCurrentPanel('app');
    $this->actingAs($w['user']);
    Livewire::test(ViewCaptureSession::class, ['record' => $w['session']->id])->callAction('sendSummary')->assertRedirect($w['at']);
    expect(draftRow($w))->toBeNull();
});

it('still says that no page can be made when that is the reason', function () {
    $w = monthCall(readJobFile());
    monthOf($w, 0);
    $w['client']->forceFill(['ai_notes' => false])->save();
    monthWant($w)->assertStatus(422)->assertSee('A page cannot be made for this call now.');
});

it('offers no second try that would be refused', function () {
    $file = readJobFile();
    $w = checkWorld([], row: ['state' => 'failed', 'reason' => 'busy', 'body' => null]);
    monthOf($w, 0);
    $this->actingAs($w['user'])->get($w['at'])->assertOk()->assertDontSee('Try again')->assertSee('Copy the notes');
});

it('has its words in the three languages', function (string $language) {
    $w = monthCall(readJobFile());
    monthOf($w, 0);
    $says = CheckWords::say($language, 'month_none');
    expect($language === 'en' || $says !== CheckWords::say('en', 'month_none'))->toBeTrue();
    $this->actingAs($w['user'])->get($w['at'].'?lang='.$language)->assertOk()->assertSee($says)->assertSee('dir="'.($language === 'en' ? 'ltr' : 'rtl').'"', false);
})->with(['en', 'ar', 'ur']);

// ---- What is out goes on ------------------------------------------------------------------------------------------------------

it('lets a page that is there be checked, sent and answered with none left, and the other person reads nothing of it', function () {
    $w = checkWorld([checkLine('l1')]);
    app(PagesAMonth::class)->take($w['session']->id, $w['user'], (int) $w['client']->workspace_id);
    monthOf($w, 0);
    $this->actingAs($w['user'])->get($w['at'])->assertOk()->assertSee('Summary to confirm');
    checkOpen($w)->assertOk();
    checkNext($w)->assertStatus(303);
    $page = ClientAgreement::query()->withoutGlobalScopes()->sole();
    $seen = Str::match('/name="seen" value="([0-9a-f]{64})"/', (string) $this->get("/madad/pages/{$page->id}/send")->assertOk()->getContent());
    $this->post("/madad/pages/{$page->id}/send", ['how' => 'link', 'to' => 'them', 'answers' => ['them'], 'has_lock' => '1', 'language' => 'en', 'message' => '', 'seen' => $seen])->assertRedirect();
    $address = (string) app(PageLinks::class)->address(ClientAgreementLink::acrossPeople()->sole());
    auth()->logout();
    $theirs = $this->get($address)->assertOk()->assertSee('Website');
    foreach (['this month', 'limit', 'pages', 'plan'] as $word) {
        expect(strtolower(strip_tags((string) preg_replace('/<(style|script).*?<\/\1>/s', '', (string) $theirs->getContent()))))->not->toContain($word);
    }
});

// ---- Admin › Plans ----------------------------------------------------------------------------------------------------------------

it('is set for each plan in Admin, and stays when Madad is shut', function () {
    $this->provesOnSignIn = true; // Confirm it's you
    $this->actingAs(Fx::superAdmin(), 'web');
    filament()->setCurrentPanel('admin');
    $plan = Plan::query()->where('key', 'pro')->firstOrFail();
    $save = fn (array $with) => Livewire::test(Plans::class)->callTableAction('edit', $plan, $with)->assertHasNoTableActionErrors();
    $save(['pages_a_month' => 30]);
    expect($plan->refresh()->pages_a_month)->toBe(30);
    $save(['pages_a_month' => null]);
    expect($plan->refresh()->pages_a_month)->toBeNull();
    $save(['pages_a_month' => 0]);
    config(['madad.open' => false]);
    Livewire::test(Plans::class)->mountTableAction('edit', $plan)->assertDontSee('Pages after a call');
    $save(['name' => 'Pro']);
    expect($plan->refresh()->pages_a_month)->toBe(0);
});

it('does not hold the super admin, unless they look at it as a plan', function () {
    $w = monthCall(readJobFile());
    monthOf($w, 0);
    $w['user']->forceFill(['is_super_admin' => true])->save();
    monthWant($w);
    expect(draftRow($w)?->state)->toBe('waiting')->and(monthUsed())->toBe(1);
});
