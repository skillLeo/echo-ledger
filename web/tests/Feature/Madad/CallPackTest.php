<?php

declare(strict_types=1);

use App\Enums\SessionStatus;
use App\Enums\SourceApp;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientFact;
use App\Models\ClientRule;
use App\Models\ClientTopic;
use App\Models\User;
use App\Services\Madad\Agreed\Refused;
use App\Services\Madad\Pack\CallPack;
use App\Services\Madad\ProjectFacts;
use App\Services\Projects\ProjectTree;
use App\Services\Workspaces\Workspaces;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/Support/pack_world.php';

/*
| The call pack (docs/MADAD_PACK.md, App\Services\Madad\Pack\CallPack): what the checks of a call may know. A deal in it
| that is not sure makes a wrong warning in front of a client, and a pack of another person tells them somebody else's
| price. So most of these tests are about what is NOT in it.
*/

beforeEach(function (): void {
    assistRelaySetUp();
    packAllLookedAt();
});

/** @return array<string, mixed> */
function packOf(Client $file): array
{
    return json_decode((string) json_encode(CallPack::of($file->fresh())), true, flags: JSON_THROW_ON_ERROR);
}

/** @return array<string, mixed>|null */
function packTopicOf(Client $file, string $slug): ?array
{
    return collect(packOf($file)['topics'])->firstWhere('id', $slug);
}

/** The example on the page, which the tests of the checks read too. */
function packExample(): array
{
    preg_match('/^## 2\. An example.*?^```json\n(.+?)\n```$/ms', (string) file_get_contents(base_path('../docs/MADAD_PACK.md')), $found);

    return json_decode($found[1] ?? '', true, flags: JSON_THROW_ON_ERROR);
}

it('is the example of docs/MADAD_PACK.md, field by field', function () {
    $story = packStory();
    packDoor();
    $answer = packAsk($story['now']->id, $story['file']->id)->assertOk()->assertHeader('Cache-Control', 'no-store, private');

    $names = [$story['file']->id => 'p_james', $story['paper']->id => 'f_q2', 'n-c'.$story['file']->contacts()->value('id') => 'n-c1',
        'n-k'.$story['file']->keyterms()->value('id') => 'n-k1'];
    foreach (['first' => 'r_1dec', 'second' => 'r_8dec', 'third' => 'r_15dec'] as $call => $name) {
        $names[$story['calls'][$call]->id] = $name;
    }
    foreach (['facts' => 'k', 'rules' => 'r'] as $what => $letter) {
        foreach ($story[$what] as $name => $row) {
            $names[$row->id ?? $row] = "{$letter}_{$name}";
        }
    }
    $pack = json_decode(strtr($answer->getContent(), $names), true, flags: JSON_THROW_ON_ERROR);

    expect([$pack['workspace_id'], $pack['user_id']])->toBe([$story['file']->workspace_id, $story['user']->id])
        ->and([...$pack, 'workspace_id' => 12, 'user_id' => 31])->toBe(packExample());
});

it('has a deal only while nothing speaks against it', function (Closure $change, int|float|null $amount) {
    $story = packStory();
    $change($story);

    expect(packTopicOf($story['file'], 'website')['deal']['value']['value'] ?? null)->toBe($amount);
})->with([
    'the story as it is, with a call that runs now' => [fn (array $s) => null, 5000],
    'a call after it is still sent' => [fn (array $s) => packCall($s['file'], '2026-12-20 10:00', read: false)->update(['status' => SessionStatus::Uploading]), null],
    'a call after it is being written down' => [fn (array $s) => packCall($s['file'], '2026-12-20 10:00', read: false)->update(['status' => SessionStatus::Processing]), null],
    'a call after it is written down and not read' => [fn (array $s) => packCall($s['file'], '2026-12-20 10:00', read: false), null],
    'a call after it was read, then written down again' => [fn (array $s) => packNewWords($s['calls']['third']), null],
    'an unread call from before it' => [fn (array $s) => packCall($s['file'], '2026-11-25 10:00', read: false), 5000],
    'the person said "Right" after the unread call' => [function (array $s) {
        packCall($s['file'], '2026-12-20 10:00', read: false);
        $s['facts']['website']->update(['confirmed_at' => packTime('2026-12-21 09:00')]);
    }, 5000],
    'a call after it with no words at all' => [fn (array $s) => packCall($s['file'], '2026-12-20 10:00', read: false)->transcripts()->delete(), 5000],
    'a call after it that has nothing to read for facts' => [fn (array $s) => packRead(packCall($s['file'], '2026-12-20 10:00', read: false), state: 'skipped'), 5000],
    'an unread call of another file' => [fn (array $s) => packCall(Client::factory()->create(['user_id' => $s['user']->id]), '2026-12-20 10:00', read: false), 5000],
    'a yes to another price waits for the person' => [fn (array $s) => packDeal($s['calls']['third'], $s['topics']['website'], 1000, 'Four thousand five hundred.', 4500, ['status' => 'accepted', 'closed_by' => null, 'verdict' => null, 'confirmed_at' => null]), null],
    'somebody only said another price later' => [fn (array $s) => packSaid($s['calls']['third'], $s['topics']['website'], 1000, 'Four thousand.', ['value' => ['kind' => 'amount', 'value' => 4000, 'unit' => 'riyal']]), 5000],
    'the person said "Right" to a later price' => [fn (array $s) => packDoorOf($s)
        ->confirm(packDeal($s['calls']['third'], $s['topics']['website'], 1000, 'Four thousand eight hundred.', 4800, ['status' => 'accepted', 'closed_by' => null, 'verdict' => null, 'confirmed_at' => null])->id), 4800],
    'they called it off later' => [fn (array $s) => packDeal($s['calls']['third'], $s['topics']['website'], 1000, 'We leave the website.', 0, ['status' => 'cancelled', 'value' => null]), null],
    'it was "about five thousand"' => [fn (array $s) => $s['facts']['website']->update(['value' => ['kind' => 'amount', 'value' => 5000, 'unit' => 'riyal', 'soft' => true]]), null],
    'it is a day, which means another day by now' => [fn (array $s) => $s['facts']['website']->update(['value' => ['kind' => 'weekday', 'value' => 'thursday']]), null],
    'the person fixed a later price that was heard wrong' => [fn (array $s) => packDoorOf($s)
        ->fix(packDeal($s['calls']['third'], $s['topics']['website'], 1000, 'Four thousand fifty.', 4050, ['status' => 'accepted', 'closed_by' => null, 'verdict' => null, 'confirmed_at' => null])->id, 'It was 4,500.', ['kind' => 'amount', 'value' => 4500, 'unit' => 'riyal']), 4500],
    'the person picked it, not the later one' => [function (array $s) {
        packDeal($s['calls']['third'], $s['topics']['website'], 1000, 'Four thousand five hundred.', 4500, ['status' => 'accepted', 'closed_by' => null, 'verdict' => null, 'confirmed_at' => null]);
        packDoorOf($s)->choose($s['topics']['website']->id, $s['facts']['website']->id);
    }, 5000],
    'the person said that it is not important' => [fn (array $s) => packDoorOf($s)->notImportant($s['facts']['website']->id), null],
    'its words were edited and wait for the gates' => [fn (array $s) => $s['facts']['website']->update(['proof_state' => 'waiting']), null],
    'its call is in Trash' => [fn (array $s) => $s['calls']['first']->delete(), null],
    'its call was moved to another file' => [fn (array $s) => $s['calls']['first']->update(['client_id' => Client::factory()->create(['user_id' => $s['user']->id])->id]), null],
]);

