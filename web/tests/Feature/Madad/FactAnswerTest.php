<?php

declare(strict_types=1);

use App\Models\ClientFact;
use App\Services\Madad\Pack\BeforeCall;
use App\Services\Madad\Pack\CallPack;
use App\Services\Madad\Pack\Known;
use App\Services\Madad\TwoValues;
use Tests\Feature\Madad\Support\MarkerSearch;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/after_world.php';

/*
| What the person says about a fact (docs/MADAD_API.md, MM-04a): Right, Fix, Not important, and which of two values is
| right. Only this makes a yes in a call a deal, so the next call's pack is looked at after each answer.
*/

uses(ApiClient::class);

afterEach(fn () => Fx::cleanupDisks());

/** @return array<string, int|float> what the next call takes for agreed: amount by topic */
function factDeals(array $story): array
{
    $known = Known::of($story['file']->fresh());

    return collect($known->deals)->mapWithKeys(fn (array $deal): array => [$known->topics[$deal['topic_id']]['slug'] => $deal['value']['value']])->all();
}

/** @return list<string> the ids of the facts that still ask the person something, on the page before a call */
function factAsks(array $story): array
{
    $page = BeforeCall::of($story['file']->fresh());

    // A yes beside a deal is asked as "Which one is right?", any other one as "Right?": never the same one twice.
    return array_column([...array_filter($page['which']['facts'] ?? [], fn (array $fact): bool => $fact['status'] === 'accepted'),
        ...array_filter($page['open'], fn (array $open): bool => $open['what'] === 'yes_waits')], 'id');
}

it('makes a yes in the call the deal once the person says it is right, and not before', function () {
    $story = afterStory();
    $id = $story['heard']['website']->id;
    expect(factDeals($story))->toBe([])->and(factAsks($story))->toBe([$id]); // A newer yes waits, so the older deal is not sure.

    $answer = factAnswer($story, $id, ['answer' => 'right'])->assertOk()->assertHeader('Cache-Control', 'no-store, private');

    expect($answer->json('fact'))->toMatchArray(['id' => $id, 'status' => 'agreed', 'answer' => 'right', 'value' => ['kind' => 'amount', 'value' => 6000, 'unit' => 'SAR'], 'yes_by' => 'them'])
        ->and($answer->json('fact.proof'))->toHaveCount(2)
        ->and(factDeals($story))->toBe(['website' => 6000])
        ->and(factAsks($story))->toBe([])
        ->and(json_encode(CallPack::of($story['file']->fresh())))->toContain('6000')->toContain('Then the website for six thousand.');
});

it('replaces what was heard with what the person typed, and keeps the old value readable', function () {
    $story = afterStory();
    $old = $story['heard']['website'];

    $fact = factAnswer($story, $old->id, ['answer' => 'fix', 'text' => ' 4,500 '])->assertOk()->json('fact');

    expect($fact)->toMatchArray(['value' => ['kind' => 'amount', 'value' => 4500, 'unit' => 'SAR'], 'status' => 'agreed', 'by' => 'me'])
        ->and($fact['id'])->not->toBe($old->id)
        ->and($fact['proof'][0])->toMatchArray(['kind' => 'user', 'text' => '4,500'])
        ->and($fact['at'])->toBe('2026-12-25T10:02:00+03:00') // The moment of the call, as on every other page.
        ->and(factDeals($story))->toBe(['website' => 4500])
        ->and(factAsks($story))->toBe([]);
    expect($old->refresh()->only(['value', 'verdict', 'replaced_by', 'status']))
        ->toBe(['value' => ['kind' => 'amount', 'value' => 6000, 'unit' => 'SAR'], 'verdict' => 'fixed', 'replaced_by' => $fact['id'], 'status' => 'accepted']);

    // What was corrected can be corrected again.
    expect(factAnswer($story, $fact['id'], ['answer' => 'fix', 'text' => '4,600'])->assertOk()->json('fact.value.value'))->toBe(4600)
        ->and(factDeals($story))->toBe(['website' => 4600])
        ->and(afterAsk($story)->json('learned.0.now.value.value'))->toBe(4600);
});

