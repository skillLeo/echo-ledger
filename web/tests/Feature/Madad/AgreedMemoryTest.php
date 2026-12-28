<?php

declare(strict_types=1);

use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientAgreement;
use App\Models\ClientFact;
use App\Models\ClientTopic;
use App\Models\MadadCall;
use App\Models\User;
use App\Services\Madad\Agreed\Draft\DraftWords;
use App\Services\Madad\Agreed\Kind;
use App\Services\Madad\Agreed\Strength;
use App\Services\Madad\Pack\BeforeCall;
use App\Services\Madad\Pack\CallPack;
use App\Services\Madad\Pack\Known;
use App\Services\Madad\People;
use App\Services\Madad\ProjectFacts;
use App\Services\Madad\TwoValues;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/Support/agreed_world.php';

/*
| What a page that both sides said yes to is worth (AG-12, docs/MADAD_PACK.md section 6): it is the strongest thing that is known. It
| raises the fact of its own call, a later yes in a call only stands beside it, and a page that is not agreed gives nothing at all.
*/

beforeEach(function () {
    test()->travelTo(packTime('2026-12-25 11:00'));
    pageSwitch(true);
    $this->person = User::factory()->create(['timezone' => 'Asia/Riyadh']);
    $this->file = Client::factory()->create(['user_id' => $this->person->id, 'name' => 'James · Harbor Foods', 'kind' => 'client']);
    $this->website = packTopic($this->file, 'website', 'price', ['en' => 'Website', 'ar' => 'الموقع']);
    $this->live = packTopic($this->file, 'go-live', 'date', ['en' => 'Go live']);
    $this->call = packCall($this->file, '2026-12-01 15:00');
});

/** A yes in a call that nobody has looked at. */
function agreedHeard(CaptureSession $call, ClientTopic $topic, int $riyals, array $more = []): ClientFact
{
    return packSaid($call, $topic, 60_000, 'A price that was said.', ['status' => 'accepted', 'said_by' => 'me', 'value' => ['kind' => 'amount', 'value' => $riyals, 'unit' => 'riyal'],
        'answer' => ['said_by' => 'them', 'quote' => 'Yes, agreed.', 'start_ms' => 64_000, 'end_ms' => 65_000], ...$more]);
}

/** [$call] had a live window: when it is moved, what it agreed is taken back too, which is another way through the door. */
function agreedLiveWindow(CaptureSession $call): void
{
    // Only pages from after the recording are looked at there, and a page is always made after it.
    DB::table('capture_sessions')->where('id', $call->id)->update(['created_at' => $call->started_at]);
    $call->refresh();
    MadadCall::query()->create([...$call->only(['workspace_id', 'user_id', 'client_id']), 'capture_session_id' => $call->id, 'tickets' => 1, 'held_cents' => 0, 'ticket_ends_at' => now()->addMinutes(10)]);
}

/** @return array<string, string> the pages at which somebody has to look before a call, by the thing they are not clear about */
function agreedLook(Client $file): array
{
    $look = array_filter(CallPack::of($file)['open'] ?? [], static fn (array $one): bool => ($one['look'] ?? false) === true && ! isset($one['strength']));

    return array_column(array_map(static fn (array $one): array => ['topic' => $one['topic'], 'page' => $one['page']['id']], $look), 'page', 'topic');
}

/** @return array<string, mixed> what the pack of [$file] says about the topic [$slug] */
function agreedTopic(Client $file, string $slug = 'website'): array
{
    return array_column(CallPack::of($file)['topics'], null, 'id')[$slug] ?? [];
}

it('raises the fact of its own call, and makes no second one beside it', function () {
    $fact = agreedHeard($this->call, $this->website, 5000);
    expect(Known::of($this->file)->deals)->toBe([]); // Only heard: no deal before anybody looked.

    $page = agreedYesPage($this->file, $this->call, [agreedLine('price', $this->website, agreedMoney(5000))], '2026-12-02 10:00');
    $known = Known::of($this->file);
    $deal = $known->deals[$this->website->id];

    expect($known->facts)->toHaveCount(1)
        ->and([$deal['id'], $deal['strength'], $deal['status'], $deal['checked'], $deal['agreed_page']])->toBe([$fact->id, Strength::Confirmed, 'agreed', true, ['id' => $page, 'version' => 1, 'line' => 'price']])
        ->and($deal['happened_at']->toIso8601String())->toBe(packTime('2026-12-02 11:00')->toIso8601String()) // the moment of the yes on the page
        ->and(array_column($deal['proof'], 'kind'))->toBe(['document', 'call', 'call'])
        ->and($deal['proof'][0])->toMatchArray(['file_id' => $page, 'name' => 'Summary, version 1. James said yes.', 'quote' => 'Website: 5,000 SAR', 'quote_lang' => 'en', 'at' => '2026-12-02T11:00:00+03:00'])
        ->and($known->points()->all('2026-12-25'))->toBe([]) // Nobody is asked about it again.
        ->and(TwoValues::ask($known))->toBeNull()
        ->and($known->changes)->toBe([])
        // The row itself is as it was: what a page says is worked out, never saved.
        ->and($fact->refresh()->only(['status', 'verdict', 'confirmed_at', 'closed_by']))->toBe(['status' => 'accepted', 'verdict' => null, 'confirmed_at' => null, 'closed_by' => null]);
});

it('gives a line without a fact of its call a place of its own', function () {
    $page = agreedYesPage($this->file, $this->call, [agreedLine('live', $this->live, ['date' => '2027-01-18'], 'Go live')], '2026-12-02 10:00');
    $deal = Known::of($this->file)->deals[$this->live->id];

    expect([$deal['id'], $deal['strength'], Known::value($deal['value'])])->toBe(["{$page}.live", Strength::Confirmed, ['kind' => 'date', 'value' => ['day' => 18, 'month' => 1, 'year' => 2027]]])
        ->and(agreedTopic($this->file, 'go-live')['deal'])->toMatchArray(['value' => ['kind' => 'date', 'value' => ['day' => 18, 'month' => 1, 'year' => 2027]], 'strength' => 'confirmed', 'page' => ['id' => $page, 'version' => 1]]);
});

