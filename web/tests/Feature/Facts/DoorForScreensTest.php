<?php

declare(strict_types=1);

use App\Models\CaptureSession;
use App\Models\ClientAgreement;
use App\Models\ClientFact;
use App\Models\ClientTopic;
use App\Services\Madad\ProjectFacts;
use Illuminate\Database\Query\Grammars\MariaDbGrammar;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/Support/fact_world.php';

/*
| What the screens ask of the one door (App\Services\Madad\ProjectFacts): one fact, what was heard in a call, Right, Fix,
| Not important, which of two values is right, a rule written anew, an agreement that went out. Of two presses at one moment one wins, and never do two values
| stand for one topic.
*/

const SCREENS_CLOSED = ['status' => 'agreed', 'closed_by' => 'read_back'];

function screensDoor(array $w): ProjectFacts
{
    return ProjectFacts::of($w['client']->id, (int) $w['client']->workspace_id, (int) $w['user']->id);
}

/** @return array<string, mixed> */
function screensAmount(int $riyals): array
{
    return ['kind' => 'amount', 'value' => $riyals, 'unit' => 'SAR'];
}

/**
 * [$riyals] for [$topic] in the call of [$w], on [$day] of the last 30 days: the other side said yes, and it waits for the
 * person.
 *
 * @param  array<string, mixed>  $more
 */
function screensYes(array $w, ?string $topic, int $day, int $riyals, array $more = []): string
{
    return (string) screensDoor($w)->addFact(['topic_id' => $topic, 'kind' => 'price', 'status' => 'accepted', 'said_by' => 'them', 'source_type' => 'call', 'capture_session_id' => $w['session']->id,
        'transcript_id' => $w['transcript']->id, 'segment_index' => $day, 'start_ms' => $day * 1000, 'end_ms' => $day * 1000 + 900, 'quote' => "{$riyals} riyals", 'answer' => ['quote' => 'yes'],
        'value' => screensAmount($riyals), 'happened_at' => now()->subDays(30 - $day), 'made_by' => 'after_call', ...$more]);
}

/** @return array<string, mixed> the value that stands for each topic */
function screensDeals(array $w): array
{
    return array_map(fn (array $row): mixed => $row['value']['value'] ?? null, screensDoor($w)->deal());
}

function screensFact(string $id): ClientFact
{
    return ClientFact::query()->findOrFail($id);
}

/** @return array{array<string, mixed>, ProjectFacts, string} one file, its door and the topic of its website's price */
function screensWorld(): array
{
    $w = factsWorld();
    $door = screensDoor($w);

    return [$w, $door, $door->saveTopic('website-price', 'price', ['en' => 'Website'], 'code')];
}

it('gives one fact as it stands now, also one that the person answered or another one replaced', function () {
    [$w, $door, $topic] = screensWorld();
    $heard = screensYes($w, $topic, 9, 5000);
    expect($door->fact($heard))->toEqual($door->waiting()[0])->toMatchArray(['id' => $heard, 'verdict' => null, 'replaced_by' => null]);

    $typed = (string) $door->fix($heard, '4,500', screensAmount(4500));
    expect($door->fact($heard))->toMatchArray(['verdict' => 'fixed', 'replaced_by' => $typed, 'value' => screensAmount(5000)])
        ->and($door->fact($typed))->toMatchArray(['verdict' => null, 'replaced_by' => null, 'value' => screensAmount(4500), 'status' => 'agreed']);
    $door->notImportant($typed);
    expect($door->fact($typed)['verdict'] ?? null)->toBe('not_important')->and($door->fact((string) Str::ulid()))->toBeNull();

    // Its call goes to Trash: nothing opens it. What the person typed needs no call.
    CaptureSession::query()->findOrFail($w['session']->id)->delete();
    expect($door->fact($heard))->toBeNull()->and($door->fact($typed))->not->toBeNull();
});