it('gives the later of two asks the higher version, so the relay never keeps the older facts', function () {
    $story = packStory();
    $file = $story['file']->fresh();
    $later = null;
    packMeanwhile(fn (): bool => true, function () use ($story, &$later): void {
        test()->travel(1)->seconds();
        packDoorOf($story)->notImportant($story['facts']['website']->id);
        $later = packOf($story['file']);
    });
    $first = CallPack::of($file);
    expect($later['version'])->toBeGreaterThan($first['version'])->and(collect($later['topics'])->firstWhere('id', 'website'))->not->toHaveKey('deal');

    // And the higher version never has the older row of the file: it is changed after the address has found it. What it is
    // called stays here (names of a call, MA-10), old and new.
    packDoor();
    packMeanwhile(fn (QueryExecuted $query): bool => str_contains($query->sql, 'clients') && in_array($file->id, $query->bindings, true),
        fn () => Client::query()->whereKey($file->id)->update(['name' => 'James · Blue Dunes', 'kind' => 'supplier']));
    $asked = packAsk($story['now']->id, $file->id)->assertOk();
    expect($asked->json('kind'))->toBe('supplier')->and($asked->getContent())->not->toContain('Blue Dunes');
});

it('is sure of no deal when a later call is read at that very moment', function () {
    $story = packStory();
    $call = packCall($story['file'], '2026-12-20 10:00', read: false);
    // The pack has asked what waits for the person: nothing. Now the reading of the call saves a yes to another price and is done.
    packMeanwhile(fn (QueryExecuted $query): bool => in_array('accepted', $query->bindings, true), function () use ($story, $call): void {
        packDeal($call, $story['topics']['website'], 1000, 'Four thousand five hundred.', 4500, ['status' => 'accepted', 'closed_by' => null, 'verdict' => null, 'confirmed_at' => null]);
        packRead($call);
    });

    expect(packTopicOf($story['file'], 'website'))->not->toHaveKey('deal')
        ->and(packOf($story['file'])['read'])->toBe(['done' => 5, 'of' => 5]);
});

it('holds what the person fixed as the deal, with their own words as its proof, and the old value nowhere', function () {
    $story = packStory();
    packDoorOf($story)->fix($story['facts']['website']->id, 'It was 4,750 riyals.', ['kind' => 'amount', 'value' => 4750, 'unit' => 'riyal']);

    $pack = packOf($story['file']);
    $deal = collect($pack['topics'])->firstWhere('id', 'website')['deal'];
    expect($deal['value'])->toBe(['kind' => 'amount', 'value' => 4750, 'unit' => 'riyal'])
        ->and(array_column($deal['proof'], 'text'))->toBe(['It was 4,750 riyals.'])->and(array_column($deal['proof'], 'kind'))->toBe(['user'])
        ->and((string) json_encode($pack))->not->toContain('"value":5000');
});

/** @param  array<string, mixed>  $story */
function packDoorOf(array $story): ProjectFacts
{
    return ProjectFacts::of($story['file']->id, $story['file']->workspace_id, $story['user']->id);
}

/** The words of [$call] are written down again: a new final transcript, the old one is put aside. */
function packNewWords(CaptureSession $call): void
{
    $call->transcripts()->update(['kind' => 'previous']);
    factsTranscript($call);
}

it('keeps the newest price somebody only said beside the deal, for the first look', function () {
    $story = packStory();
    expect(packTopicOf($story['file'], 'website'))->not->toHaveKey('last');
    packSaid($story['calls']['third'], $story['topics']['website'], 1000, 'About four thousand.', ['said_by' => 'me', 'value' => ['kind' => 'amount', 'value' => 4000, 'unit' => 'riyal', 'soft' => true, 'per' => 'month']]);

    expect(packTopicOf($story['file'], 'website')['last'])->toBe(['value' => ['kind' => 'amount', 'value' => 4000, 'unit' => 'riyal', 'per' => 'month'], 'soft' => true, 'status' => 'said', 'by' => 'me', 'at' => '2026-12-15T10:00:01+03:00',
        'proof' => [['kind' => 'call', 'recording_id' => $story['calls']['third']->id, 'start_ms' => 1000, 'end_ms' => 4000, 'said_by' => 'me', 'quote' => 'About four thousand.', 'quote_lang' => 'en', 'at' => '2026-12-15T10:00:01+03:00', 'playable' => true]]]);
});