it('gives no deal and no strength of a page that is not agreed', function (string $until) {
    $fact = packDeal($this->call, $this->website, 60_000, 'Five thousand is fine.', 5000);
    $before = json_encode(CallPack::of($this->file), JSON_THROW_ON_ERROR);
    agreedYesPage($this->file, $this->call, [agreedLine('price', $this->website, agreedMoney(4000)), agreedLine('live', $this->live, ['date' => '2027-01-18'], 'Go live')], '2026-12-02 10:00', $until);
    $known = Known::of($this->file);

    expect($known->agreed->lines)->toBe([])
        ->and(array_map(fn (array $row): array => [$row['id'], $row['strength'], $row['agreed_page']], $known->facts))->toBe([[$fact->id, Strength::BothInCall, null]])
        ->and($known->deals[$this->website->id]['value']['value'])->toBe(5000)
        ->and(json_encode(CallPack::of($this->file), JSON_THROW_ON_ERROR))->toBe($before);
})->with(['draft', 'sent', 'changes', 'no', 'back']);

it('keeps a signed price after "okay, then 4,500" in a call, and shows an open change', function (Kind $kind, array $said, string $strength) {
    agreedHeard($this->call, $this->website, 5000);
    $page = agreedYesPage($this->file, $this->call, [agreedLine('price', $this->website, agreedMoney(5000))], '2026-12-02 10:00', kind: $kind);
    $later = agreedHeard(packCall($this->file, '2026-12-10 10:00'), $this->website, 4500, $said);
    $known = Known::of($this->file);

    expect($known->deals[$this->website->id])->toMatchArray(['strength' => $kind === Kind::Confirm ? Strength::Confirmed : Strength::Signed])->and($known->deals[$this->website->id]['value']['value'])->toBe(5000)
        ->and($known->changes)->toHaveCount(1)
        ->and([$known->changes[0]['topic_id'], $known->changes[0]['fact']['id'], $known->changes[0]['fact']['strength'], $known->changes[0]['line']['page']])->toBe([$this->website->id, $later->id, Strength::from($strength), $page])
        ->and(TwoValues::ask($known))->toBeNull(); // "Which one is right?" has an answer: the page.

    $topic = agreedTopic($this->file);
    expect($topic['deal']['value'])->toBe(['kind' => 'amount', 'value' => 5000, 'unit' => 'SAR'])
        ->and($topic['change'])->toMatchArray(['strength' => $strength]);
})->with([Kind::Confirm, Kind::Agreement])->with([
    'a yes that was only heard' => [[], 'said'],
    'a yes the person called right' => [['status' => 'agreed', 'closed_by' => 'user', 'verdict' => 'right', 'confirmed_at' => '2026-12-10 09:00:00'], 'both said yes in the call'],
    'an offer' => [['status' => 'offered', 'answer' => null, 'said_by' => 'them'], 'said'],
    'a price in doubt' => [['proof_state' => 'changed'], 'said'],
]);

it('counts what was said before the page as behind it', function () {
    packDeal(packCall($this->file, '2026-11-20 10:00'), $this->website, 60_000, 'Six thousand is fine.', 6000);
    agreedHeard($this->call, $this->website, 5500, ['proof_state' => 'changed']);
    agreedYesPage($this->file, $this->call, [agreedLine('price', $this->website, agreedMoney(5000))], '2026-12-02 10:00');
    $known = Known::of($this->file);

    expect($known->changes)->toBe([])->and($known->doubts)->toBe([])->and($known->points()->all('2026-12-25'))->toBe([])->and(TwoValues::ask($known))->toBeNull()
        ->and(People::one($this->file)['topics'][0])->toMatchArray(['state' => 'changed', 'before' => ['value' => ['kind' => 'amount', 'value' => 6000, 'unit' => 'riyal'], 'at' => '2026-11-20T10:01:00+03:00']]);
});

it('takes a page as strong, and keeps a stronger one', function () {
    agreedYesPage($this->file, $this->call, [agreedLine('price', $this->website, agreedMoney(5000)), agreedLine('live', $this->live, ['date' => '2027-01-14'], 'Go live')], '2026-12-02 10:00');
    $second = agreedYesPage($this->file, packCall($this->file, '2026-12-05 10:00'), [agreedLine('live', $this->live, ['date' => '2027-01-18'], 'Go live')], '2026-12-05 12:00');
    $known = Known::of($this->file);
    // The second page has only the day: the price of the first one stays.
    expect([$known->deals[$this->website->id]['value']['value'], $known->deals[$this->live->id]['value']['due'], $known->deals[$this->live->id]['agreed_page']['id']])->toBe([5000, '2027-01-18', $second])
        ->and($known->changes)->toBe([]);

    $signed = agreedYesPage($this->file, null, [agreedLine('price', $this->website, agreedMoney(4800))], '2026-12-06 10:00', kind: Kind::Agreement);
    $weaker = agreedYesPage($this->file, null, [agreedLine('price', $this->website, agreedMoney(4500))], '2026-12-08 10:00');
    $known = Known::of($this->file);
    expect([$known->deals[$this->website->id]['value']['value'], $known->deals[$this->website->id]['strength']])->toBe([4800, Strength::Signed])
        ->and([$known->changes[0]['line']['page'], $known->changes[0]['page']['page'], $known->changes[0]['fact']])->toBe([$signed, $weaker, null]);
});

it('says nothing about a price for a line that is not included, that is still open, or that a page says twice', function () {
    $app = packTopic($this->file, 'mobile-app', 'price', ['en' => 'Mobile app']);
    $logo = packTopic($this->file, 'logo', 'price', ['en' => 'Logo']);
    agreedYesPage($this->file, $this->call, [
        agreedLine('no', $app, agreedMoney(2000), 'Mobile app', ['group' => 'not_included']),
        agreedLine('ask', $logo, agreedMoney(800), 'Logo', ['group' => 'open', 'text' => ['en' => 'Which day will you pay?']]),
        agreedLine('one', $this->website, agreedMoney(5000)), agreedLine('two', $this->website, agreedMoney(700)),
    ], '2026-12-02 10:00');
    // Also when one of the two is what was said in the call.
    agreedHeard($this->call, $this->website, 5000);
    $known = Known::of($this->file);

    expect($known->deals)->toBe([])
        ->and(agreedTopic($this->file, 'mobile-app')['apart'])->toMatchArray(['how' => 'not_included'])
        ->and(array_column($known->agreed->lines, 'group'))->toBe(['not_included', 'open', 'price_dates', 'price_dates'])
        ->and(array_keys(agreedLook($this->file)))->toBe(['website']);
});