it('gives what was heard in one call, with what the person answered, and how far its words are read', function () {
    [$w, $door, $topic] = screensWorld();
    $call = $w['session']->id;
    expect($door->heardIn($call))->toBe(['state' => null, 'facts' => []]);

    $read = ['text_hash' => 'h1', 'reader' => 'kf-1', 'prompt' => 'p-1'];
    $source = ['source_type' => 'call', 'capture_session_id' => $call, 'transcript_id' => $w['transcript']->id];
    $taken = $door->takeToRead($source, $read);
    expect($door->heardIn($call)['state'])->toBe('reading');
    $first = screensYes($w, $topic, 3, 5000);
    $second = screensYes($w, $topic, 9, 5200);
    $third = screensYes($w, $topic, 12, 700);
    $door->wasRead($taken, 'read', ['kept' => 3]);

    // Another call of the same file, and one of another file of the same person.
    $other = CaptureSession::factory()->create(['user_id' => $w['user']->id, 'client_id' => $w['client']->id, 'workspace_id' => $w['client']->workspace_id]);
    $elsewhere = factsWorld($w['user']);
    $there = screensYes([...$w, 'session' => $other, 'transcript' => factsTranscript($other)], $topic, 20, 6000);
    screensYes($elsewhere, null, 21, 6100);
    factsSource($elsewhere);

    // What the person answers stays in its place; what they typed was not heard in the call.
    $door->fix($first, '4,900', screensAmount(4900));
    $door->notImportant($second);
    $heard = $door->heardIn($call);
    expect($heard['state'])->toBe('read')
        ->and(array_map(fn (array $row): array => [$row['id'], $row['verdict']], $heard['facts']))->toBe([[$third, null], [$second, 'not_important'], [$first, 'fixed']])
        ->and($heard['facts'][0])->toEqual($door->fact($third))
        ->and(array_column($door->heardIn($other->id)['facts'], 'id'))->toBe([$there])
        ->and($door->heardIn($elsewhere['session']->id))->toBe(['state' => null, 'facts' => []]);

    // It is written down anew: nobody read these words yet, and the old lines are not there to open.
    $w['transcript']->update(['kind' => 'previous']);
    factsTranscript($w['session']);
    expect($door->heardIn($call))->toBe(['state' => null, 'facts' => []]);
});

it('puts what the person types in place of what was heard, and keeps the old one readable', function (array $heard, string $status) {
    [$w, $door, $topic] = screensWorld();
    $old = screensYes($w, $topic, 9, 5000, $heard);
    $was = screensFact($old);

    $new = $door->fix($old, 'It was 4,500 riyals.', screensAmount(4500), 'en', 'kf-1');
    $row = screensFact((string) $new);
    expect($row->only(['status', 'source_type', 'made_by', 'topic_id', 'kind', 'said_by', 'quote', 'value', 'language', 'reader', 'verdict', 'replaced_at', 'capture_session_id']))->toBe([
        'status' => $status, 'source_type' => 'user', 'made_by' => 'user', 'topic_id' => $topic, 'kind' => 'price', 'said_by' => 'them', 'quote' => 'It was 4,500 riyals.',
        'value' => screensAmount(4500), 'language' => 'en', 'reader' => 'kf-1', 'verdict' => null, 'replaced_at' => null, 'capture_session_id' => null,
    ])
        ->and($row->closed_by)->toBe($status === 'agreed' ? 'user' : null)
        ->and($row->happened_at->equalTo($was->happened_at))->toBeTrue()
        ->and($row->confirmed_at)->not->toBeNull()
        ->and(screensFact($old)->only(['verdict', 'replaced_by', 'status', 'quote', 'value']))->toBe(['verdict' => 'fixed', 'replaced_by' => $new, 'status' => $was->status, 'quote' => '5000 riyals', 'value' => $was->value])
        ->and(screensDeals($w))->toBe($status === 'agreed' ? [$topic => 4500] : [])
        ->and($door->waiting())->toBe([])->and(array_column($door->counts()['to_settle'], 'what'))->not->toContain('yes_waits')
        ->and(array_column($door->facts(), 'id'))->toEqualCanonicalizing([$old, $new]);
})->with([
    'a yes that waited' => [[], 'agreed'],
    'a deal' => [SCREENS_CLOSED, 'agreed'],
    'a deal that was called off' => [['status' => 'cancelled', 'closed_by' => 'read_back', 'value' => null], 'agreed'],
    'an offer' => [['status' => 'offered', 'answer' => null], 'offered'],
    'what one side said' => [['status' => 'said', 'answer' => null], 'said'],
]);