it('asks never again about what is not important', function () {
    $story = afterStory();
    $id = $story['heard']['website']->id;

    expect(factAnswer($story, $id, ['answer' => 'not_important'])->assertOk()->json('fact'))->toMatchArray(['id' => $id, 'status' => 'accepted', 'answer' => 'not_important'])
        ->and(factAsks($story))->toBe([])
        // The deal of the first call is sure again.
        ->and(factDeals($story))->toBe(['website' => 5000])
        ->and((string) json_encode(CallPack::of($story['file']->fresh())))->not->toContain('six thousand')
        ->and(TwoValues::ask(Known::of($story['file']->fresh())))->toBeNull();
});

it('keeps what was only said what it is when the person says it is right', function () {
    $story = afterStory();

    expect(factAnswer($story, $story['heard']['pages']->id, ['answer' => 'right'])->assertOk()->json('fact'))->toMatchArray(['status' => 'said', 'answer' => 'right'])
        ->and(factAnswer($story, $story['facts']['payment']->id, ['answer' => 'fix', 'text' => '40'])->assertOk()->json('fact'))->toMatchArray(['status' => 'offered', 'value' => ['kind' => 'percent', 'value' => 40]])
        ->and(factAnswer($story, $story['heard']['contact']->id, ['answer' => 'fix', 'text' => 'Samira signs for us'])->assertOk()->json('fact.proof.0.text'))->toBe('Samira signs for us');
});

it('moves a promise to the day the person typed', function () {
    $story = afterStory();

    factAnswer($story, $story['heard']['photos']->id, ['answer' => 'fix', 'text' => '27 December'])->assertOk();

    expect(collect(BeforeCall::of($story['file']->fresh())['open'])->firstWhere('topic.id', 'photos'))->toMatchArray(['by' => 'them', 'due' => '2026-12-27', 'late' => false]);
});

it('counts the day that was typed from the person\'s own day of the call', function () {
    $story = afterStory();
    $story['user']->forceFill(['timezone' => 'America/New_York'])->save();
    $story['heard']['photos']->update(['happened_at' => '2026-12-25 03:30:00']); // The evening of the 24th there.

    factAnswer($story, $story['heard']['photos']->id, ['answer' => 'fix', 'text' => '24 December'])->assertOk();

    expect(ClientFact::query()->latest('id')->first()?->value)->toMatchArray(['value' => '24-12', 'unit' => '2026', 'due' => '2026-12-24']);
});

it('does no harm when the same answer comes twice', function (array $body) {
    $story = afterStory();
    $id = $story['heard']['website']->id;
    $first = factAnswer($story, $id, $body)->assertOk()->json('fact');
    $facts = ClientFact::query()->count();
    $deals = factDeals($story);

    expect(factAnswer($story, $id, $body)->assertOk()->json('fact'))->toEqual($first)
        ->and(ClientFact::query()->count())->toBe($facts)
        ->and(factDeals($story))->toBe($deals);
})->with([[['answer' => 'right']], [['answer' => 'fix', 'text' => '4,500']], [['answer' => 'not_important']]]);

it('says that it is too late for another answer, and changes nothing', function (Closure $meanwhile, array $body) {
    $story = afterStory();
    $fact = $story['heard']['website'];
    $meanwhile($story, $fact);
    $before = [ClientFact::query()->count(), $fact->refresh()->getAttributes()];

    factAnswer($story, $fact->id, $body)->assertStatus(409)->assertJsonPath('code', 'fact_changed');

    expect([ClientFact::query()->count(), $fact->refresh()->getAttributes()])->toBe($before);
})->with([
    'corrected before' => [fn (array $story, ClientFact $fact) => factAnswer($story, $fact->id, ['answer' => 'fix', 'text' => '4,500'])->assertOk()],
    'its line was edited' => [fn (array $story, ClientFact $fact) => $fact->update(['proof_state' => 'waiting'])],
    'its recording is in Trash' => [fn (array $story) => $story['after']->delete()],
])->with([[['answer' => 'right']], [['answer' => 'fix', 'text' => '4,600']], [['answer' => 'not_important']]]);

