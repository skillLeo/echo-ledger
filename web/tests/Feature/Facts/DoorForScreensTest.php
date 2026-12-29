<?php

declare(strict_types=1);

use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientAgreement;
use App\Models\ClientFact;
use App\Models\ClientTopic;
use App\Models\User;
use App\Services\Madad\KeyFacts\Book;
use App\Services\Madad\Pack\NameForms;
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
        'transcript_id' => $w['transcript']->id, 'segment_index' => $day, 'start_ms' => $day * 100_000, 'end_ms' => $day * 100_000 + 900, 'quote' => "{$riyals} riyals", 'answer' => ['quote' => 'yes'],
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
function screensWorld(?User $user = null): array
{
    $w = factsWorld($user);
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

    // Its call goes to Trash: nothing opens it, and what the person typed about that call goes with it. Both come back with it.
    $call = CaptureSession::query()->findOrFail($w['session']->id);
    $call->delete();
    expect($door->fact($heard))->toBeNull()->and($door->fact($typed))->toBeNull();
    $call->restore();
    expect($door->fact($heard))->not->toBeNull()->and($door->fact($typed))->not->toBeNull();
});

it('gives what was heard in one call, with what the person answered, and how far its words are read', function () {
    [$w, $door, $topic] = screensWorld();
    $call = $w['session']->id;
    expect($door->heardIn($call))->toBe(['state' => null, 'facts' => []]);

    $read = ['text_hash' => 'h1', 'reader' => 'kf-1', 'prompt' => 'p-1'];
    $source = ['source_type' => 'call', 'capture_session_id' => $call, 'transcript_id' => $w['transcript']->id];
    $taken = $door->takeToRead($source, $read);
    expect($door->heardIn($call)['state'])->toBe('reading');
    // A job says first that it read the call, and saves what it found in the same transaction.
    $door->wasRead($taken, 'read', ['kept' => 4]);
    $first = screensYes($w, $topic, 3, 5000);
    $second = screensYes($w, $topic, 9, 5200);
    $third = screensYes($w, $topic, 12, 700);
    $offer = screensYes($w, $topic, 15, 650, ['status' => 'offered', 'answer' => null]);

    // Another call of the same file, and one of another file of the same person.
    $other = CaptureSession::factory()->create(['user_id' => $w['user']->id, 'client_id' => $w['client']->id, 'workspace_id' => $w['client']->workspace_id]);
    $elsewhere = factsWorld($w['user']);
    $there = screensYes([...$w, 'session' => $other, 'transcript' => factsTranscript($other)], $topic, 20, 6000);
    screensYes($elsewhere, null, 21, 6100);
    factsSource($elsewhere);

    // What the person answers stays in its place; what they typed, or picked as the deal, was not heard in the call.
    $door->fix($first, '4,900', screensAmount(4900));
    $door->notImportant($second);
    expect($door->fact((string) $door->choose($topic, $offer))['status'])->toBe('agreed');
    $heard = $door->heardIn($call);
    expect($heard['state'])->toBe('read')
        ->and(array_map(fn (array $row): array => [$row['id'], $row['verdict']], $heard['facts']))->toBe([[$offer, 'right'], [$third, null], [$second, 'not_important'], [$first, 'fixed']])
        ->and($heard['facts'][1])->toEqual($door->fact($third))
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
    expect($row->only(['status', 'source_type', 'made_by', 'topic_id', 'kind', 'said_by', 'quote', 'value', 'language', 'reader', 'verdict', 'replaced_at', 'capture_session_id', 'transcript_id', 'segment_index']))->toBe([
        'status' => $status, 'source_type' => 'user', 'made_by' => 'user', 'topic_id' => $topic, 'kind' => 'price', 'said_by' => 'them', 'quote' => 'It was 4,500 riyals.',
        'value' => screensAmount(4500), 'language' => 'en', 'reader' => 'kf-1', 'verdict' => null, 'replaced_at' => null,
        // Of the call it corrects, and of no line in it: these are the person's own words.
        'capture_session_id' => $was->capture_session_id, 'transcript_id' => null, 'segment_index' => null,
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
        ->and($door->notImportant($fact))->toBeFalse()->and($door->choose($topic, $fact))->toBeNull()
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

    // Another topic of this call is read as always, and so is another call that nobody had read when they answered.
    $app = $door->saveTopic('app-price', 'price', ['en' => 'App'], 'code');
    screensYes($w, $app, 10, 2000, SCREENS_CLOSED);
    $this->travel(1)->minutes();
    $next = CaptureSession::factory()->create(['user_id' => $w['user']->id, 'client_id' => $w['client']->id, 'workspace_id' => $w['client']->workspace_id, 'started_at' => now()->subDays(8)]);
    $words = factsTranscript($next);
    factsSource($w, ['capture_session_id' => $next->id, 'transcript_id' => $words->id]);
    screensYes($w, $topic, 22, 6000, [...SCREENS_CLOSED, 'capture_session_id' => $next->id, 'transcript_id' => $words->id]);
    expect(screensDeals($w))->toEqualCanonicalizing([$topic => 6000, $app => 2000]);
});

/**
 * The call of [$w] is written down anew, and the new words are the ones that are read: the old ones are put aside, or erased
 * as after a second Improve with one engine.
 *
 * @return array<string, mixed> [$w] with the new words
 */
function screensNewWords(array $w, bool $erased): array
{
    // One earlier version of each engine is kept.
    $engine = ['groq', 'assemblyai', 'gladia', 'soniox'][$w['session']->transcripts()->where('kind', 'previous')->count()];
    $erased ? $w['transcript']->delete() : $w['transcript']->update(['kind' => 'previous', 'provider' => $engine]);
    $words = factsTranscript($w['session']);
    DB::table('client_fact_sources')->where('capture_session_id', $w['session']->id)->update(['transcript_id' => $words->id]);

    return [...$w, 'transcript' => $words];
}

/** @return array{array<string, mixed>, array<string, mixed>, ProjectFacts, string} two calls of one file, on day 5 and on day 12, both read */
function screensTwoCalls(?User $user = null): array
{
    [$w, $door, $topic] = screensWorld($user);
    $session = CaptureSession::factory()->create(['user_id' => $w['user']->id, 'client_id' => $w['client']->id, 'workspace_id' => $w['client']->workspace_id, 'started_at' => now()->subDays(18)]);
    $next = [...$w, 'session' => $session, 'transcript' => factsTranscript($session)];
    factsSource($w);
    factsSource($next);

    return [$w, $next, $door, $topic];
}

it('lets what the person said hold when a call is read again, whatever became of its old words', function (Closure $answer, bool $erased, int $heard, ?int $deal, array $waits) {
    $user = User::factory()->create();
    foreach ([[], SCREENS_CLOSED] as $as) {
        foreach ([-2, 0, 2] as $seconds) {
            [$first, $w, $door, $topic] = screensTwoCalls($user);
            $answer($first, $w, $door, $topic);
            $w = screensNewWords($w, $erased);
            $new = screensYes($w, $topic, 12, $heard, [...$as, 'quote' => "{$heard} in new words", 'happened_at' => now()->subDays(18)->addSeconds($seconds)]);
            $name = "{$heard} heard ".($as === [] ? 'and accepted' : 'and closed')." {$seconds} s apart";

            expect(screensDeals($w))->toBe($deal === null ? [] : [$topic => $deal], $name)
                ->and(array_map(fn (array $row): int => $row['value']['value'], $door->waiting()))->toBe($waits, $name)
                // Never without a press: whatever stands was said, picked or confirmed by the person.
                ->and(ClientFact::query()->where('client_id', $w['client']->id)->standing()->whereNull('confirmed_at')->count())->toBe(0, $name)
                ->and(array_map(fn (array $row): string => $row['id'], $door->waiting()))->toBe($waits === [] ? [] : [$new], $name);

            // Read once more, now from these words: nothing is asked twice and nothing changes.
            screensYes($w, $topic, 12, $heard, [...$as, 'quote' => "{$heard} once more", 'happened_at' => now()->subDays(18)]);
            expect(array_unique(array_map(fn (array $row): int => $row['value']['value'], $door->waiting())))->toBe($waits, $name)->and(screensDeals($w))->toBe($deal === null ? [] : [$topic => $deal], $name);
        }
    }
})->with(function () {
    $right = fn (array $first, array $w, ProjectFacts $door, string $topic): bool => $door->confirm(screensYes($w, $topic, 12, 5000));
    $fix = fn (array $first, array $w, ProjectFacts $door, string $topic): ?string => $door->fix(screensYes($w, $topic, 12, 5000), '4,500', screensAmount(4500));
    $older = function (array $first, array $w, ProjectFacts $door, string $topic): void {
        $picked = screensYes($first, $topic, 5, 5000);
        screensYes($w, $topic, 12, 5200);
        $door->choose($topic, $picked);
    };
    $paper = function (array $first, array $w, ProjectFacts $door, string $topic): void {
        $picked = factsDocumentFact($w, ['topic_id' => $topic, 'status' => 'offered', 'value' => screensAmount(4800), 'happened_at' => now()->subDays(25)])->id;
        screensYes($w, $topic, 12, 5000);
        $door->choose($topic, $picked);
    };
    $offer = function (array $first, array $w, ProjectFacts $door, string $topic): void {
        $picked = screensYes($first, $topic, 5, 4900, ['status' => 'offered', 'answer' => null]);
        screensYes($w, $topic, 12, 5000);
        $door->choose($topic, $picked);
    };
    $not = fn (array $first, array $w, ProjectFacts $door, string $topic): bool => $door->notImportant(screensYes($w, $topic, 12, 5000, SCREENS_CLOSED));

    return [
        'Right, the same again' => [$right, false, 5000, 5000, []],
        'Right, another value' => [$right, false, 5100, null, [5100]],
        // Nobody knows any more which value it was.
        'Right, old words erased' => [$right, true, 5000, null, [5000]],
        'Right, old words erased, another value' => [$right, true, 5100, null, [5100]],
        'Fix, the wrong value again' => [$fix, false, 5000, 4500, []],
        'Fix, the right value now' => [$fix, false, 4500, 4500, []],
        'Fix, a third value' => [$fix, false, 5100, null, [5100]],
        'Fix, old words erased' => [$fix, true, 5000, null, [5000]],
        'Fix, old words erased, the right value now' => [$fix, true, 4500, 4500, []],
        'an older call picked, the other value again' => [$older, false, 5200, 5000, []],
        'an older call picked, the same value now' => [$older, false, 5000, 5000, []],
        'an older call picked, old words erased' => [$older, true, 5200, null, [5200]],
        'a paper picked, the other value again' => [$paper, false, 5000, 4800, []],
        'a paper picked, old words erased' => [$paper, true, 5000, null, [5000]],
        'an offer picked, the other value again' => [$offer, false, 5000, 4900, []],
        'an offer picked, old words erased' => [$offer, true, 5000, null, [5000]],
        'Not important, the same again' => [$not, false, 5000, null, []],
        'Not important, another value' => [$not, false, 5100, null, [5100]],
        'Not important, old words erased' => [$not, true, 5000, null, [5000]],
    ];
});

it('keeps a deal the person said is right when new words of the call say that it was called off', function (bool $fixed) {
    [, $w, $door, $topic] = screensTwoCalls();
    $heard = screensYes($w, $topic, 12, 5000);
    $fixed ? $door->fix($heard, '4,500', screensAmount(4500)) : $door->confirm($heard);
    $w = screensNewWords($w, erased: false);
    screensYes($w, $topic, 13, 0, [...SCREENS_CLOSED, 'status' => 'cancelled', 'value' => null, 'quote' => 'we leave it']);
    screensYes($w, $topic, 12, 5000, SCREENS_CLOSED);

    expect(screensDeals($w))->toBe([$topic => $fixed ? 4500 : 5000])->and($door->waiting())->toBe([]);
})->with(['after Right' => [false], 'after Fix' => [true]]);

it('asks nothing again about a value the person corrected, also when what they typed is not important any more', function () {
    [, $w, $door, $topic] = screensTwoCalls();
    $door->notImportant((string) $door->fix(screensYes($w, $topic, 12, 5000), '4,500', screensAmount(4500)));
    $w = screensNewWords($w, erased: false);
    $again = screensYes($w, $topic, 12, 5000);

    expect($door->waiting())->toBe([])->and(screensDeals($w))->toBe([])->and(screensFact($again)->verdict)->toBe('fixed');
});

it('takes another line of the same words for another statement', function (?bool $erased) {
    [, $w, $door, $topic] = screensTwoCalls();
    $door->notImportant(screensYes($w, $topic, 20, 5000, SCREENS_CLOSED));
    $w = $erased === null ? $w : screensNewWords($w, $erased);
    $new = screensYes($w, $topic, 12, 5000, SCREENS_CLOSED);

    // Their answer was about the other one; since they said something about this topic, it is no deal by itself.
    expect(array_column($door->waiting(), 'id'))->toBe([$new])->and(screensDeals($w))->toBe([]);
})->with(['in the words they read' => [null], 'when the call has new words' => [false], 'when the old words are erased' => [true]]);

it('knows the statement again when new words cut the lines in other places', function (array $old, array $new, bool $isIt) {
    [, $w, $door, $topic] = screensTwoCalls();
    $at = fn (array $minute): array => ['status' => 'offered', 'answer' => null, 'start_ms' => $minute[0] * 1000, 'end_ms' => $minute[1] * 1000];
    $door->notImportant(screensYes($w, $topic, 12, 5000, $at($old)));
    $again = screensYes(screensNewWords($w, erased: false), $topic, 12, 5000, $at($new));

    expect(screensFact($again)->verdict)->toBe($isIt ? 'not_important' : null);
})->with([
    'a long line that is three short ones now' => [[600, 780], [700, 705], true],
    'a short line that is in a long one now' => [[700, 705], [600, 780], true],
    'half a minute after it' => [[600, 610], [640, 645], true],
    'more than that after it' => [[600, 610], [641, 645], false],
    'more than that before it' => [[600, 610], [560, 569], false],
]);

it('takes a call that is read for the first time after the answer as news', function (string $status) {
    [$w, , $door, $topic] = screensTwoCalls();
    $door->fix(screensYes($w, $topic, 5, 5000), '4,500', screensAmount(4500));

    // It was on day 12, before the answer, and nobody had read it yet.
    $this->travel(1)->minutes();
    $late = CaptureSession::factory()->create(['user_id' => $w['user']->id, 'client_id' => $w['client']->id, 'workspace_id' => $w['client']->workspace_id, 'started_at' => now()->subDays(18)]);
    $late = [...$w, 'session' => $late, 'transcript' => factsTranscript($late)];
    factsSource($late);
    screensYes($late, $topic, 12, 6000, [...SCREENS_CLOSED, 'status' => $status]);
    expect(screensDeals($w))->toBe($status === 'agreed' ? [$topic => 6000] : [])->and($door->waiting())->toBe([]);
})->with(['agreed', 'cancelled']);

it('holds what the person typed about a call that went to another file and came back', function () {
    [, $w, $door, $topic] = screensTwoCalls();
    $door->fix(screensYes($w, $topic, 12, 5000), '4,500', screensAmount(4500));
    // Its row and its old facts went with it, and it is read as for the first time.
    $this->travel(1)->minutes();
    DB::table('client_fact_sources')->where('capture_session_id', $w['session']->id)->delete();
    $w = screensNewWords($w, erased: true);
    factsSource($w);
    $new = screensYes($w, $topic, 12, 5000, [...SCREENS_CLOSED, 'happened_at' => $w['session']->started_at->copy()->addSeconds(12)]);

    expect(array_column($door->waiting(), 'id'))->toBe([$new])->and(ClientFact::query()->standing()->sole()->value)->toBe(screensAmount(4500));
});

it('lets the newest words of a call win while nobody answered', function () {
    [, $w, $door, $topic] = screensTwoCalls();
    foreach ([5000, 5200, 5000] as $heard) {
        $w = screensNewWords($w, erased: false);
        screensYes($w, $topic, 12, $heard, [...SCREENS_CLOSED, 'quote' => "{$heard} in {$w['transcript']->id}"]);
        expect(screensDeals($w))->toBe([$topic => $heard])->and($door->waiting())->toBe([]);
    }
});

it('lets a deal alone that is heard again and is not important to the person', function () {
    [$old, $w, $door, $topic] = screensTwoCalls();
    $door->notImportant(screensYes($w, $topic, 12, 6000, SCREENS_CLOSED));
    // Another call before it, read for the first time now.
    $this->travel(1)->minutes();
    DB::table('client_fact_sources')->where('capture_session_id', $old['session']->id)->update(['created_at' => now()]);
    screensYes($old, $topic, 5, 5000, SCREENS_CLOSED);
    screensYes(screensNewWords($w, erased: false), $topic, 12, 6000, SCREENS_CLOSED);

    expect(screensDeals($w))->toBe([$topic => 5000])->and($door->waiting())->toBe([]);
});

it('knows which moment of a call was answered when one value was said twice in it', function () {
    [, $w, $door, $topic] = screensTwoCalls();
    // 5,000, then 4,800, then 5,000 again, and the person says that this is right.
    $said = fn (array $w): array => array_map(fn (array $at): string => screensYes($w, $topic, 12, $at[1], [...SCREENS_CLOSED, 'quote' => "{$at[1]} at {$at[0]} in {$w['transcript']->id}", 'happened_at' => now()->subDays(18)->addMinutes($at[0])]), [[10, 5000], [40, 4800], [55, 5000]]);
    $door->confirm($said($w)[2]);
    $new = $said($w = screensNewWords($w, erased: false));

    expect($door->deal()[$topic]['id'])->toBe($new[2])->and($door->deal()[$topic])->toMatchArray(['verdict' => 'right'])->and($door->waiting())->toBe([]);

    // A change that only the new words have is a question.
    $w = screensNewWords($w, erased: false);
    $said($w);
    $asked = screensYes($w, $topic, 12, 4700, [...SCREENS_CLOSED, 'happened_at' => now()->subDays(18)->addMinutes(58)]);
    expect(array_column($door->waiting(), 'id'))->toBe([$asked])->and(screensDeals($w))->toBe([]);
});

it('brings no price back that another call had replaced, when that call is gone and the older one is read again', function (string $status) {
    [$old, $w, $door, $topic] = screensTwoCalls();
    screensYes($old, $topic, 5, 5000, SCREENS_CLOSED);
    screensYes($w, $topic, 12, 6000, SCREENS_CLOSED);
    $w['session']->forceDelete();
    $old = screensNewWords($old, erased: false);
    $new = screensYes($old, $topic, 5, 5000, $status === 'agreed' ? SCREENS_CLOSED : ['status' => $status]);

    expect(screensDeals($w))->toBe([])->and(array_column($door->waiting(), 'id'))->toBe([$new]);
})->with(['agreed', 'accepted']);

it('keeps an answer to a paper that is read again', function () {
    [$w, $door, $topic] = screensWorld();
    $paper = fn (string $quote): string => factsDocumentFact($w, ['topic_id' => $topic, 'status' => 'offered', 'quote' => $quote, 'value' => screensAmount(4800)])->id;
    $door->notImportant($paper('4800 riyals'));
    $again = ['topic_id' => $topic, 'kind' => 'price', 'status' => 'offered', 'source_type' => 'document', 'client_file_id' => $w['file']->id, 'page' => 1, 'line_ref' => 'P1:L1', 'quote' => 'Total 4800 riyals', 'made_by' => 'import'];

    expect($door->addFact([...$again, 'value' => screensAmount(4800)]))->toBeString()->and($door->facts())->toBe([]);
    $door->addFact([...$again, 'value' => screensAmount(4900)]);
    expect(array_map(fn (array $row): int => $row['value']['value'], $door->facts()))->toBe([4900]);
});

it('keeps an answer about something without a topic or a value only for the same words', function (array $what) {
    [, $w, $door] = screensTwoCalls();
    $said = fn (array $w, string $quote): string => screensYes($w, null, 12, 700, ['kind' => 'other', 'status' => 'said', 'answer' => null, 'quote' => $quote, ...$what]);
    $door->notImportant($said($w, 'the blue one'));
    $w = screensNewWords($w, erased: false);
    $said($w, 'the blue one');
    $other = $said($w, 'the red one');

    expect(array_column($door->facts(), 'id'))->toBe([$other]);
})->with(['with a value' => [[]], 'without a value' => [['value' => null]]]);

it('lets what the person picked go with the call or the paper its words are from', function (string $from) {
    [$w, $next, $door, $topic] = screensTwoCalls();
    $offer = ['topic_id' => $topic, 'status' => 'offered', 'value' => screensAmount(4800)];
    $picked = $from === 'paper' ? factsDocumentFact($w, $offer)->id : screensYes($next, $topic, 12, 4800, $offer + ['answer' => null]);
    $id = $door->choose($topic, $picked);
    expect(screensDeals($w))->toBe([$topic => 4800])->and($id)->not->toBe($picked);

    if ($from === 'a call in Trash') {
        $next['session']->delete();
        expect(screensDeals($w))->toBe([]);
        $next['session']->restore();
        expect(screensDeals($w))->toBe([$topic => 4800]);
    } else {
        $from === 'paper' ? $w['file']->delete() : $next['session']->forceDelete();
        expect(screensDeals($w))->toBe([])->and(ClientFact::query()->whereKey([$id, $picked])->count())->toBe(0);
    }
})->with(['paper', 'a call in Trash', 'a call deleted for good']);

it('leaves nothing in a file of what the person corrected about a call that goes from it', function (Closure $goes) {
    [, $w, $door, $topic] = screensTwoCalls();
    $door->fix(screensYes($w, $topic, 12, 5000), '4,500', screensAmount(4500));
    expect(screensDeals($w))->toBe([$topic => 4500]);

    $goes($w);
    expect(screensDeals($w))->toBe([])->and($door->facts())->toBe([])->and($door->waiting())->toBe([]);
})->with([
    'to another file' => fn (array $w) => $w['session']->update(['client_id' => Client::factory()->create($w['client']->only(['user_id', 'workspace_id']))->id]),
    'to the Trash' => fn (array $w) => $w['session']->delete(),
    'for good' => fn (array $w) => $w['session']->forceDelete(),
]);

it('says that "Right" came too late for a value that another one replaced', function () {
    [$w, $door, $topic] = screensWorld();
    $old = screensYes($w, $topic, 9, 5000);
    $door->choose($topic, screensYes($w, $topic, 12, 5200));
    $before = DB::table('client_facts')->orderBy('id')->get()->toArray();

    expect($door->confirm($old))->toBeFalse()->and(DB::table('client_facts')->orderBy('id')->get()->toArray())->toEqual($before)->and(screensDeals($w))->toBe([$topic => 5200]);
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

    $id = $door->choose($topic, $ids[$pick]);
    $rows = ClientFact::query()->count();
    expect($id)->toBe($door->deal()[$topic]['id'])
        // The same press sent twice: the same answer, and nothing new.
        ->and($door->choose($topic, $ids[$pick]))->toBe($id)->and(ClientFact::query()->count())->toBe($rows)
        ->and(screensDeals($w))->toBe([$topic => $stands])
        ->and($door->waiting())->toBe([])
        ->and(screensFact($ids[$pick])->only(['verdict', 'quote']))->toBe(['verdict' => 'right', 'quote' => "{$stands} riyals"]);
    // One value is left, and what is no other value stays.
    $left = ClientFact::query()->whereNull('replaced_at')->get();
    expect($left->pluck('value')->where('kind', 'amount')->pluck('value')->unique()->all())->toBe([$stands])
        ->and($left->modelKeys())->toContain($scope, $same);

    // A deal that is said after their answer takes its place, as always; one before both does not.
    screensYes($w, $topic, 2, 100, SCREENS_CLOSED);
    expect(screensDeals($w))->toBe([$topic => $stands]);
    $this->travel(3)->days();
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
        ->and($door->choose($topic, $old))->toBeNull()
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
        // The table holds no words anybody can read. The number as one of its own: an id may hold any four digits by chance.
        ->and((string) json_encode(DB::table('client_rules')->get()))->not->toContain('Fridays')->not->toContain('4,500')->not->toMatch('/(?<![0-9A-Za-z])4500(?![0-9A-Za-z])/');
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

it('sends no older version once a newer one went to the client', function () {
    [$w, $door] = screensWorld();
    $first = factsAgreement($w);
    $second = factsAgreement($w, ['root_id' => $first->id, 'previous_id' => $first->id, 'version' => 2]);
    $other = factsAgreement($w);

    // A newer one that nobody sent yet is no reason.
    expect($door->markSent($first->id))->toBeTrue()->and($door->markSent($second->id))->toBeTrue()
        ->and($door->markSent($first->id))->toBeFalse()
        ->and($door->markSent($second->id))->toBeTrue()->and($door->markSent($other->id))->toBeTrue();
    $third = factsAgreement($w, ['root_id' => $first->id, 'previous_id' => $second->id, 'version' => 3, 'status' => 'withdrawn', 'withdrawn_at' => now(), 'sent_at' => now()]);
    // It was sent and taken back: their page is empty, and an older one does not fill it.
    expect($door->markSent($second->id))->toBeFalse()->and($door->markSent($third->id))->toBeFalse();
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
        'dropNameForms' => fn () => $door->dropNameForms([NameForms::idOf('x')]),
        'takeSentences' => fn () => $door->takeSentences('x', 120, fn (): bool => true),
        'keepSentences' => fn () => $door->keepSentences('x', []),
        'dropSentences' => fn () => $door->dropSentences('x'),
        'keepOnlySentences' => fn () => $door->keepOnlySentences('x'),
        'addFact' => fn () => $door->addFact($call),
        'addRead' => fn () => $door->addRead($call),
        'letStand' => fn () => $door->letStand(),
        'confirm' => fn () => $door->confirm('x'),
        'fix' => fn () => $door->fix('x', 'x'),
        'notImportant' => fn () => $door->notImportant('x'),
        'choose' => fn () => $door->choose($topic, 'x'),
        'heardRight' => fn () => $door->heardRight('x', 'first'),
        'askedAbout' => fn () => $door->askedAbout($topic),
        'addRule' => fn () => $door->addRule($rule),
        'changeRule' => fn () => $door->changeRule('x', $rule),
        'removeRule' => fn () => $door->removeRule('x'),
        'addAgreement' => fn () => $door->addAgreement(factsShown(), [], ['capture_session_id' => $w['session']->id]),
        'addPage' => fn () => $door->addPage(Book::table('agreed_page')['pages']['website'], 'khalid', ['james'], recordingId: $w['session']->id),
        'press' => fn () => $door->press('x', fn (): bool => true),
        'markSent' => fn () => $door->markSent('x'),
        'takeBack' => fn () => $door->takeBack('x'),
        'waits' => fn () => $door->waits(Arr::only($call, ['source_type', 'capture_session_id', 'transcript_id'])),
        'wordsChanged' => fn () => $door->wordsChanged($w['session']->id, $w['transcript']->id),
        'lookedAgain' => fn () => $door->lookedAgain($w['session']->id, $w['transcript']->id, [], ['text_hash' => 'x', 'reason' => null], fn (): bool => true),
        'couldNotLook' => fn () => $door->couldNotLook($w['session']->id, $w['transcript']->id),
        'iAm' => fn () => $door->iAm($w['session']->id, $w['transcript']->id, 'A'),
        'cannotSay' => fn () => $door->cannotSay($w['session']->id, $w['transcript']->id),
        'stopWaiting' => fn () => $door->stopWaiting(now()),
        'forgetCall' => fn () => $door->forgetCall($w['session']->id),
        'forgetPaper' => fn () => $door->forgetPaper('x'),
        'takeToRead' => fn () => $door->takeToRead(Arr::only($call, ['source_type', 'capture_session_id', 'transcript_id']), ['text_hash' => 'x', 'reader' => 'x', 'prompt' => 'x']),
        'takePart' => fn () => $door->takePart(['id' => 'x', 'text_hash' => 'x', 'try' => 1, 'part' => 1, 'lost' => false, 'my_speaker' => null, 'links' => Arr::only($call, ['capture_session_id', 'transcript_id'])], 420),
        'wasRead' => fn () => $door->wasRead(['id' => 'x', 'text_hash' => 'x', 'try' => 1, 'part' => 0, 'lost' => false, 'my_speaker' => null, 'links' => Arr::only($call, ['capture_session_id', 'transcript_id'])], 'read'),
    ];
    // Every way in is here, or only reads. `takeBackOfCall` goes in by `takeBack`, in one file after the other, and
    // `callErased` drops names that nothing carries any more, when the call is gone. `callFiled` marks the pages of a call that
    // was moved, in one file after the other (AgreedPagesTest).
    $reads = ['topics', 'agreedPages', 'pagesWithYes', 'withAgreedPages', 'nameForms', 'withNameForms', 'sentences', 'withSentences', 'facts', 'fact', 'heardIn', 'deal', 'waiting', 'doubts', 'dismissedPromises', 'privateRules', 'agreements', 'reading', 'sourceStates', 'counts', 'countsFor', 'deletions', 'of', 'ofAgreement', 'ofFact', 'ofTopic', 'onPage', 'takeBackOfCall', 'callErased', 'callFiled', 'page', 'pageOnLink',
        'nextToRead', 'whereSourcesWait', 'missed', 'missedPapers', 'changed', 'knows', 'unreadCalls', 'unreadPapers', 'papersHowFar', 'soFar', 'toLookAt', 'mySpeaker', 'askWho', 'length', 'howFar', 'askedNext', 'asksForOld'];
    $ways = array_map(fn (ReflectionMethod $method): string => $method->getName(), (new ReflectionClass(ProjectFacts::class))->getMethods(ReflectionMethod::IS_PUBLIC));
    $reads[] = 'callOfPage'; // for the owner's screen of an answer: which call a page is about
    $reads[] = 'whyItWaits'; // for the answer after a call: its language can be closed
    array_push($reads, 'heardTwoWays', 'isAsked'); // what two engines heard differently, for the page of the project
    expect(array_keys($saves))->toEqualCanonicalizing(array_values(array_diff($ways, $reads)));

    // Written as MariaDB gets it: SQLite has no locks. Nothing is sent, so the project is not found and it ends there.
    $connection = DB::connection();
    $grammar = $connection->getQueryGrammar();
    $connection->setQueryGrammar(new MariaDbGrammar($connection));
    try {
        foreach ($saves as $name => $save) {
            $asked = array_column($connection->pretend(fn () => expect($save)->toThrow(LogicException::class)), 'query');
            $locks = array_map(fn (string $sql): string => (string) preg_replace('/^select `id` from `(\\w+)` where .* (lock in share mode|for update)$/', '$1 $2', $sql), $asked);
            if (in_array($name, ['choose', 'fix', 'heardRight'], true)) {
                // What the fact is read from never changes: it is looked up before, to be locked in its place.
                expect(array_shift($locks))->toStartWith('select `capture_session_id`, `client_file_id` from `client_facts`');
            }
            expect($locks)->toBe([
                'workspaces lock in share mode', 'users lock in share mode',
                ...(in_array($name, ['addFact', 'addRead', 'takeToRead', 'takePart', 'wasRead', 'waits', 'wordsChanged', 'lookedAgain', 'couldNotLook', 'iAm', 'cannotSay'], true) ? ['transcripts lock in share mode'] : []),
                ...(in_array($name, ['addFact', 'addRead', 'takeToRead', 'takePart', 'wasRead', 'waits', 'wordsChanged', 'lookedAgain', 'couldNotLook', 'iAm', 'cannotSay', 'forgetCall', 'addAgreement', 'addPage'], true) ? ['capture_sessions lock in share mode'] : []),
                'clients for update',
            ], $name);
        }
    } finally {
        $connection->setQueryGrammar($grammar);
    }
    expect(ClientTopic::query()->count())->toBe(1);
});