it('lets a correction of an older price stand behind the newer one', function () {
    [$w, $door, $topic] = screensWorld();
    $first = screensYes($w, $topic, 3, 5000, SCREENS_CLOSED);
    $later = screensYes($w, $topic, 20, 6000, SCREENS_CLOSED);

    $fixed = (string) $door->fix($first, '5,500', screensAmount(5500));
    expect(screensDeals($w))->toBe([$topic => 6000])
        ->and(screensFact($first)->replaced_by)->toBe($fixed)
        ->and(screensFact($fixed)->replaced_by)->toBe($later);
});

it('lets one of two presses win, whichever comes first', function (string $first, string $second, bool $wins, ?int $stands) {
    [$w, $door, $topic] = screensWorld();
    $fact = screensYes($w, $topic, 9, 5000);
    $press = fn (string $button): mixed => match ($button) {
        'right' => $door->confirm($fact),
        'fix' => $door->fix($fact, '4,500', screensAmount(4500)),
        'fix again' => $door->fix($fact, '4,000', screensAmount(4000)),
        'not important' => $door->notImportant($fact),
    };
    $one = $press($first);
    $two = $press($second);

    expect((bool) $one)->toBeTrue()->and((bool) $two)->toBe($wins)
        ->and(screensDeals($w))->toBe($stands === null ? [] : [$topic => $stands])
        ->and($door->waiting())->toBe([])
        ->and(ClientFact::query()->standing()->count())->toBe($stands === null ? 0 : 1)
        // A button that sends twice is one correction.
        ->and($first === 'fix' && $second === 'fix' ? $one === $two && ClientFact::query()->count() === 2 : true)->toBeTrue();
})->with([
    'Right, then Fix' => ['right', 'fix', true, 4500],
    'Fix, then Right' => ['fix', 'right', false, 4500],
    'Fix, then Not important' => ['fix', 'not important', false, 4500],
    'Fix twice, the same' => ['fix', 'fix', true, 4500],
    'Fix twice, two values' => ['fix', 'fix again', false, 4500],
    'Right, then Not important' => ['right', 'not important', true, null],
    'Not important, then Right' => ['not important', 'right', true, 5000],
    'Not important, then Fix' => ['not important', 'fix', true, 4500],
    'Right twice' => ['right', 'right', true, 5000],
]);

it('takes a correction of a correction, and one of a fact without a topic', function () {
    [$w, $door, $topic] = screensWorld();
    $typed = (string) $door->fix(screensYes($w, $topic, 9, 5000), '4,500', screensAmount(4500));
    $again = (string) $door->fix($typed, '4,600', screensAmount(4600));
    expect(screensDeals($w))->toBe([$topic => 4600])->and(screensFact($typed)->only(['verdict', 'replaced_by']))->toBe(['verdict' => 'fixed', 'replaced_by' => $again]);

    $loose = screensYes($w, null, 9, 700, ['kind' => 'other']);
    $fixed = (string) $door->fix($loose, '750', screensAmount(750));
    expect(screensFact($loose)->replaced_by)->toBe($fixed)->and(array_column($door->waiting(), 'id'))->not->toContain($loose)->and(screensFact($fixed)->topic_id)->toBeNull();
});

it('takes no correction without words, and none without a value where there was one', function (string $text, ?array $value) {
    [$w, $door, $topic] = screensWorld();
    $fact = screensYes($w, $topic, 9, 5000);

    expect(fn () => $door->fix($fact, $text, $value))->toThrow(LogicException::class)
        ->and(ClientFact::query()->count())->toBe(1)->and(screensFact($fact)->verdict)->toBeNull();
})->with(['no words' => ['  ', ['kind' => 'amount', 'value' => 1, 'unit' => 'SAR']], 'no value' => ['a little less', null]]);