it('leaves out a line whose thing nobody knows, and never guesses one', function () {
    agreedYesPage($this->file, null, [agreedLine('a', null, agreedMoney(300), 'Extra pages'), agreedLine('b', null, agreedMoney(5000), 'website'), agreedLine('c', 'topic-of-somebody-else', ['date' => '2027-01-18'], 'Go live, first part')], '2026-12-02 10:00');
    $known = Known::of($this->file);

    expect(array_keys($known->deals))->toBe([$this->website->id])->and(array_column($known->agreed->lines, 'topic'))->toBe([null, $this->website->id, null]);
});

it('raises a promise of the call with the day of the page, once', function () {
    $logo = packTopic($this->file, 'logo-files', 'promise', ['en' => 'Logo files']);
    $fact = packSaid($this->call, $logo, 90_000, 'I send the logo next week.', ['value' => ['kind' => 'day', 'value' => 'next week', 'due' => '2026-12-13']]);
    $line = ['group' => 'tasks', 'who' => 'them', 'text' => ['en' => 'Sends the logo files']];
    $page = agreedYesPage($this->file, $this->call, [agreedLine('logo', $logo, ['date' => '2027-01-08'], 'Logo files', $line)], '2026-12-02 10:00');
    $promises = Known::of($this->file)->checkedPromises();

    expect($promises)->toHaveCount(1)->and([$promises[0]['id'], $promises[0]['due'], $promises[0]['times'], $promises[0]['proof'][0]['file_id']])->toBe([$fact->id, '2027-01-08', 1, $page]);

    // "Not important" about it in the call holds: the page does not bring it back.
    $fact->update(['verdict' => 'not_important', 'confirmed_at' => now()]);
    expect(Known::of($this->file)->promises())->toBe([]);
});

it('stays sure while a later call is not read, and when its own call is gone', function () {
    agreedHeard($this->call, $this->website, 5000);
    agreedYesPage($this->file, $this->call, [agreedLine('price', $this->website, agreedMoney(5000))], '2026-12-02 10:00');
    packCall($this->file, '2026-12-20 10:00', read: false);
    expect(Known::of($this->file)->deals[$this->website->id]['value']['value'])->toBe(5000);

    $this->call->delete();
    $deal = Known::of($this->file)->deals[$this->website->id];
    // The page is left as its proof; it opens no call any more.
    expect(array_column($deal['proof'], 'kind'))->toBe(['document'])->and($deal['source']['recording_id'])->toBeNull();
});

it('gives nothing of a page to a file whose call was moved to another one, and nothing to that one, also when the call is deleted later', function (bool $toInbox, bool $isLive, Kind $kind) {
    agreedHeard($this->call, $this->website, 5000);
    $page = agreedYesPage($this->file, $this->call, [agreedLine('price', $this->website, agreedMoney(5000))], '2026-12-02 10:00', kind: $kind);
    $isLive ? agreedLiveWindow($this->call) : null;
    $other = Client::factory()->create(['user_id' => $this->person->id, 'workspace_id' => $this->file->workspace_id, 'name' => 'Omar']);
    $none = function () use ($other): void {
        foreach ([$this->file, $other] as $file) {
            $known = Known::of($file);
            expect([$known->agreed->lines, $known->deals, $known->pages, CallPack::of($file)['confirmed'] ?? null])->toBe([[], [], [], null]);
        }
        expect(ProjectFacts::countsFor((int) $this->file->workspace_id, (int) $this->person->id)[$this->file->id]['agreed'])->toBe(0);
    };
    $saved = (int) $this->file->refresh()->facts_saved_ms;
    test()->travel(1)->minutes();
    $this->call->update(['client_id' => $toInbox ? null : $other->id]);
    $none();
    // A call that runs reads its pack again.
    expect((int) $this->file->refresh()->facts_saved_ms)->toBeGreaterThan($saved);

    $this->call->delete();
    $none();
    $this->call->forceDelete();
    $none();
    // The page itself stands as it was sent.
    expect(agreedDoor($this->file)->page($page)?->state()->isAgreed())->toBeTrue();
})->with(['to the Inbox' => true, 'to another person' => false])->with(['with a live window' => true, 'without one' => false])->with([Kind::Confirm, Kind::Agreement]);

it('counts a page again when its call comes back, and never for the one it was with meanwhile', function (bool $isLive) {
    $page = agreedYesPage($this->file, $this->call, [agreedLine('price', $this->website, agreedMoney(5000))], '2026-12-02 10:00');
    $isLive ? agreedLiveWindow($this->call) : null;
    $other = Client::factory()->create(['user_id' => $this->person->id, 'workspace_id' => $this->file->workspace_id, 'name' => 'Omar']);
    $this->call->update(['client_id' => $other->id]);
    $this->call->update(['client_id' => null]);
    expect(Known::of($this->file)->deals)->toBe([]);
    $this->call->update(['client_id' => $this->file->id]);

    expect(Known::of($this->file)->deals[$this->website->id]['agreed_page']['id'])->toBe($page)->and(agreedDoor($this->file)->callOfPage($page))->toBe($this->call->id)->and(Known::of($other)->pages)->toBe([]);

    // A page that was made without a call is of nobody's call, whatever is moved.
    $free = agreedYesPage($other, null, [agreedLine('live', packTopic($other, 'go-live', 'date', ['en' => 'Go live']), ['date' => '2027-01-18'], 'Go live')], '2026-12-03 10:00');
    $this->call->update(['client_id' => $other->id]);
    expect(array_column(Known::of($other)->pages, 'id'))->toBe([$free]);
})->with(['with a live window' => true, 'without one' => false]);

it('asks one question more for a recording that is filed and has no page, and locks nothing for it', function () {
    $other = Client::factory()->create(['user_id' => $this->person->id, 'workspace_id' => $this->file->workspace_id, 'name' => 'Omar']);
    $saved = [$this->file->refresh()->facts_saved_ms, $other->refresh()->facts_saved_ms];
    DB::enableQueryLog();
    $this->call->update(['client_id' => $other->id]);
    $asked = array_filter(array_column(DB::getQueryLog(), 'query'), static fn (string $query): bool => str_contains($query, 'client_agreements'));

    expect(count($asked))->toBeLessThanOrEqual(2)->and(array_filter($asked, static fn (string $query): bool => ! str_starts_with($query, 'select')))->toBe([])
        ->and([$this->file->refresh()->facts_saved_ms, $other->refresh()->facts_saved_ms])->toBe($saved);
});