it('refuses what it cannot read for sure, says what to type, and never repeats it', function (string $heard, array $body, string $code) {
    $story = afterStory();
    $before = ClientFact::query()->count();

    $answer = factAnswer($story, $story['heard'][$heard]->id, $body)->assertStatus(422)->assertJsonPath('code', $code);

    expect(ClientFact::query()->count())->toBe($before)->and($story['heard'][$heard]->refresh()->verdict)->toBeNull();
    if (is_string($body['text'] ?? null) && $body['text'] !== '') {
        expect((string) $answer->getContent())->not->toContain(mb_substr($body['text'], 0, 40));
    }
})->with([
    'two numbers' => ['website', ['answer' => 'fix', 'text' => '4,501 or 5,001'], 'fix_needs_value'],
    'no number' => ['website', ['answer' => 'fix', 'text' => 'MARKTYPED a little less'], 'fix_needs_value'],
    'no day' => ['contract', ['answer' => 'fix', 'text' => 'MARKTYPED soon'], 'fix_needs_day'],
    'nothing' => ['website', ['answer' => 'fix'], 'validation_failed'],
    'nothing but spaces' => ['website', ['answer' => 'fix', 'text' => '   '], 'validation_failed'],
    'two lines' => ['contact', ['answer' => 'fix', 'text' => "MARKTYPED one\nand two"], 'validation_failed'],
    'a story' => ['contact', ['answer' => 'fix', 'text' => str_repeat('MARKTYPED ', 21)], 'validation_failed'],
    'a list' => ['website', ['answer' => 'fix', 'text' => ['4,500']], 'validation_failed'],
    'another answer' => ['website', ['answer' => 'agreed'], 'validation_failed'],
    'no answer' => ['website', [], 'validation_failed'],
]);

it('takes the right one of two values as the deal, and asks no more', function (string $right, int $deal) {
    $story = afterStory();
    // The first deal stands, and in a later call they said yes to another price.
    $asked = TwoValues::ask(Known::of($story['file']->fresh()));
    $ids = array_column(array_column($asked['facts'], null, 'status'), 'id', 'status');

    $fact = topicAnswer($story, $asked['topic_id'], ['fact_id' => $ids[$right]])->assertOk()->json('fact');

    expect($fact)->toMatchArray(['status' => 'agreed'])->and($fact['value']['value'])->toBe($deal)
        ->and(factDeals($story))->toBe(['website' => $deal])
        ->and(factAsks($story))->toBe([])
        ->and(TwoValues::ask(Known::of($story['file']->fresh())))->toBeNull();
})->with([['accepted', 6000], ['agreed', 5000]]);

it('makes a price that only stands in a paper the deal by the person\'s own word, also when the press comes twice', function () {
    $story = afterStory();
    factAnswer($story, $story['heard']['website']->id, ['answer' => 'not_important'])->assertOk();
    $paper = packWritten($story['paper'], $story['topics']['website'], 1, 'Website 6,500 SAR', ['happened_at' => packTime('2026-12-20 09:00'), 'value' => ['kind' => 'amount', 'value' => 6500, 'unit' => 'SAR']]);
    $pick = fn (): array => topicAnswer($story, $story['topics']['website']->id, ['fact_id' => $paper->id])->assertOk()->json('fact');

    $first = $pick();

    expect($first)->toMatchArray(['status' => 'agreed', 'value' => ['kind' => 'amount', 'value' => 6500, 'unit' => 'SAR']])
        ->and($first['id'])->not->toBe($paper->id)
        ->and($first['proof'][0])->toMatchArray(['kind' => 'user', 'text' => 'Website 6,500 SAR'])
        ->and(factDeals($story))->toBe(['website' => 6500]);
    $facts = ClientFact::query()->count();
    expect($pick())->toEqual($first)->and(ClientFact::query()->count())->toBe($facts);
});