it('answers nothing about a fact whose proof does not open any more', function () {
    [$w, $door, $topic] = screensWorld();
    $fact = screensYes($w, $topic, 9, 5000);
    CaptureSession::query()->findOrFail($w['session']->id)->delete();
    $before = DB::table('client_facts')->get()->toArray();

    expect($door->confirm($fact))->toBeFalse()->and($door->fix($fact, '4,500', screensAmount(4500)))->toBeNull()
        ->and($door->notImportant($fact))->toBeFalse()->and($door->choose($topic, $fact))->toBeFalse()
        ->and(DB::table('client_facts')->get()->toArray())->toEqual($before);
});

it('never lets a call that is read again take the place of what the person typed about it', function () {
    [$w, $door, $topic] = screensWorld();
    $typed = (string) $door->fix(screensYes($w, $topic, 9, 5000), '4,500', screensAmount(4500));

    // The same call, written down again: a read back with another number, a moment later.
    $again = screensYes($w, $topic, 10, 5100, SCREENS_CLOSED);
    expect(screensFact($again)->only(['status', 'closed_by', 'replaced_at']))->toBe(['status' => 'accepted', 'closed_by' => null, 'replaced_at' => null])
        ->and(screensFact($typed)->replaced_at)->toBeNull()
        ->and(array_column($door->waiting(), 'id'))->toBe([$again]);
    $door->notImportant($again);
    expect(screensDeals($w))->toBe([$topic => 4500]);

    // Another topic of this call is read as always, and so is another call.
    $app = $door->saveTopic('app-price', 'price', ['en' => 'App'], 'code');
    screensYes($w, $app, 10, 2000, SCREENS_CLOSED);
    $next = CaptureSession::factory()->create(['user_id' => $w['user']->id, 'client_id' => $w['client']->id, 'workspace_id' => $w['client']->workspace_id, 'started_at' => now()->subDays(8)]);
    $words = factsTranscript($next);
    factsSource($w, ['capture_session_id' => $next->id, 'transcript_id' => $words->id]);
    screensYes($w, $topic, 22, 6000, [...SCREENS_CLOSED, 'capture_session_id' => $next->id, 'transcript_id' => $words->id]);
    expect(screensDeals($w))->toEqualCanonicalizing([$topic => 6000, $app => 2000]);
});

it('takes what is not important out of every list and count, and brings no older one back', function () {
    [$w, $door, $topic] = screensWorld();
    $old = screensYes($w, $topic, 3, 5000, SCREENS_CLOSED);
    $deal = screensYes($w, $topic, 20, 6000, SCREENS_CLOSED);
    $offer = screensYes($w, $topic, 21, 5500, ['status' => 'offered', 'answer' => null]);
    $counts = fn (): array => Arr::only($door->counts(), ['knows', 'agreed', 'open']);
    expect($counts())->toBe(['knows' => 1, 'agreed' => 1, 'open' => 1]);

    expect($door->notImportant($deal))->toBeTrue()->and($door->notImportant($offer))->toBeTrue()->and($door->notImportant($deal))->toBeTrue()
        ->and(screensDeals($w))->toBe([])
        ->and(array_column($door->facts(), 'id'))->toBe([$old])
        ->and(array_column($door->facts($topic), 'id'))->toBe([$old])
        ->and($counts())->toBe(['knows' => 0, 'agreed' => 0, 'open' => 0])
        ->and(screensFact($deal)->quote)->toBe('6000 riyals');
});