it('says how the newest value stood, and with which proof', function (Closure $change, array $last, array $quotes) {
    $story = packStory();
    $change($story);
    $topic = packTopicOf($story['file'], 'website');

    expect($topic)->not->toHaveKey('deal')
        ->and(array_diff_key($topic['last'], ['at' => 0, 'proof' => 0]))->toBe($last)
        ->and(array_column($topic['last']['proof'] ?? [], 'quote'))->toBe($quotes);
})->with(fn (): array => [
    'closed, and a later call is unread' => [fn (array $s) => packCall($s['file'], '2026-12-20 10:00', read: false),
        ['value' => ['kind' => 'amount', 'value' => 5000, 'unit' => 'riyal'], 'tax' => 'plus', 'status' => 'agreed', 'by' => 'them'], ['Five thousand for the website is fine.', 'Yes, agreed.']],
    'a yes that nobody confirmed' => [fn (array $s) => packDeal($s['calls']['third'], $s['topics']['website'], 1000, 'Four thousand five hundred.', 4500, ['status' => 'accepted', 'closed_by' => null, 'verdict' => null, 'confirmed_at' => null]),
        ['status' => 'accepted', 'by' => 'them'], []],
    'called off, without a number' => [fn (array $s) => packDeal($s['calls']['third'], $s['topics']['website'], 1000, 'We leave the website.', 0, ['status' => 'cancelled', 'value' => null]),
        ['status' => 'cancelled', 'by' => 'them'], ['We leave the website.', 'Yes, agreed.']],
    'about so much' => [function (array $s): void {
        $s['calls']['first']->delete();
        packSaid($s['calls']['third'], $s['topics']['website'], 1000, 'About six thousand.', ['value' => ['kind' => 'amount', 'value' => 6000, 'unit' => 'riyal', 'soft' => true]]);
    }, ['value' => ['kind' => 'amount', 'value' => 6000, 'unit' => 'riyal'], 'soft' => true, 'status' => 'said', 'by' => 'them'], ['About six thousand.']],
    'only in a paper' => [fn (array $s) => $s['calls']['first']->delete(), ['value' => ['kind' => 'amount', 'value' => 5500, 'unit' => 'SAR'], 'status' => 'said'], ['Website 5,500 SAR']],
]);

it('never has an older value as the last word', function (Closure $change, ?array $last) {
    $story = packStory();
    $change($story);
    $topic = packTopicOf($story['file'], 'website');

    expect($topic)->not->toHaveKey('deal')->and(isset($topic['last']) ? array_diff_key($topic['last'], ['at' => 0, 'proof' => 0]) : null)->toBe($last);
})->with(fn (): array => [
    'they called it off, and nobody confirmed it' => [fn (array $s) => packCalledOff($s['calls']['third'], $s['topics']['website']), ['status' => 'cancelled', 'by' => 'them']],
    'they called it off, and the person said "Right"' => [fn (array $s) => packDoorOf($s)->confirm(packCalledOff($s['calls']['third'], $s['topics']['website'])->id), ['status' => 'cancelled', 'by' => 'them']],
    'called off, with the number it was' => [fn (array $s) => packDeal($s['calls']['third'], $s['topics']['website'], 1000, 'We leave the five thousand.', 5000, ['status' => 'cancelled']), ['status' => 'cancelled', 'by' => 'them']],
    'they agreed on a weekday' => [fn (array $s) => packDoorOf($s)->confirm(packDeal($s['calls']['third'], $s['topics']['website'], 1000, 'On Thursday.', 0, ['status' => 'accepted', 'closed_by' => null, 'verdict' => null,
        'confirmed_at' => null, 'value' => ['kind' => 'weekday', 'value' => 'thursday']])->id), null],
    'somebody said a day, and the deal is not sure' => [function (array $s): void {
        packSaid($s['calls']['third'], $s['topics']['website'], 1000, 'Tomorrow.', ['value' => ['kind' => 'day', 'value' => 'tomorrow']]);
        packCall($s['file'], '2026-12-20 10:00', read: false);
    }, null],
    'it is inside another price now' => [fn (array $s) => packDoorOf($s)->confirm(packDeal($s['calls']['third'], $s['topics']['website'], 1000, 'The website is included.', 0, ['kind' => 'scope', 'status' => 'accepted', 'closed_by' => null,
        'verdict' => null, 'confirmed_at' => null, 'value' => ['kind' => 'scope', 'value' => 'included']])->id), null],
    'only that it has its own price' => [function (array $s): void {
        packSaid($s['calls']['third'], $s['topics']['website'], 1000, 'The website is separate.', ['kind' => 'scope', 'value' => ['kind' => 'scope', 'value' => 'own_price']]);
        packCall($s['file'], '2026-12-20 10:00', read: false);
    }, ['value' => ['kind' => 'amount', 'value' => 5000, 'unit' => 'riyal'], 'tax' => 'plus', 'status' => 'agreed', 'by' => 'them']],
]);

it('has nothing of a line when nobody knows who said it', function (array $more) {
    $story = packStory();
    $before = Arr::only(packOf($story['file']), ['topics', 'promises']);
    foreach (['website' => ['value' => ['kind' => 'amount', 'value' => 6000, 'unit' => 'riyal']], 'logo' => ['value' => ['kind' => 'day', 'value' => 'tomorrow', 'due' => '2026-12-16']]] as $topic => $value) {
        packSaid($story['calls']['third'], $story['topics'][$topic], 900_000, 'Who says this?', ['said_by' => null, 'speaker' => null, ...$value, ...$more]);
    }
    $after = Arr::only(packOf($story['file']), ['topics', 'promises']);

    // Without a side the line proves nothing. Once the person says that it is right it is their word, and still nobody's promise.
    expect($after['promises'])->toBe($before['promises'])->and($after['topics'] === $before['topics'])->toBe($more === []);
})->with(['heard' => [[]], 'and the person says it is right' => [['verdict' => 'right', 'confirmed_at' => '2026-12-16 10:00:00']]]);

it('says of a price that it stands apart only while the newest word about it says so', function (string $how, ?string $apart) {
    $story = packStory();
    packSaid($story['calls']['third'], $story['topics']['app'], 1000, 'About the app.', ['kind' => 'scope', 'value' => ['kind' => 'scope', 'value' => $how]]);

    expect(packTopicOf($story['file'], 'mobile-app')['apart']['how'] ?? null)->toBe($apart);
})->with([['not_included', 'not_included'], ['own_price', 'own_price'], ['included', null], ['cancelled', null]]);