it('lets the person say later, and asks again on their next day', function () {
    $story = afterStory();
    $topic = $story['topics']['website']->id;

    topicAnswer($story, $topic, ['later' => true])->assertOk()->assertExactJson(['fact' => null]);

    $asks = fn (): bool => TwoValues::ask(Known::of($story['file']->fresh())) !== null;
    // Later is for the whole day: its yes is not asked in another form either.
    expect($asks())->toBeFalse()->and(factAsks($story))->toBe([]);
    $this->travelTo(packTime('2026-12-25 23:59:00'));
    expect($asks())->toBeFalse()->and(factAsks($story))->toBe([]);
    $this->travelTo(packTime('2026-12-26 00:01:00'));
    expect($asks())->toBeTrue()->and(factAsks($story))->toBe([$story['heard']['website']->id]);
});

it('takes no answer about a fact of another topic, and none without a choice', function () {
    $story = afterStory();
    $topic = $story['topics']['website']->id;

    topicAnswer($story, $topic, ['fact_id' => $story['heard']['pages']->id])->assertNotFound();
    topicAnswer($story, $topic, [])->assertStatus(422);
    topicAnswer($story, $topic, ['later' => false])->assertStatus(422);
    topicAnswer($story, $topic, ['later' => true, 'fact_id' => $story['heard']['website']->id])->assertStatus(422);
    expect(factDeals($story))->toBe([])->and($story['topics']['website']->refresh()->asked_at)->toBeNull();
});

it('leaves none of the words anywhere they can be read: activity, log, error reports, files, mails', function () {
    // Disks of its own: other tests that run beside it keep their files in the same folders.
    foreach (['recordings', 'local', 'public', 'downloads'] as $disk) {
        Fx::fakeDisk($disk);
    }
    $search = MarkerSearch::listen();
    $story = afterStory();
    $typed = 'MARKTYPED signs for us';
    // Seven digits: four of them stand by chance in one of the many random ids of a run.
    $secret = ['MARKNAME', 'MARKQUOTE', 'MARKTYPED', 'MARKOPEN', '7,654,321', '7654321', '7,321,654', '7321654'];
    $topic = packTopic($story['file'], 'secret', 'price', ['en' => 'MARKNAME']);
    $price = packWaits($story['after'], $topic, 700_000, 'MARKQUOTE seven million, in words', 7654321);
    $person = packSaid($story['after'], packTopic($story['file'], 'who', 'person', ['en' => 'MARKNAME two']), 710_000, 'MARKQUOTE signs');

    afterAsk($story)->assertOk();
    factAnswer($story, $price->id, ['answer' => 'fix', 'text' => 'MARKOPEN about 7,321,654'])->assertStatus(422);
    factAnswer($story, $price->id, ['answer' => 'fix', 'text' => '7,321,654'])->assertOk();
    factAnswer($story, $price->id, ['answer' => 'right'])->assertStatus(409);
    factAnswer($story, $person->id, ['answer' => 'fix', 'text' => $typed])->assertOk();
    topicAnswer($story, $topic->id, ['later' => true])->assertOk();

    // The words are there, encrypted, and only behind the door; as plain text they are nowhere.
    expect($search->find(['MARKTYPED']))->toBe(['table client_facts.quote: MARKTYPED'])
        ->and($search->find($secret, rawOnly: true, except: ['table client_topics']))->toBe([]) // A topic's name is plain in its own table.
        ->and($search->find($secret, except: ['table client_topics', 'table client_facts']))->toBe([]);
});