it('lets the value stand that the person picks of two, whichever was said last', function (Closure $facts, int $pick, int $stands) {
    [$w, $door, $topic] = screensWorld();
    $scope = screensYes($w, $topic, 2, 0, ['kind' => 'scope', 'status' => 'said', 'answer' => null, 'value' => ['kind' => 'scope', 'value' => 'own_price']]);
    $same = screensYes($w, $topic, 1, $stands, ['status' => 'said', 'answer' => null]);
    $ids = $facts($w, $topic);

    expect($door->choose($topic, $ids[$pick]))->toBeTrue()
        ->and(screensDeals($w))->toBe([$topic => $stands])
        ->and($door->waiting())->toBe([])
        ->and(screensFact($ids[$pick])->only(['verdict', 'quote']))->toBe(['verdict' => 'right', 'quote' => "{$stands} riyals"]);
    // One value is left, and what is no other value stays.
    $left = ClientFact::query()->whereNull('replaced_at')->get();
    expect($left->pluck('value')->where('kind', 'amount')->pluck('value')->unique()->all())->toBe([$stands])
        ->and($left->modelKeys())->toContain($scope, $same);

    // A deal that is said after both takes its place, as always; one before them does not.
    screensYes($w, $topic, 2, 100, SCREENS_CLOSED);
    expect(screensDeals($w))->toBe([$topic => $stands]);
    screensYes($w, $topic, 28, 9000, SCREENS_CLOSED);
    expect(screensDeals($w))->toBe([$topic => 9000]);
})->with(function () {
    $paper = fn (array $w, string $topic): string => factsDocumentFact($w, ['topic_id' => $topic, 'status' => 'offered', 'quote' => '4800 riyals', 'value' => screensAmount(4800), 'happened_at' => now()->subDays(25)])->id;
    $callAndPaper = fn (array $w, string $topic): array => [screensYes($w, $topic, 9, 5000), $paper($w, $topic)];

    return [
        'a yes in a call, not the old email' => [$callAndPaper, 0, 5000],
        'the old email, not the yes in a call' => [$callAndPaper, 1, 4800],
        'the deal, not a yes that came later' => [fn (array $w, string $topic): array => [screensYes($w, $topic, 9, 5000, SCREENS_CLOSED), screensYes($w, $topic, 12, 5200)], 0, 5000],
        'a yes that came later, not the deal' => [fn (array $w, string $topic): array => [screensYes($w, $topic, 9, 5000, SCREENS_CLOSED), screensYes($w, $topic, 12, 5200)], 1, 5200],
        'an older yes, not the newer one' => [fn (array $w, string $topic): array => [screensYes($w, $topic, 9, 5000), screensYes($w, $topic, 12, 5200)], 0, 5000],
        'an older yes, not the deal after it' => [fn (array $w, string $topic): array => [screensYes($w, $topic, 5, 5000), screensYes($w, $topic, 12, 5200, SCREENS_CLOSED)], 0, 5000],
    ];
});

it('picks no fact of another topic, and none that another value replaced', function () {
    [$w, $door, $topic] = screensWorld();
    $app = $door->saveTopic('app-price', 'price', ['en' => 'App'], 'code');
    $old = screensYes($w, $topic, 3, 5000, SCREENS_CLOSED);
    screensYes($w, $topic, 20, 6000, SCREENS_CLOSED);

    expect(fn () => $door->choose($app, $old))->toThrow(LogicException::class)
        ->and($door->choose($topic, $old))->toBeFalse()
        ->and(screensDeals($w))->toBe([$topic => 6000])
        ->and(screensFact($old)->verdict)->toBeNull();
});

it('remembers when the person said "Later"', function () {
    [, $door, $topic] = screensWorld();
    $this->travelTo('2026-12-20 10:00:00');
    $door->askedAbout($topic);

    expect($door->topics()[0]['asked_at']->toIso8601String())->toBe('2026-12-20T10:00:00+00:00');
});