it('is as before with the pages switched off: nothing of a page is in anything', function () {
    $fact = packDeal($this->call, $this->website, 60_000, 'Five thousand is fine.', 5000);
    agreedHeard(packCall($this->file, '2026-12-10 10:00'), $this->live, 100);
    $all = function (): array {
        $known = Known::of($this->file);

        return [array_diff_key(CallPack::of($this->file), ['version' => 0]), People::one($this->file), BeforeCall::page($this->file, $known), TwoValues::ask($known), People::all((int) $this->file->workspace_id, (int) $this->person->id)];
    };
    pageSwitch(false);
    $before = $all();
    agreedYesPage($this->file, $this->call, [agreedLine('price', $this->website, agreedMoney(4000)), agreedLine('live', $this->live, ['date' => '2027-01-18'], 'Go live')], '2026-12-02 10:00');
    expect($all())->toEqual($before);

    pageSwitch(true);
    expect($all())->not->toEqual($before)->and(Known::of($this->file)->deals[$this->website->id]['value']['value'])->toBe(4000)->and($fact->refresh()->replaced_at)->toBeNull();
});

it('makes a call that runs read its pack again after the last yes, and after no other press', function () {
    $saved = fn (): int => (int) $this->file->refresh()->facts_saved_ms;
    $page = agreedYesPage($this->file, $this->call, [agreedLine('price', $this->website, agreedMoney(5000))], '2026-12-02 10:00', 'draft');
    $first = $saved();
    agreedDoor($this->file)->press($page, fn ($page, int $at) => $page->send($page->fingerprint(), $at));
    agreedDoor($this->file)->press($page, fn ($page, int $at) => $page->opened('them', $at));
    expect($saved())->toBe($first);

    test()->travel(5)->minutes();
    agreedAnswer($this->file, $page, 'yes');
    expect($saved())->toBe((int) now()->getTimestampMs())->and(CallPack::savedAt($this->file->refresh()))->toBeGreaterThan((int) now()->getTimestampMs());
});

it('gives no fact of a page that somebody changed in the database, and still those of the others', function () {
    $broken = agreedYesPage($this->file, $this->call, [agreedLine('price', $this->website, agreedMoney(5000))], '2026-12-02 10:00');
    agreedYesPage($this->file, null, [agreedLine('live', $this->live, ['date' => '2027-01-18'], 'Go live')], '2026-12-03 10:00');
    $row = ClientAgreement::acrossPeople()->findOrFail($broken);
    DB::table('client_agreement_events')->where('agreement_id', $broken)->where('what', 'yes')->update(['hash' => str_repeat('0', 64)]);

    expect(array_keys(Known::of($this->file)->deals))->toBe([$this->live->id])->and($row->page_state)->toBe('agreed');
});

it('asks the database as often for many pages as for two', function () {
    $asked = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        Known::of($this->file);
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    agreedYesPage($this->file, $this->call, [agreedLine('price', $this->website, agreedMoney(5000))], '2026-12-02 10:00');
    agreedYesPage($this->file, $this->call, [agreedLine('price', $this->website, agreedMoney(5100))], '2026-12-02 12:00');
    Known::of($this->file);
    $few = $asked();
    foreach (range(1, 12) as $n) {
        agreedYesPage($this->file, $this->call, [agreedLine('price', $this->website, agreedMoney(5100 + $n))], '2026-12-03 '.(9 + $n % 10).':00');
    }

    expect($asked())->toBe($few);
});