it('counts a promise once for each side, with its newest day and its newest proofs', function () {
    $story = packStory();
    ['calls' => $calls, 'topics' => $topics, 'file' => $file] = $story;
    packSaid($calls['second'], $topics['logo'], 5000, 'Logo money soon.', ['value' => ['kind' => 'day', 'value' => 'next week']]);
    packSaid($calls['second'], $topics['logo'], 9000, 'For the logo, next week.', ['value' => ['kind' => 'day', 'value' => 'next week', 'due' => '2026-12-20']]);
    $mine = packSaid($calls['second'], $topics['logo'], 15_000, 'I send you the logo on Monday.', ['said_by' => 'me', 'speaker' => 'Me', 'value' => ['kind' => 'weekday', 'value' => 'monday']]);
    packSaid($calls['third'], null, 1000, 'I will call you.', ['kind' => 'promise']);

    $promises = packOf($file)['promises'];
    expect(array_column($promises, 'by'))->toBe(['them', 'me'])
        ->and(array_column($promises, 'times'))->toBe([4, 1])
        ->and($promises[0]['due'])->toBe('2026-12-27')
        ->and(array_column($promises[0]['proof'], 'start_ms'))->toBe([224_000, 9000, 5000])
        ->and($promises[1])->toMatchArray(['id' => $mine->id, 'topic' => 'logo-payment'])
        ->and($promises[1])->not->toHaveKey('due');

    // The day comes from the day reader only: other words are no day.
    packSaid($calls['third'], $topics['logo'], 900_000, 'The logo, soon.', ['value' => ['kind' => 'day', 'value' => 'soon', 'due' => 'soon']]);
    expect(packOf($file)['promises'][0]['due'] ?? null)->not->toBe('soon');
});

it('has no promise that was kept or taken back, nor one made before it was kept', function (array $end) {
    $story = packStory();
    $story['facts']['logo']->update($end);
    expect(packOf($story['file'])['promises'])->toBe([]);

    // Promised once more after that: open again, and only this one counts.
    packSaid($story['calls']['third'], $story['topics']['logo'], 900_000, 'The second logo, next week.');
    expect(array_column(packOf($story['file'])['promises'], 'times'))->toBe([1]);
})->with([
    'kept' => [['outcome' => 'kept', 'outcome_at' => '2026-12-20 10:00:00']],
    'taken back' => [['status' => 'cancelled', 'closed_by' => 'user', 'answer' => ['quote' => 'Okay.', 'start_ms' => 230_000]]],
]);

it('has no promise any more that somebody called off', function (Closure $change, array $open) {
    $story = packStory();
    packSaid($story['calls']['second'], $story['topics']['logo'], 5000, 'I send you the logo.', ['said_by' => 'me', 'speaker' => 'Me']);
    $change($story);

    expect(array_map(fn (array $promise): string => "{$promise['by']} {$promise['times']}", packOf($story['file'])['promises']))->toBe($open);
})->with([
    'nobody did' => [fn (array $s) => null, ['them 2', 'me 1']],
    'the one who promised' => [fn (array $s) => packCalledOff(packCall($s['file'], '2026-12-16 10:00'), $s['topics']['logo'], 'them'), ['me 1']],
    'the other one, who promised something too: that is what they take back' => [fn (array $s) => packCalledOff(packCall($s['file'], '2026-12-16 10:00'), $s['topics']['logo'], 'me'), ['them 2']],
    'the other one, whose own promise is kept' => [function (array $s): void {
        ClientFact::query()->where('said_by', 'me')->where('kind', 'promise')->firstOrFail()->update(['outcome' => 'kept', 'outcome_at' => now()]);
        packCalledOff(packCall($s['file'], '2026-12-16 10:00'), $s['topics']['logo'], 'me');
    }, []],
    'a deal that was called off, by the person themselves' => [fn (array $s) => packSaid(packCall($s['file'], '2026-12-16 10:00'), $s['topics']['logo'], 1000, 'You need not pay the logo.', ['said_by' => 'me', 'kind' => 'payment',
        'status' => 'cancelled', 'closed_by' => 'user', 'answer' => ['said_by' => 'them', 'quote' => 'Thank you.', 'start_ms' => 5000]]), ['them 2']],
    'before the newest one was made' => [fn (array $s) => packCalledOff(packCall($s['file'], '2026-12-02 10:00'), $s['topics']['logo'], 'them'), ['them 1', 'me 1']],
    'something else' => [fn (array $s) => packCalledOff(packCall($s['file'], '2026-12-16 10:00'), $s['topics']['app'], 'them'), ['them 2', 'me 1']],
    // Nobody said these: a paper has no side, and with one microphone a line may have none either.
    'a paper that says what one may do' => [fn (array $s) => packWritten($s['paper'], $s['topics']['logo'], 1, 'Orders for the logo can be cancelled within 14 days.', packOff()), ['them 2', 'me 1']],
    'a paper that says it is cancelled' => [fn (array $s) => packWritten($s['paper'], $s['topics']['logo'], 1, 'Logo payment: cancelled.', packOff()), ['them 2', 'me 1']],
    'a line nobody knows the speaker of' => [fn (array $s) => packSaid(packCall($s['file'], '2026-12-16 10:00'), $s['topics']['logo'], 1000, 'We cancel it.', packOff()), ['them 2', 'me 1']],
    'a paper, and the person says that it is right' => [fn (array $s) => packDoorOf($s)->confirm(packWritten($s['paper'], $s['topics']['logo'], 1, 'Logo payment: cancelled.', packOff())->id), []],
]);

it('brings no older promise back when the person said that the newest one is not important', function () {
    $story = packStory();
    ['calls' => $calls, 'topics' => $topics, 'file' => $file] = $story;
    packSaid($calls['second'], $topics['logo'], 5000, 'I send you the logo.', ['said_by' => 'me', 'speaker' => 'Me']);
    packDoorOf($story)->notImportant($story['facts']['logo']->id);
    $open = fn (): array => array_map(fn (array $promise): string => "{$promise['by']} {$promise['times']}", packOf($file)['promises']);
    expect($open())->toBe(['me 1']);

    // Also not one from an old call that is read only now. What they promise after it is open again.
    packSaid(packCall($file, '2026-11-28 10:00'), $topics['logo'], 1000, 'I pay the logo soon.');
    expect($open())->toBe(['me 1']);
    packSaid($calls['third'], $topics['logo'], 900_000, 'The second logo, next week.');
    expect($open())->toBe(['them 1', 'me 1']);

    // The call with that answer turns out to be somebody else's: it says nothing here any more.
    $calls['third']->update(['client_id' => Client::factory()->create(['user_id' => $story['user']->id])->id]);
    expect($open())->toBe(['me 1', 'them 2']);
});