it('writes a rule anew at its place, all of it, and keeps it private', function () {
    [$w, $door, $topic] = screensWorld();
    $rule = ['kind' => 'price', 'op' => 'at_least', 'text' => 'Never below 4,500', 'value' => screensAmount(4500), 'topic_id' => $topic, 'language' => 'en', 'reader' => 'kf-1'];
    [$first, $second] = [$door->addRule($rule), $door->addRule([...$rule, 'text' => 'Second', 'private' => false])];

    expect($door->changeRule((string) $first, ['kind' => 'date', 'op' => 'never', 'text' => 'Never on Fridays', 'private' => false]))->toBeTrue();
    $rows = $door->privateRules();
    expect(array_column($rows, 'id'))->toBe([$first, $second])
        ->and(array_diff_key($rows[0], ['updated_at' => 0]))->toBe(['id' => $first, 'topic_id' => null, 'kind' => 'date', 'op' => 'never', 'value' => null, 'text' => 'Never on Fridays', 'private' => true, 'language' => null])
        ->and($rows[1]['private'])->toBeTrue()
        ->and(DB::table('client_rules')->where('id', $first)->value('reader'))->toBeNull()
        // The table holds no words anybody can read.
        ->and((string) json_encode(DB::table('client_rules')->get()))->not->toContain('Fridays')->not->toContain('4,500')->not->toContain('4500');
    expect(fn () => $door->changeRule((string) $first, [...$rule, 'op' => 'made_up']))->toThrow(LogicException::class);
});

it('changes no rule that somebody changed since it was opened, also in the same second', function () {
    [, $door] = screensWorld();
    $this->travelTo('2026-12-20 10:00:00');
    $id = (string) $door->addRule(['kind' => 'price', 'op' => 'at_least', 'text' => 'One']);
    $write = fn (string $text): array => ['kind' => 'price', 'op' => 'at_least', 'text' => $text];
    $seen = $door->privateRules()[0]['updated_at'];

    expect($door->changeRule($id, $write('Two'), $seen->copy()->setTimezone('Asia/Riyadh')))->toBeTrue()
        ->and($door->changeRule($id, $write('Three'), $seen))->toBeFalse()
        ->and($door->privateRules()[0]['text'])->toBe('Two');
    $this->travelTo('2026-12-20 10:05:00');
    expect($door->changeRule($id, $write('Four'), $door->privateRules()[0]['updated_at']))->toBeTrue()
        ->and($door->privateRules()[0]['updated_at']->toIso8601String())->toBe('2026-12-20T10:05:00+00:00')
        ->and($door->changeRule($id, $write('Five')))->toBeTrue(); // Without a time the last one wins.
});

it('takes no more rules than a file may have', function () {
    [$w, $door] = screensWorld();
    $rule = ['kind' => 'price', 'op' => 'at_least', 'text' => 'One'];
    // The rules of another file of the same person do not count.
    screensDoor(factsWorld($w['user']))->addRule($rule);

    expect($door->addRule($rule, 2))->toBeString()->and($door->addRule($rule, 2))->toBeString()->and($door->addRule($rule, 2))->toBeNull()
        ->and($door->privateRules())->toHaveCount(2)
        ->and($door->addRule($rule))->toBeString();
});

it('notes once that an agreement went out, and shows it to the client only then', function () {
    [$w, $door] = screensWorld();
    $id = $door->addAgreement(factsShown(), [], ['status' => 'agreed', 'agreed_at' => now(), 'capture_session_id' => $w['session']->id]);
    $page = fn () => ProjectFacts::onPage($id, $w['client']->id, (int) $w['client']->workspace_id, (int) $w['user']->id);
    expect($page())->toBeNull();

    $this->travelTo('2026-12-20 10:00:00');
    expect($door->markSent($id))->toBeTrue()->and($door->agreements()[0])->toMatchArray(['status' => 'sent'])->and($page()?->version)->toBe(1);
    $this->travelTo('2026-12-21 10:00:00');
    expect($door->markSent($id))->toBeTrue()->and($door->agreements()[0]['sent_at']->toIso8601String())->toBe('2026-12-20T10:00:00+00:00');

    // What the client answered stays when it goes out again.
    $page()?->answer($page()->fingerprint, 'different', 'Six weeks, please');
    expect($door->markSent($id))->toBeTrue()->and($door->agreements()[0])->toMatchArray(['status' => 'different', 'client_answer' => 'different', 'client_note' => 'Six weeks, please']);
});