it('leaves the rules and the topics their room in a pack, however much was agreed on', function () {
    $size = static fn (array $part): int => strlen((string) json_encode($part, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $long = Str::repeat('sends the logo files to the printer ', 9);
    foreach (range(1, 6) as $page) {
        $lines = [];
        foreach (range(1, 25) as $n) {
            $topic = packTopic($this->file, "part-{$page}-{$n}", 'price', ['en' => "Part {$page} {$n}"]);
            $lines[] = agreedLine("l{$n}", $topic, $n > 20 ? [] : ['date' => '2026-12-28'], 'Something', $n > 20 ? ['text' => ['en' => trim($long)], 'group' => 'open'] : ['text' => ['en' => trim($long)], 'group' => 'tasks', 'who' => 'them']);
        }
        agreedYesPage($this->file, null, $lines, "2026-12-0{$page} 10:00");
    }
    factsRule(['client' => $this->file], ['op' => 'at_least', 'topic_id' => $this->website->id, 'text' => 'Not below 4,321', 'value' => ['kind' => 'amount', 'value' => 4321, 'unit' => 'riyal']]);
    $pack = CallPack::of($this->file);
    $points = array_intersect_key($pack, ['due' => 0, 'open' => 0, 'confirmed' => 0]);

    expect($size($points))->toBeLessThanOrEqual(32 * 1024)->toBeGreaterThan(28 * 1024)->and($pack['cut'])->toBeTrue()
        ->and(array_map(count(...), $points))->each->toBeLessThanOrEqual(60)
        ->and($size($pack))->toBeLessThanOrEqual(256 * 1024)->and(array_column($pack['topics'], 'id'))->toContain('website', 'part-1-1', 'part-6-20')
        ->and(array_column($pack['private']['rules'], 'text'))->toBe(['Not below 4,321'])->and($pack)->not->toHaveKey('silent_rule');

    // What was promised has a quarter of the pack as before. The topic of a rule fills nearly all of the rest: the rule stays, and what
    // was agreed gets only what is left.
    $this->website->update(['names' => ['en' => Str::repeat('long name ', 18_000)]]);
    $pack = CallPack::of($this->file);
    expect(array_column($pack['private']['rules'], 'text'))->toBe(['Not below 4,321'])->and(array_column($pack['topics'], 'id'))->toContain('website')->and($pack)->not->toHaveKey('silent_rule')
        ->and($size($pack))->toBeLessThanOrEqual(256 * 1024)->and($size(array_intersect_key($pack, ['due' => 0, 'open' => 0, 'confirmed' => 0])))->toBeGreaterThan(1024)->toBeLessThan(18 * 1024)->and($pack['cut'])->toBeTrue()
        // No point names a topic that is not in this pack.
        ->and(array_diff(array_column([...$pack['due'] ?? [], ...$pack['open'] ?? [], ...$pack['confirmed'] ?? []], 'topic'), array_column($pack['topics'], 'id')))->toBe([]);
});

it('knows when a page was agreed on, also when its owner accepted what the other side asked for', function () {
    ['file' => $file, 'topics' => $topics, 'summary' => $summary, 'agreement' => $agreement, 'calls' => $calls, 'person' => $person] = agreedStory();
    $times = fn (): array => array_map(fn ($page): string => packTime('1970-01-01 03:00')->addSeconds($page->at())->setTimezone('Asia/Riyadh')->format('Y-m-d H:i'), array_column(Known::of($file)->pages, null, 'id'));
    // James asked for another day at 15:36, and Khalid accepted it at 15:40: from then on both said yes to it.
    expect($times())->toEqual([$summary => '2027-01-05 15:40', $agreement => '2027-01-05 16:22']);

    // Without the agreement the summary stands. What was said in the call before it is behind it, and only what came after is a change.
    DB::table('client_agreements')->where('id', $agreement)->delete();
    $known = Known::of($file);
    expect(array_column($known->pages, 'id'))->toBe([$summary])->and(array_map(fn (array $change): string => (string) $change['fact']['source']['recording_id'], $known->changes))->toBe([$calls['third']->id])
        ->and($known->deals[$topics['live']->id]['value']['due'])->toBe('2027-01-18')->and(array_column($known->points()->all('2027-01-12'), 'what'))->not->toContain('yes_waits');
});

it('counts a promise once that stands on the summary and on the agreement, and shows no value as the one before itself', function () {
    ['file' => $file, 'agreement' => $agreement] = agreedStory();
    $promises = Known::of($file)->checkedPromises();
    expect(array_map(fn (array $one): array => [$one['topic']['slug'], $one['by'], $one['due'], $one['times'], $one['proof'][0]['file_id']], $promises))->toBe([['logo-payment', 'them', '2027-01-15', 1, $agreement]])
        ->and(array_column(CallPack::of($file)['due'], 'text'))->toBe(['Logo payment: Pays for the logo · Friday 15 January 2027', 'Go live: Monday 18 January 2027']);

    // 5,000 riyals of the call and 5,000 SAR of the page are one price.
    $website = array_find(People::one($file)['topics'], fn (array $row): bool => $row['topic']['id'] === 'website');
    expect($website)->not->toHaveKey('before')->and($website['state'])->toBe('agreed');
});

it('takes the day of a promise from the newest page that is as strong', function () {
    $logo = packTopic($this->file, 'logo-files', 'promise', ['en' => 'Logo files']);
    $line = fn (string $day): array => [agreedLine('logo', $logo, ['date' => $day], 'Logo files', ['group' => 'tasks', 'who' => 'them', 'text' => ['en' => 'Sends the logo files']])];
    agreedYesPage($this->file, null, $line('2026-12-28'), '2026-12-02 10:00', kind: Kind::Agreement);
    agreedYesPage($this->file, null, $line('2026-12-30'), '2026-12-03 10:00');
    $due = fn (): array => array_map(fn (array $one): array => [$one['due'], $one['times']], Known::of($this->file)->checkedPromises());
    // What both signed is not changed by a summary.
    expect($due())->toBe([['2026-12-28', 1]])->and(array_column(CallPack::of($this->file)['due'], 'due'))->toBe(['2026-12-28']);

    agreedYesPage($this->file, null, $line('2026-12-31'), '2026-12-04 10:00', kind: Kind::Agreement);
    expect($due())->toBe([['2026-12-31', 1]])->and(array_column(CallPack::of($this->file)['due'], 'due'))->toBe(['2026-12-31']);

    // It was promised in the call of an older page too: that is another time, and the newest page says until when.
    packSaid($this->call, $logo, 90_000, 'I send it on Monday.', ['value' => ['kind' => 'weekday', 'value' => 'monday', 'due' => '2026-12-28']]);
    agreedYesPage($this->file, $this->call, $line('2026-12-28'), '2026-12-02 09:00', kind: Kind::Agreement);
    expect($due())->toBe([['2026-12-31', 2]])->and(array_column(CallPack::of($this->file)['due'], 'due'))->toBe(['2026-12-31']);
});

it('takes a number that only stands in the words of a line, as every quantity, and puts the older one behind it', function (bool $isGone) {
    $pages = packTopic($this->file, 'page-count', 'quantity', ['en' => 'Number of pages']);
    packDeal($this->call, $pages, 550_000, 'Twenty pages.', 20, ['value' => ['kind' => 'number', 'value' => 20]]);
    $second = packCall($this->file, '2026-12-10 10:00');
    agreedHeard($second, $pages, 0, ['value' => ['kind' => 'number', 'value' => 25], 'quote' => 'Twenty-five pages then.']);
    $page = agreedYesPage($this->file, $second, [agreedLine('n', $pages, [], 'Number of pages', ['text' => ['en' => '25 pages']])], '2026-12-10 12:00');
    if ($isGone) {
        ClientFact::query()->where('capture_session_id', $second->id)->delete();
    }

    $known = Known::of($this->file);
    expect(Known::value($known->deals[$pages->id]['value']))->toBe(Known::value(['kind' => 'number', 'value' => 25]))->and($known->deals[$pages->id]['strength'])->toBe(Strength::Confirmed)
        ->and(agreedTopic($this->file, 'page-count')['deal']['proof'][0]['page_id'])->toBe($page)
        ->and(array_column(CallPack::of($this->file)['confirmed'], 'text'))->toBe(['Number of pages: 25 pages'])
        // Nobody is asked about the 25 again, and the 20 is what was before.
        ->and($known->points()->all('2026-12-25'))->toBe([])->and($known->changes)->toBe([]);

    // Thirty in a later call is an open change beside it, as with a price.
    packDeal(packCall($this->file, '2026-12-20 10:00'), $pages, 60_000, 'Okay, thirty pages.', 30, ['value' => ['kind' => 'number', 'value' => 30]]);
    $known = Known::of($this->file->fresh());
    expect($known->deals[$pages->id]['value']['value'])->toBe(25)->and($known->changes[0]['fact']['value']['value'])->toBe(30);
})->with(['with the words of its call' => false, 'without them' => true]);

it('gives no older number beside a line whose words have none that is clear, and asks nobody about it', function (string $text) {
    $pages = packTopic($this->file, 'page-count', 'quantity', ['en' => 'Number of pages']);
    packDeal($this->call, $pages, 550_000, 'Twenty pages.', 20, ['value' => ['kind' => 'number', 'value' => 20]]);
    agreedYesPage($this->file, null, [agreedLine('n', $pages, [], 'Number of pages', ['text' => ['en' => '20 pages']])], '2026-12-02 10:00');
    $second = packCall($this->file, '2026-12-10 10:00');
    agreedHeard($second, $pages, 0, ['value' => ['kind' => 'number', 'value' => 25], 'quote' => 'Twenty-five pages, or a few more.']);
    agreedYesPage($this->file, $second, [agreedLine('n', $pages, [], 'Number of pages', ['text' => ['en' => $text]])], '2026-12-10 12:00');

    $known = Known::of($this->file);
    // Its words stand under what is open: somebody looks at the page.
    expect($known->deals)->toBe([])->and(array_column(CallPack::of($this->file)['open'], 'look', 'text'))->toBe(["Number of pages: {$text}" => true])->and(CallPack::of($this->file))->not->toHaveKey('confirmed')->and($known->points()->all('2026-12-25'))->toBe([]);
})->with(['up to 25 pages', 'about 25 pages', '25 pages or more', '2 long pages and 5 short pages', 'as many as the menu needs', '5 more pages', '25 pages extra', '25 more pages', '25 pages, maybe more', '25 pages if the menu fits', '25 pages plus the home page', '25+ pages', '25 pages?']);

it('has no deal any more when a line that is as new speaks of its thing without a value, or under another name', function (array $line, string $topic = 'website') {
    $pages = packTopic($this->file, 'page-count', 'quantity', ['en' => 'Number of pages'], ['en' => ['pages', 'more pages', 'extra pages']]);
    agreedHeard($this->call, $this->website, 5000);
    agreedYesPage($this->file, $this->call, [agreedLine('p', $this->website, agreedMoney(5000)), agreedLine('n', $pages, [], 'Number of pages', ['text' => ['en' => '20 pages']])], '2026-12-02 10:00');
    $of = ['website' => $this->website, 'page-count' => $pages][$topic];
    expect(Known::of($this->file)->deals)->toHaveKeys([$this->website->id, $pages->id]);

    $line = agreedLine('x', ($line['topic'] ?? null) === false ? null : $of, $line['value'] ?? [], $line['label'], array_diff_key($line, ['topic' => 0, 'value' => 0, 'label' => 0]));
    $page = agreedYesPage($this->file, null, [$line], '2026-12-10 10:00');
    $known = Known::of($this->file);
    $pack = CallPack::of($this->file);

    expect($known->deals)->not->toHaveKey($of->id)->and(agreedTopic($this->file, $topic))->not->toHaveKeys(['deal', 'change'])
        // The list of all projects counts the same.
        ->and(ProjectFacts::countsFor((int) $this->file->workspace_id, $this->person->id)[$this->file->id]['agreed'])->toBe(count($known->deals))
        ->and(agreedLook($this->file)[$topic])->toBe($page)->and(array_count_values(array_column($pack['open'], 'topic'))[$topic])->toBe(1)
        // Nothing says "confirmed" about it any more, in no list and in no fact.
        ->and(array_filter($pack['confirmed'] ?? [], static fn (array $one): bool => ($one['topic'] ?? null) === $topic && $one['group'] === 'price_dates'))->toBe([])
        ->and(array_filter($known->facts, static fn (array $fact): bool => $fact['topic_id'] === $of->id && ($fact['value']['kind'] ?? null) !== 'scope' && ! in_array($fact['strength'], [Strength::Said, Strength::BothInCall], true)))->toBe([]);

    // On an older page the same line says nothing against it.
    ClientAgreement::query()->whereKey($page)->delete();
    agreedYesPage($this->file, null, [$line], '2026-12-01 18:00');
    expect(Known::of($this->file)->deals)->toHaveKey($of->id);

    // On the same page it does.
    agreedYesPage($this->file, null, [agreedLine('p', $this->website, agreedMoney(5000)), agreedLine('n', $pages, [], 'Number of pages', ['text' => ['en' => '20 pages']]), $line], '2026-12-12 10:00');
    expect(Known::of($this->file)->deals)->not->toHaveKey($of->id);
})->with([
    'the owner gave the line another name' => [['label' => 'Hosting', 'value' => ['money' => 30_000, 'unit' => 'SAR']]],
    'a line of the owner with the name in it' => [['label' => 'Website design', 'value' => ['money' => 450_000, 'unit' => 'SAR'], 'topic' => false]],
    'a number that nobody wrote as a price' => [['label' => 'Website', 'text' => ['en' => '4500 for everything']]],
    'as before' => [['label' => 'Website', 'text' => ['en' => 'as we said last time']]],
    'it only counts something' => [['label' => 'Website', 'text' => ['en' => '5 pages']]],
    'in a line about something else' => [['label' => 'Payment', 'text' => ['en' => 'For the website what we said last time'], 'topic' => false]],
    'what somebody does, without a day' => [['label' => 'Building', 'text' => ['en' => 'Builds the website for less'], 'topic' => false, 'group' => 'tasks', 'who' => 'me']],
    'a question that is still open' => [['label' => 'Website', 'text' => ['en' => 'Is it 4500 now?'], 'group' => 'open']],
    'it is not included any more' => [['label' => 'Website', 'group' => 'not_included']],
    'a note that code cannot read' => [['label' => 'Website', 'value' => ['money' => 450_000, 'unit' => 'SAR'], 'note' => ['en' => 'for each visitor']]],
    'extra pages' => [['label' => 'Extra pages', 'text' => ['en' => '5 pages']], 'page-count'],
    'more pages, which is a word for it' => [['label' => 'Number of pages', 'text' => ['en' => '5 more pages']], 'page-count'],
]);

it('keeps a price beside a line that has a value and a name of its own', function () {
    $hosting = packTopic($this->file, 'hosting', 'price', ['en' => 'Website hosting']);
    $page = agreedYesPage($this->file, null, [agreedLine('p', $this->website, agreedMoney(5000))], '2026-12-02 10:00');
    agreedYesPage($this->file, null, [agreedLine('h', $hosting, agreedMoney(300), 'Website hosting'), agreedLine('t', null, ['date' => '2027-01-03'], 'Photos', ['group' => 'tasks', 'who' => 'them', 'text' => ['en' => 'Sends the photos for the website']])], '2026-12-10 10:00');
    // The same with a day: it says nothing about the price, also when no call says the price any more.
    agreedYesPage($this->file, null, [agreedLine('d', $this->website, ['date' => '2027-01-18'], 'Website')], '2026-12-11 10:00');

    $deals = Known::of($this->file)->deals;
    expect([$deals[$this->website->id]['agreed_page']['id'], $deals[$this->website->id]['value']['value'], $deals[$hosting->id]['value']['value']])->toBe([$page, 5000, 300]);
});

it('reads every note that code writes beside a price, in each language', function (string $lang) {
    foreach (array_filter(DraftWords::said()['per'], is_array(...)) as $per => $words) {
        $file = Client::factory()->create(['user_id' => $this->person->id, 'kind' => 'client']);
        $rent = packTopic($file, 'rent', 'price', [$lang => 'Rent']);
        agreedYesPage($file, null, [agreedLine('p', $rent, agreedMoney(500), more: ['label' => [$lang => 'Rent'], 'note' => [$lang => $words[$lang]]])], '2026-12-02 10:00');
        expect(Known::of($file)->deals[$rent->id]['value']['per'] ?? null)->toBe($per);
    }
})->with(['en', 'ar', 'ur']);

it('adds nothing from a call to what a page says', function () {
    agreedHeard($this->call, $this->website, 5000, ['value' => ['kind' => 'amount', 'value' => 5000, 'unit' => 'riyal', 'per' => 'month']]);
    $page = agreedYesPage($this->file, $this->call, [agreedLine('p', $this->website, agreedMoney(5000))], '2026-12-02 10:00');
    // The call says "a month" and the page does not: nobody knows which one it is.
    expect(Known::of($this->file)->deals)->toBe([])->and(agreedLook($this->file))->toBe(['website' => $page]);

    // The page says it itself.
    agreedYesPage($this->file, $this->call, [agreedLine('p', $this->website, agreedMoney(5000), more: ['note' => ['en' => 'each month']])], '2026-12-03 10:00');
    expect(Known::of($this->file)->deals[$this->website->id]['value'])->toMatchArray(['value' => 5000, 'per' => 'month'])->and(agreedLook($this->file))->toBe([]);

    // Said after a page that has no "a month", it is another price: an open change.
    $file = Client::factory()->create(['user_id' => $this->person->id, 'kind' => 'client']);
    $website = packTopic($file, 'website', 'price', ['en' => 'Website']);
    agreedYesPage($file, null, [agreedLine('p', $website, agreedMoney(5000))], '2026-12-02 10:00');
    $later = packDeal(packCall($file, '2026-12-10 10:00'), $website, 60_000, 'Okay, five thousand a month.', 5000, ['value' => ['kind' => 'amount', 'value' => 5000, 'unit' => 'riyal', 'per' => 'month']]);
    $known = Known::of($file);
    expect($known->deals[$website->id]['value'])->not->toHaveKey('per')->and($known->changes[0]['fact']['id'] ?? null)->toBe($later->id);
});

it('keeps what a page says when its call is deleted for good', function () {
    // Its thing has its name from the reading of this call, and nothing else has it.
    $app = packTopic($this->file, 'mobile-app', 'price', ['en' => 'Mobile app'], madeBy: 'ai');
    $gone = packTopic($this->file, 'hosting', 'price', ['en' => 'Hosting'], madeBy: 'ai');
    agreedHeard($this->call, $app, 2000);
    agreedHeard($this->call, $gone, 300);
    $page = agreedYesPage($this->file, $this->call, [agreedLine('p', $app, agreedMoney(2000), 'Mobile app')], '2026-12-02 10:00');
    $this->call->delete();
    $this->call->forceDelete();

    expect(agreedTopic($this->file, 'mobile-app')['deal']['proof'][0]['page_id'] ?? null)->toBe($page)
        ->and(Known::of($this->file)->deals[$app->id]['strength'])->toBe(Strength::Confirmed)
        // What no page says goes with its call, as before.
        ->and(ClientTopic::query()->whereKey($gone->id)->exists())->toBeFalse();
});

it('says of the tax what the page says, and nothing when the page says nothing', function (array $note, ?string $tax) {
    agreedHeard($this->call, $this->website, 5000, ['value' => ['kind' => 'amount', 'value' => 5000, 'unit' => 'riyal', 'tax' => 'included']]);
    agreedYesPage($this->file, $this->call, [agreedLine('p', $this->website, agreedMoney(5000), more: ['note' => $note])], '2026-12-02 10:00');
    $says = fn (): array => [agreedTopic($this->file)['deal']['value'], agreedTopic($this->file)['deal']['tax'] ?? null];
    $first = $says();
    expect($first[1])->toBe($tax);

    // The same when its call is gone.
    ClientFact::query()->where('capture_session_id', $this->call->id)->delete();
    expect($says()[1])->toBe($tax);
})->with([
    'without' => [['en' => 'without VAT', 'ar' => 'بدون الضريبة'], 'plus'], 'with' => [['en' => 'with VAT'], 'included'], 'each month too' => [['en' => 'each month, without VAT'], 'plus'],
    'nothing' => [[], null],
]);

it('shows the same number with another tax as an open change', function () {
    agreedYesPage($this->file, $this->call, [agreedLine('p', $this->website, agreedMoney(5000), more: ['note' => ['en' => 'without VAT']])], '2026-12-02 10:00');
    $with = packDeal(packCall($this->file, '2026-12-10 10:00'), $this->website, 60_000, 'Okay, five thousand with VAT.', 5000, ['value' => ['kind' => 'amount', 'value' => 5000, 'unit' => 'riyal', 'tax' => 'included']]);
    $known = Known::of($this->file);

    expect($known->deals[$this->website->id]['value']['tax'])->toBe('plus')->and($known->changes[0]['fact']['id'] ?? null)->toBe($with->id);
});

it('does not turn a deal back by a late yes to an older page, and shows that yes as an open change', function () {
    $old = agreedYesPage($this->file, null, [agreedLine('p', $this->website, agreedMoney(5000))], '2026-12-02 10:00', until: 'sent');
    $new = agreedYesPage($this->file, null, [agreedLine('p', $this->website, agreedMoney(4500))], '2026-12-10 10:00');
    test()->travelTo(packTime('2026-12-12 10:00'));
    agreedAnswer($this->file, $old, 'yes');
    test()->travelTo(packTime('2026-12-25 11:00'));

    $known = Known::of($this->file);
    expect($known->deals[$this->website->id]['agreed_page']['id'])->toBe($new)->and($known->deals[$this->website->id]['value']['value'])->toBe(4500)
        ->and($known->changes)->toHaveCount(1)->and([$known->changes[0]['page']['page'], $known->changes[0]['fact']])->toBe([$old, null])
        ->and(agreedTopic($this->file)['change'])->toMatchArray(['status' => 'agreed', 'page' => ['id' => $old, 'version' => 1]]);

    // A page that was sent and said yes to after both settles it.
    $last = agreedYesPage($this->file, null, [agreedLine('p', $this->website, agreedMoney(4800))], '2026-12-13 10:00');
    $known = Known::of($this->file);
    expect($known->deals[$this->website->id]['agreed_page']['id'])->toBe($last)->and($known->changes)->toBe([]);
});

it('shows a late yes also when more than one page came after it', function (int $third) {
    $old = agreedYesPage($this->file, null, [agreedLine('p', $this->website, agreedMoney(5000))], '2026-12-02 10:00', until: 'sent');
    agreedYesPage($this->file, null, [agreedLine('p', $this->website, agreedMoney(4500))], '2026-12-05 10:00');
    $new = agreedYesPage($this->file, null, [agreedLine('p', $this->website, agreedMoney($third))], '2026-12-13 10:00');
    test()->travelTo(packTime('2026-12-20 10:00'));
    agreedAnswer($this->file, $old, 'yes');
    test()->travelTo(packTime('2026-12-25 11:00'));

    $known = Known::of($this->file);
    expect($known->deals[$this->website->id]['agreed_page']['id'])->toBe($new)->and(array_map(fn (array $one): ?string => $one['page']['page'] ?? null, $known->changes))->toBe([$old]);
})->with([4800, 4500]);

it('shows no change any more when the last page says what was signed', function () {
    $signed = agreedYesPage($this->file, null, [agreedLine('p', $this->website, agreedMoney(5000))], '2026-12-02 10:00', kind: Kind::Agreement);
    agreedYesPage($this->file, null, [agreedLine('p', $this->website, agreedMoney(4500))], '2026-12-05 10:00');
    expect(Known::of($this->file)->changes)->toHaveCount(1);
    agreedYesPage($this->file, null, [agreedLine('p', $this->website, agreedMoney(5000))], '2026-12-08 10:00');
    $known = Known::of($this->file);
    expect($known->changes)->toBe([])->and($known->deals[$this->website->id]['agreed_page']['id'])->toBe($signed);
});

it('does not open a promise again that was done while its page waited for the yes', function (?string $verdict, int $open) {
    $logo = packTopic($this->file, 'logo-payment', 'promise', ['en' => 'Logo payment']);
    $page = agreedYesPage($this->file, null, [agreedLine('l', $logo, ['date' => '2026-12-28'], 'Logo payment', ['group' => 'tasks', 'who' => 'them', 'text' => ['en' => 'Pays for the logo']])], '2026-12-02 10:00', until: 'sent');
    packSaid(packCall($this->file, '2026-12-09 10:00'), $logo, 60_000, 'I paid for the logo.', ['outcome' => 'kept', 'verdict' => $verdict, 'confirmed_at' => $verdict === null ? null : packTime('2026-12-09 12:00')]);
    test()->travelTo(packTime('2026-12-12 10:00'));
    agreedAnswer($this->file, $page, 'yes');
    test()->travelTo(packTime('2026-12-25 11:00'));

    expect(Known::of($this->file)->points()->promises())->toHaveCount($open)->and(CallPack::of($this->file)['due'] ?? [])->toHaveCount($open);
})->with(['the person said Right' => ['right', 0], 'nobody looked at it' => [null, 1]]);

it('shows what both said yes to in a call while the page was still waiting for its yes', function () {
    $page = agreedYesPage($this->file, null, [agreedLine('p', $this->website, agreedMoney(5000))], '2026-12-02 10:00', until: 'sent');
    $asked = packSaid(packCall($this->file, '2026-12-09 10:00'), $this->website, 60_000, 'Can we say four thousand?', ['status' => 'offered', 'value' => ['kind' => 'amount', 'value' => 4000, 'unit' => 'riyal']]);
    $both = packDeal(packCall($this->file, '2026-12-10 10:00'), $this->website, 60_000, 'Okay, four thousand five hundred.', 4500);
    test()->travelTo(packTime('2026-12-12 10:00'));
    agreedAnswer($this->file, $page, 'yes');
    test()->travelTo(packTime('2026-12-25 11:00'));

    $known = Known::of($this->file);
    expect($known->deals[$this->website->id]['agreed_page']['id'])->toBe($page)->and(array_map(fn (array $one): ?string => $one['fact']['id'], $known->changes))->toBe([$both->id]);

    // What James only asked for before his own yes is answered by it.
    $both->delete();
    expect(Known::of($this->file)->changes)->toBe([])->and($asked->exists)->toBeTrue();
});

it('shows as open what was called off in a call before the late yes', function () {
    $logo = packTopic($this->file, 'logo-payment', 'promise', ['en' => 'Logo payment']);
    $page = agreedYesPage($this->file, null, [
        agreedLine('l', $logo, ['date' => '2026-12-28'], 'Logo payment', ['group' => 'tasks', 'who' => 'them', 'text' => ['en' => 'Pays for the logo']]), agreedLine('p', $this->website, agreedMoney(5000)),
    ], '2026-12-02 10:00', until: 'sent');
    $off = ['value' => ['kind' => 'scope', 'value' => 'cancelled'], 'verdict' => 'right', 'confirmed_at' => packTime('2026-12-09 12:00')];
    $call = packCall($this->file, '2026-12-09 10:00');
    packSaid($call, $logo, 60_000, 'I do not pay for the logo any more.', $off);
    $site = packSaid($call, $this->website, 70_000, 'We cancel the website.', $off);
    test()->travelTo(packTime('2026-12-12 10:00'));
    agreedAnswer($this->file, $page, 'yes');
    test()->travelTo(packTime('2026-12-25 11:00'));

    $known = Known::of($this->file);
    $pack = CallPack::of($this->file);
    expect(array_column($pack['confirmed'] ?? [], 'topic'))->toBe(['website'])->and($pack['due'] ?? [])->toBe([])->and($known->points()->promises())->toBe([])
        ->and($pack['open'])->toHaveCount(1)->and($pack['open'][0])->toMatchArray(['topic' => 'logo-payment', 'group' => 'tasks', 'by' => 'them', 'called_off' => true])->and($pack['open'][0])->not->toHaveKey('strength')
        // A price that was called off has its open change beside it.
        ->and($known->changes)->toHaveCount(1)->and($known->changes[0]['fact']['id'])->toBe($site->id)->and(agreedTopic($this->file)['change']['status'])->toBe('cancelled');
});