it('knows which money a word means only when the file leaves no doubt', function (array $units, array $money) {
    $user = User::factory()->create();
    $file = Client::factory()->create(['user_id' => $user->id]);
    $call = packCall($file, '2026-12-01 10:00');
    foreach ($units as $n => $unit) {
        packSaid($call, null, 1000 * $n, 'A price.', ['kind' => 'price', 'value' => ['kind' => 'amount', 'value' => 100 + $n, 'unit' => $unit]]);
    }

    expect(packOf($file)['money'])->toBe($money);
})->with([
    'nothing said' => [[], []],
    'riyals, and the code on a paper' => [['riyal', 'SAR'], ['bare' => 'SAR', 'riyal' => 'SAR']],
    'riyals, and no code anywhere' => [['riyal'], ['bare' => 'riyal']],
    'riyals of two countries' => [['riyal', 'SAR', 'QAR'], []],
    'riyals and dollars' => [['riyal', 'SAR', 'USD'], ['riyal' => 'SAR', 'dollar' => 'USD']],
    'dirhams only' => [['AED'], ['bare' => 'AED', 'dirham' => 'AED']],
]);

it('lets no paper change which money a word means', function (array $said, ?string $rule, array $written, array $money) {
    ['file' => $file, 'paper' => $paper, 'topics' => $topics] = packStory();
    ClientFact::query()->where('client_id', $file->id)->delete();
    ClientRule::query()->where('client_id', $file->id)->delete();
    $call = packCall($file, '2026-12-01 10:00');
    foreach ($said as $n => $unit) {
        packSaid($call, null, 1000 * $n, 'A price.', ['kind' => 'price', 'value' => ['kind' => 'amount', 'value' => 100 + $n, 'unit' => $unit]]);
    }
    if ($rule !== null) {
        factsRule(['client' => $file], ['value' => ['kind' => 'amount', 'value' => 4000, 'unit' => $rule]]);
    }
    foreach ($written as $n => $unit) {
        packWritten($paper, $topics['website'], $n + 1, "The website costs 100 {$unit}.", ['kind' => 'price', 'value' => ['kind' => 'amount', 'value' => 100, 'unit' => $unit]]);
    }

    expect(packOf($file)['money'])->toBe($money);
})->with([
    'said in one money, and their paper has the riyals of another country' => [['riyal', 'SAR'], null, ['QAR'], ['bare' => 'SAR', 'riyal' => 'SAR']],
    'said in one money, and a paper in dollars' => [['SAR'], null, ['USD'], ['bare' => 'SAR', 'riyal' => 'SAR']],
    'only the rule has a code' => [['riyal'], 'SAR', ['OMR'], ['bare' => 'SAR', 'riyal' => 'SAR']],
    'nobody named a code: then the paper says it' => [['riyal'], null, ['SAR'], ['bare' => 'SAR', 'riyal' => 'SAR']],
    'nobody named a code, and two papers have two' => [['riyal'], null, ['SAR', 'QAR'], []],
    'two were said' => [['riyal', 'SAR', 'QAR'], 'SAR', [], []],
]);

it('gives the ears names, and never one with a number in it', function () {
    $user = User::factory()->create();
    $file = Client::factory()->create(['user_id' => $user->id, 'name' => 'خالد · Studio 54 · Blue Dunes', 'kind' => 'client', 'speaker_names' => ['1' => 'Sara Malik', '2' => 'خالد']]);
    foreach ([['Bilal Fifty', 'en'], ['بلال أحمد', 'ur'], ['Line 2', null]] as [$name, $language]) {
        $file->contacts()->create(['name' => $name, 'language' => $language]);
    }
    foreach (['Blue Dunes', 'Falcon CRM', 'iPhone 15', 'B2B Hub', '3ammar', 'Two hundred riyals'] as $term) {
        $file->keyterms()->create(['term' => $term]);
    }
    packTopic($file, 'nadia', 'person', ['en' => 'Nadia Hussain', 'ar' => 'نادية حسين'], madeBy: 'user');
    packTopic($file, 'agent-7', 'person', ['en' => 'Agent 7'], madeBy: 'user');

    $names = array_map(fn (array $name): array => array_diff_key($name, ['id' => 0]), packOf($file)['names']);
    expect($names)->toBe([
        // Only a contact of the file is known to be the other side of a call: Nadia and Sara may be anybody.
        ['kind' => 'person', 'contact' => true, 'ur' => 'بلال أحمد'],
        ['kind' => 'person', 'en' => 'Nadia Hussain', 'ar' => 'نادية حسين'],
        ['kind' => 'person', 'en' => 'Sara Malik'],
        ['kind' => 'person', 'ar' => 'خالد'],
        ['kind' => 'product', 'en' => 'Blue Dunes'],
        ['kind' => 'product', 'en' => 'Falcon CRM'],
    ])->and(array_unique(array_column(packOf($file)['names'], 'id')))->toHaveCount(6);
});

it('leaves out the oldest when there is too much, and says so', function () {
    $story = packStory();
    expect(packOf($story['file']))->not->toHaveKey('cut');

    $story['topics']['website']->update(['words' => ['en' => array_map(fn (int $n): string => "word{$n}", range(1, 25)), 'ar' => []]]);
    $pack = packOf($story['file']);
    expect($pack['cut'])->toBeTrue()->and(collect($pack['topics'])->firstWhere('id', 'website')['words'])->toBe(['en' => array_map(fn (int $n): string => "word{$n}", range(1, 20))]);

    // 210 more topics, each spoken of after the one before, the last ones with a lot of words: 200 stay, or what fits in 256 KiB.
    $everything = packTopic($story['file'], 'everything', 'scope', ['en' => 'Everything'], madeBy: 'user');
    foreach (range(1, 210) as $n) {
        $topic = packTopic($story['file'], "part-{$n}", 'price', ['en' => "Part {$n}"]);
        packSaid($story['calls']['third'], $topic, 1_000_000 + $n, 'This part is one hundred riyals.', ['value' => ['kind' => 'amount', 'value' => 100, 'unit' => 'riyal']]);
        if (in_array($n, [1, 210], true)) {
            $everything->cover($topic);
        }
    }
    $pack = packOf($story['file']);
    $ids = array_column($pack['topics'], 'id');
    expect($ids)->toHaveCount(200)->and($pack['cut'])->toBeTrue()->and($ids)->toContain('part-210')->not->toContain('part-1')->not->toContain('mobile-app')
        // The two topics of the rules are as old and stay, at their own place: a rule without its topic would be silent.
        ->and(array_slice($ids, -2))->toBe(['website', 'discount'])->and(array_column($pack['private']['rules'], 'topic'))->toBe(['discount', 'website'])
        ->and(collect($pack['topics'])->firstWhere('id', 'everything')['holds'])->toBe(['part-210']);

    ClientFact::query()->withoutGlobalScopes()->where('client_id', $story['file']->id)->where('start_ms', '>', 1_000_150)->with('topic')->get()
        ->each(fn (ClientFact $fact) => $fact->topic->update(['names' => ['en' => Str::repeat('long name ', 600)]]));
    $pack = packOf($story['file']);
    expect(strlen((string) json_encode($pack, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)))->toBeLessThanOrEqual(256 * 1024)
        ->and(count($pack['topics']))->toBeGreaterThan(30)->toBeLessThan(60)->and($pack['cut'])->toBeTrue();
});