it('sends nothing that was taken back or whose text is another one', function () {
    [$w, $door] = screensWorld();
    $back = factsAgreement($w, ['status' => 'withdrawn', 'withdrawn_at' => now()]);
    $other = factsAgreement($w);
    DB::table('client_agreements')->where('id', $other->id)->update(['text' => encrypt(ClientAgreement::exactText(1, factsShown('9,000')), false)]);

    expect($door->markSent($back->id))->toBeFalse()->and($door->markSent($other->id))->toBeFalse()
        ->and(DB::table('client_agreements')->whereNotNull('sent_at')->count())->toBe(0);
});

it('locks before it reads in everything it saves, from the top down', function () {
    [$w, $door, $topic] = screensWorld();
    $rule = ['kind' => 'price', 'op' => 'never', 'text' => 'x'];
    $call = ['kind' => 'other', 'status' => 'said', 'quote' => 'x', 'source_type' => 'call', 'made_by' => 'after_call', 'capture_session_id' => $w['session']->id, 'transcript_id' => $w['transcript']->id];
    $saves = [
        'saveTopic' => fn () => $door->saveTopic('x', 'price', ['en' => 'x'], 'code'),
        'holdTopic' => fn () => $door->holdTopic($topic, $topic),
        'addFact' => fn () => $door->addFact($call),
        'confirm' => fn () => $door->confirm('x'),
        'fix' => fn () => $door->fix('x', 'x'),
        'notImportant' => fn () => $door->notImportant('x'),
        'choose' => fn () => $door->choose($topic, 'x'),
        'askedAbout' => fn () => $door->askedAbout($topic),
        'addRule' => fn () => $door->addRule($rule),
        'changeRule' => fn () => $door->changeRule('x', $rule),
        'removeRule' => fn () => $door->removeRule('x'),
        'addAgreement' => fn () => $door->addAgreement(factsShown()),
        'markSent' => fn () => $door->markSent('x'),
        'takeToRead' => fn () => $door->takeToRead(Arr::only($call, ['source_type', 'capture_session_id', 'transcript_id']), ['text_hash' => 'x', 'reader' => 'x', 'prompt' => 'x']),
        'wasRead' => fn () => $door->wasRead(['id' => 'x', 'text_hash' => 'x', 'try' => 1, 'my_speaker' => null, 'links' => Arr::only($call, ['capture_session_id', 'transcript_id'])], 'read'),
    ];
    // Every way in is here, or only reads.
    $reads = ['topics', 'facts', 'fact', 'heardIn', 'deal', 'waiting', 'privateRules', 'agreements', 'reading', 'counts', 'countsFor', 'of', 'ofAgreement', 'ofFact', 'ofTopic', 'onPage'];
    $ways = array_map(fn (ReflectionMethod $method): string => $method->getName(), (new ReflectionClass(ProjectFacts::class))->getMethods(ReflectionMethod::IS_PUBLIC));
    expect(array_keys($saves))->toEqualCanonicalizing(array_values(array_diff($ways, $reads)));

    // Written as MariaDB gets it: SQLite has no locks. Nothing is sent, so the project is not found and it ends there.
    $connection = DB::connection();
    $grammar = $connection->getQueryGrammar();
    $connection->setQueryGrammar(new MariaDbGrammar($connection));
    try {
        foreach ($saves as $name => $save) {
            $asked = array_column($connection->pretend(fn () => expect($save)->toThrow(LogicException::class)), 'query');
            $locks = array_map(fn (string $sql): string => (string) preg_replace('/^select `id` from `(\\w+)` where .* (lock in share mode|for update)$/', '$1 $2', $sql), $asked);
            expect($locks)->toBe([
                'workspaces lock in share mode', 'users lock in share mode',
                ...(in_array($name, ['addFact', 'takeToRead', 'wasRead'], true) ? ['transcripts lock in share mode', 'capture_sessions lock in share mode'] : []),
                'clients for update',
            ], $name);
        }
    } finally {
        $connection->setQueryGrammar($grammar);
    }
    expect(ClientTopic::query()->count())->toBe(1);
});