it('says that something was left out, whichever of the lists is too long', function (string $list, int $most, Closure $add) {
    $story = packStory();
    $pack = packOf($story['file']);
    $length = fn (array $pack): int => count($list === 'rules' ? $pack['private']['rules'] : $pack[$list]);
    $add($story, $most - $length($pack));
    expect($length($pack = packOf($story['file'])))->toBe($most)->and($pack)->not->toHaveKey('cut');

    $add($story, 1);
    expect($length($pack = packOf($story['file'])))->toBe($most)->and($pack['cut'])->toBeTrue();
})->with([
    'promises' => ['promises', 100, function (array $s, int $more): void {
        foreach (range(1, $more) as $n) {
            packSaid($s['calls']['second'], packTopic($s['file'], 'p-'.Str::random(8), 'promise', ['en' => 'Something']), 1_000_000 + $n, 'I do it.');
        }
    }],
    'names' => ['names', 400, function (array $s, int $more): void {
        foreach (range(1, $more) as $n) {
            $s['file']->contacts()->create(['name' => Str::of(Str::random(12))->replaceMatches('/\d/', 'x')->ucfirst()->toString(), 'language' => 'en']);
        }
    }],
    'rules' => ['rules', 50, function (array $s, int $more): void {
        foreach (range(1, $more) as $n) {
            factsRule(['client' => $s['file']], ['op' => 'at_least', 'topic_id' => $s['topics']['app']->id, 'text' => "Not below {$n}", 'value' => ['kind' => 'amount', 'value' => $n, 'unit' => 'riyal']]);
        }
    }],
]);

it('leaves room for the topics, however much was promised', function () {
    $story = packStory();
    foreach (range(1, 60) as $n) {
        $topic = packTopic($story['file'], "p-{$n}", 'promise', ['en' => "Part {$n}"]);
        foreach (['first', 'second', 'third'] as $call) {
            packSaid($story['calls'][$call], $topic, 1_000_000 + $n, mb_substr(Str::repeat('سأرسل لك الملف الأسبوع القادم إن شاء الله ', 20), 0, 500));
        }
    }
    $pack = packOf($story['file']);
    $size = fn (array $part): int => strlen((string) json_encode($part, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    expect($size($pack['promises']))->toBeLessThanOrEqual(64 * 1024)->toBeGreaterThan(56 * 1024)->and($pack['cut'])->toBeTrue()
        ->and($size($pack))->toBeLessThanOrEqual(256 * 1024)->and($pack['topics'])->toHaveCount(65);
});

it('leaves out a rule whose topic it does not know, and never holds the whole file to it', function () {
    $story = packStory();
    // The topics are read. Now the person writes a rule about a new one.
    packMeanwhile(fn (QueryExecuted $query): bool => str_contains($query->sql, 'client_topics'), function () use ($story): void {
        $fee = packDoorOf($story)->saveTopic('late-fee', 'price', ['en' => 'Late fee'], 'user');
        packDoorOf($story)->addRule(['kind' => 'price', 'op' => 'at_most', 'value' => ['kind' => 'amount', 'value' => 200, 'unit' => 'SAR'], 'text' => 'Late fee at most 200', 'topic_id' => $fee]);
    });

    expect(array_column(packOf($story['file'])['private']['rules'], 'text'))->toBe(['No discount over 700', 'Never below 4,321 riyals'])
        ->and(packOf($story['file'])['private']['rules'][0])->toMatchArray(['text' => 'Late fee at most 200', 'topic' => 'late-fee']);

    // And one whose topic is alone larger than the whole pack goes with it.
    $story['topics']['website']->update(['names' => ['en' => Str::repeat('long name ', 30_000)]]);
    $pack = packOf($story['file']);
    expect($pack['cut'])->toBeTrue()->and(array_diff(array_column($pack['private']['rules'], 'topic'), array_column($pack['topics'], 'id')))->toBe([])
        ->and(array_column($pack['private']['rules'], 'text'))->not->toContain('Never below 4,321 riyals')
        // The relay does not know that rule now, so it is told that there is one.
        ->and($pack['silent_rule'])->toBeTrue()->and(strlen((string) json_encode($pack, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)))->toBeLessThanOrEqual(256 * 1024);
});

it('holds only rules that something said in a call can break', function () {
    ['file' => $file, 'topics' => $topics] = packStory();
    $rule = fn (string $op, ?array $value, bool $aboutTopic, string $text): array => [$text, factsRule(['client' => $file], ['op' => $op, 'value' => $value, 'topic_id' => $aboutTopic ? $topics['app']->id : null, 'text' => $text])];
    $rule('never', null, false, 'Never like last time'); // Neither what nor about what.
    $rule('at_least', null, true, 'Not below what we said');
    $rule('at_most', ['kind' => 'duration', 'unit' => 'week'], true, 'Not above some weeks');
    $rule('at_least', ['kind' => 'scope', 'value' => 'included'], true, 'Not below included');
    $rule('never', ['kind' => 'duration', 'unit' => 'installment'], false, 'Never in instalments');
    $rule('never', null, true, 'Never the app');
    $rules = CallPack::of($file)['private']['rules'];

    expect(array_column($rules, 'text'))->toBe(['Never the app', 'Never in instalments', 'No discount over 700', 'Never below 4,321 riyals'])
        ->and(array_intersect_key($rules[1], ['topic' => 0, 'value' => 0, 'op' => 0]))->toBe(['op' => 'never', 'value' => ['kind' => 'duration', 'unit' => 'installment']])
        ->and($rules[0]['topic'])->toBe('mobile-app')->and($rules[0])->not->toHaveKey('value');
});

it('shows a private rule in one place only, and nothing else tells that there is one', function () {
    $story = packStory();
    $with = packOf($story['file']);
    expect(array_column($with['private']['rules'], 'text'))->toBe(['No discount over 700', 'Never below 4,321 riyals'])
        ->and(array_column($with['private']['rules'], 'topic'))->toBe(['discount', 'website'])
        // Nobody spoke of a discount yet: the topic is there with its words, so that a line about it is still found.
        ->and(collect($with['topics'])->firstWhere('id', 'discount'))->toBe(['id' => 'discount', 'kind' => 'price', 'names' => ['en' => 'Discount', 'ar' => 'الخصم'], 'words' => ['en' => ['discount', 'less'], 'ar' => ['خصم']]]);

    ClientRule::query()->withoutGlobalScopes()->delete();
    $without = packOf($story['file']);
    expect(array_diff_key($without, ['private' => 0]))->toBe(array_diff_key($with, ['private' => 0]))
        ->and($without['private'])->toBe(['rules' => []])
        ->and((string) json_encode(array_diff_key($with, ['private' => 0])))->not->toContain('"value":4321')->not->toContain('4,321')->not->toContain('"value":700')->not->toContain('over 700');
});

it('holds nothing any more that was deleted, moved, renamed or taken back a moment ago', function () {
    $story = packStory();
    ['file' => $file, 'topics' => $topics, 'calls' => $calls] = $story;
    packDoor();
    $ask = fn (): string => (string) packAsk($story['now']->id, $file->id)->assertOk()->getContent();
    $offer = 'Fifty percent before we start.';
    expect($ask())->toContain('Five thousand for the website', 'separate price', 'The logo, next week', $offer, 'James Carter', 'Never below 4,321', 'Website');

    $calls['first']->delete();
    expect($ask())->not->toContain('Five thousand for the website');
    $story['paper']->delete();
    expect($ask())->not->toContain('separate price');
    $calls['third']->update(['client_id' => Client::factory()->create(['user_id' => $story['user']->id])->id]);
    expect($ask())->not->toContain('The logo, next week');
    $story['facts']['payment']->update(['verdict' => 'not_important']);
    expect($ask())->not->toContain($offer);
    $file->contacts()->delete();
    expect($ask())->not->toContain('James Carter');
    $topics['website']->update(['names' => ['en' => 'Online shop']]);
    expect($ask())->toContain('Online shop')->not->toContain('"Website"');
    ClientRule::query()->withoutGlobalScopes()->delete();
    // Nothing is left that says why this file has such a topic.
    expect($ask())->not->toContain('Never below 4,321')->not->toContain('Online shop');

    app(ProjectTree::class)->delete($file->fresh(), $story['user']);
    packAsk($story['now']->id, $file->id)->assertNotFound();
});

it('forgets the people and topics of a call that is not in the file any more', function (Closure $change, bool $there) {
    $story = packStory();
    $call = packCall($story['file'], '2026-12-16 10:00');
    $omar = packTopic($story['file'], 'omar-haddad', 'person', ['en' => 'Omar Haddad']);
    $loan = packTopic($story['file'], 'villa-loan', 'payment', ['en' => 'Loan for the villa']);
    packSaid($call, $omar, 1000, 'Omar Haddad signs it.');
    packSaid($call, $loan, 2000, 'The loan is nine thousand.', ['value' => ['kind' => 'amount', 'value' => 9000, 'unit' => 'SAR']]);
    $change($story, $call, $omar, $loan);
    $pack = packOf($story['file']);

    expect(in_array('Omar Haddad', array_column($pack['names'], 'en'), true))->toBe($there)
        ->and(array_values(array_intersect(array_column($pack['topics'], 'id'), ['omar-haddad', 'villa-loan'])))->toHaveCount($there ? 2 : 0);
})->with([
    'it is there' => [fn () => null, true],
    'it was moved' => [fn (array $s, CaptureSession $call) => $call->update(['client_id' => Client::factory()->create(['user_id' => $s['user']->id])->id]), false],
    'it is in Trash' => [fn (array $s, CaptureSession $call) => $call->delete(), false],
    'the person confirmed the names before' => [function (array $s, CaptureSession $call, ClientTopic ...$topics): void {
        array_map(fn (ClientTopic $topic) => $topic->update(['confirmed_at' => now()]), $topics);
        $call->delete();
    }, true],
    'the person wrote a rule about them before' => [function (array $s, CaptureSession $call, ClientTopic ...$topics): void {
        array_map(fn (ClientTopic $topic) => factsRule(['client' => $s['file']], ['op' => 'never', 'value' => null, 'topic_id' => $topic->id]), $topics);
        $call->delete();
    }, true],
]);

it('opens a file only for a call that runs, of the same person in the same workspace, and only when it is named', function () {
    $files = factsTwoOfEverything();
    packDoor();
    $calls = [];
    foreach ($files as $name => $w) {
        $calls[$name] = CaptureSession::factory()->open()->create(['user_id' => $w['user']->id, 'workspace_id' => $w['client']->workspace_id, 'client_id' => $w['client']->id,
            'caller_name' => $w['client']->name, 'title' => $w['client']->name])->id;
    }
    $opened = 0;
    foreach ($files as $name => $w) {
        foreach ($files as $other => $o) {
            $answer = packAsk($calls[$name], $o['client']->id);
            if (substr($name, 0, 2) === substr($other, 0, 2)) {
                expect(factsForeignMarkers($answer->assertOk()->assertHeader('Cache-Control', 'no-store, private')->getContent(), $files, $other))->toBe([], "{$name} with {$other}")
                    ->and($answer->getContent())->toContain("MARKFACT{$other}", "MARKRULE{$other}")
                    ->and($answer->json())->toMatchArray(['file_id' => $o['client']->id, 'workspace_id' => $w['client']->workspace_id, 'user_id' => $w['user']->id]);
                $opened++;
            } else {
                expect(factsForeignMarkers($answer->assertNotFound()->getContent(), $files, 'none'))->toBe([]);
            }
        }
        // The call is filed in it, and the one who calls has its name: the file still opens only when it is named.
        foreach ([packAsk($calls[$name], null), packAsk(null, $w['client']->id), packAsk($calls[$name], $w['client']->name), packAsk($w['client']->id, $calls[$name])] as $answer) {
            expect($answer->status())->toBeIn([404, 422])->and(factsForeignMarkers($answer->getContent(), $files, 'none'))->toBe([]);
        }
    }
    expect($opened)->toBe(16);

    // A call that is over, also one that still waits for the person to keep it, and one in Trash.
    ['session' => $over, 'client' => $file] = $files['A1X'];
    $over->update(['status' => SessionStatus::Recording]);
    expect($over->ended_at)->not->toBeNull();
    packAsk($over->id, $file->id)->assertNotFound();
    foreach ([SessionStatus::Completed, SessionStatus::Processing, SessionStatus::Uploading] as $status) {
        foreach ([now(), null] as $ended) {
            $over->update(['status' => $status, 'ended_at' => $ended]);
            packAsk($over->id, $file->id)->assertNotFound();
        }
    }
    CaptureSession::acrossPeople()->whereKey($calls['A1X'])->firstOrFail()->delete();
    packAsk($calls['A1X'], $file->id)->assertNotFound();
});

it('gives a teammate nothing of a file that was shared with them', function () {
    $story = packStory();
    packDoor();
    $mate = User::factory()->create();
    app(Workspaces::class)->addMember($story['file']->workspace, $mate);
    $theirs = CaptureSession::factory()->open()->create(['user_id' => $mate->id, 'workspace_id' => $story['file']->workspace_id, 'client_id' => $story['file']->id]);

    packAsk($theirs->id, $story['file']->id)->assertNotFound();
});

it('writes nothing, and asks the database as often for many facts as for few', function () {
    $story = packStory();
    packDoor();
    $asked = function () use ($story): array {
        DB::flushQueryLog();
        DB::enableQueryLog();
        packAsk($story['now']->id, $story['file']->id)->assertOk();
        DB::disableQueryLog();

        // The settings are read once for all, not for a fact.
        return array_values(array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $query): bool => ! str_contains($query, 'settings')));
    };
    // What one process reads once (the workspace, its plan) is read in the first ask.
    $asked();
    $few = $asked();
    foreach (range(1, 60) as $n) {
        $call = $n % 6 === 0 ? packCall($story['file'], '2026-12-0'.(2 + $n % 5).' 08:00') : $story['calls']['second'];
        packSaid($call, $story['topics'][['website', 'app', 'logo'][$n % 3]], 2_000_000 + $n, 'Something more.', ['value' => ['kind' => 'amount', 'value' => 10 + $n, 'unit' => 'riyal']]);
    }
    $many = $asked();

    // How far the reading is, is asked once: for the calls and for the papers.
    expect(count($many))->toBe(count($few))->and(count($few))->toBeLessThan(30)
        ->and(array_filter($many, fn (string $query): bool => str_contains($query, 'from "client_fact_sources"') || str_contains($query, 'from `client_fact_sources`')))->toHaveCount(2)
        ->and(array_values(array_filter($many, fn (string $query): bool => ! str_starts_with($query, 'select'))))->toBe([]);
});

it('takes a voice note for what it is', function () {
    $story = packStory();
    $note = packCall($story['file'], '2026-12-22 10:00', app: SourceApp::VoiceNote);
    packSaid($note, $story['topics']['logo'], 2000, 'I pay the logo tomorrow.', ['value' => ['kind' => 'day', 'value' => 'tomorrow', 'due' => '2026-12-23']]);

    expect(packOf($story['file'])['promises'][0]['proof'][0])->toMatchArray(['kind' => 'voice_note', 'recording_id' => $note->id, 'said_by' => 'them', 'playable' => true]);
});

it('gives the engines the names on a page that both agreed on, and never a price, a day or a number of it', function () {
    require_once __DIR__.'/Support/agreed_world.php';
    pageSwitch(true);
    $file = packStory()['file'];
    $lines = fn (string $mark): array => array_map(fn (string $id, string $label): array => agreedLine($id, null, agreedMoney(7000), $label), ['a', 'b', 'c'], ["{$mark} Portal", "{$mark} 12", "{$mark} Monday"]);
    // A name with a price or a date in it never comes onto a page.
    foreach ([['Zerqan 7,000 SAR', agreedMoney(7000)], ['Zerqan 14 January', ['date' => '2027-01-14']]] as [$label, $value]) {
        expect(fn () => agreedYesPage($file, null, [agreedLine('a', null, $value, $label)], '2026-12-02 09:00'))->toThrow(Refused::class);
    }
    agreedYesPage($file, null, $lines('Zerqan'), '2026-12-02 10:00');
    foreach (['draft' => 'Wadqan', 'sent' => 'Sarqan', 'changes' => 'Tarqan', 'no' => 'Narqan', 'back' => 'Barqan'] as $until => $mark) {
        agreedYesPage($file, null, $lines($mark), '2026-12-03 10:00', $until);
    }
    $other = Client::factory()->create(['user_id' => $file->user_id, 'workspace_id' => $file->workspace_id]);
    agreedYesPage($other, null, $lines('Farqan'), '2026-12-03 10:00');

    $names = packOf($file)['names'];
    $all = json_encode($names, JSON_UNESCAPED_UNICODE);
    expect(array_values(array_filter(array_column($names, 'en'), fn (string $name): bool => str_contains($name, 'Zerqan'))))->toBe(['Zerqan Portal'])
        ->and(array_column($names, 'en'))->toContain('James')
        ->and($all)->not->toMatch('/Wadqan|Sarqan|Tarqan|Narqan|Barqan|Farqan/')->not->toMatch('/7[,.]?000|700000|Zerqan 12|Monday|Zerqan (for|by)/i');

    pageSwitch(false);
    expect(json_encode(packOf($file)['names']))->not->toContain('Zerqan');
});
