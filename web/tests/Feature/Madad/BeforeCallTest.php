<?php

declare(strict_types=1);

use App\Models\Client;
use App\Services\Madad\Pack\BeforeCall;
use App\Services\Madad\Pack\Known;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/pack_world.php';

/*
| The page before a call (docs/MADAD_API.md, MM-05): what was agreed last and what is still open with one person, each
| with its proof. Anybody can stand behind the person who reads it, so nothing of their private rules is on it.
*/

uses(ApiClient::class);

/** What the person's own app gets for [$file]. */
function beforeAsk(array $story, ?string $file = null): TestResponse
{
    return test()->api(Fx::token(Fx::device($story['user'])))->getJson('/api/madad/projects/'.($file ?? $story['file']->id).'/before');
}

/** @return list<string> what is open, as "what topic" */
function beforeOpen(Client $file): array
{
    return array_map(fn (array $open): string => $open['what'].' '.($open['topic']['id'] ?? '-'), BeforeCall::of($file->fresh())['open']);
}

it('shows what was agreed last and what is open, each with where it was said', function () {
    $story = packStory();
    packDoor();
    $line = fn (string $call, int $ms, string $by, string $quote, string $at): array => ['kind' => 'call', 'recording_id' => $story['calls'][$call]->id, 'start_ms' => $ms, 'end_ms' => $ms + 3000,
        'said_by' => $by, 'quote' => $quote, 'quote_lang' => 'en', 'at' => $at, 'playable' => true];

    beforeAsk($story)->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertExactJson([
        'file' => ['id' => $story['file']->id, 'name' => 'James · Harbor Foods', 'kind' => 'client'],
        'where' => ['country' => 'GB', 'city' => 'london', 'tz' => 'Europe/London', 'country_names' => ['en' => 'United Kingdom', 'ar' => 'المملكة المتحدة', 'ur' => 'سلطنت متحدہ'],
            'city_names' => ['en' => 'London', 'ar' => 'لندن', 'ur' => 'لندن']],
        'where_guess' => null, 'where_ask' => false,
        'read' => ['done' => 4, 'of' => 4],
        'counts' => ['calls' => 3, 'voice_notes' => 0, 'documents' => 1, 'knows' => 4, 'agreed' => 1, 'open' => 2, 'last_call_at' => '2026-12-15T10:00:00+03:00'],
        'last_agreed' => [
            'id' => $story['facts']['website']->id, 'topic' => ['id' => 'website', 'kind' => 'price', 'names' => ['en' => 'Website', 'ar' => 'الموقع', 'ur' => 'ویب سائٹ']],
            'by' => 'them', 'value' => ['kind' => 'amount', 'value' => 5000, 'unit' => 'riyal'], 'tax' => 'plus', 'at' => '2026-12-01T15:12:00+03:00', 'closed_by' => 'user',
            'proof' => [
                $line('first', 872_000, 'them', 'Five thousand for the website is fine.', '2026-12-01T15:12:00+03:00'),
                ['end_ms' => 877_500] + $line('first', 876_000, 'me', 'Yes, agreed.', '2026-12-01T15:12:04+03:00'),
            ],
        ],
        'which' => null,
        'open' => [
            ['what' => 'promise', 'id' => $story['facts']['logo']->id, 'topic' => ['id' => 'logo-payment', 'kind' => 'promise', 'names' => ['en' => 'Logo payment', 'ar' => 'دفعة الشعار', 'ur' => 'لوگو کی ادائیگی']],
                'by' => 'them', 'due' => '2026-12-27', 'late' => false, 'checked' => false, 'times' => 2, 'proof' => [
                    $line('third', 224_000, 'them', 'The logo, next week.', '2026-12-15T10:03:44+03:00'),
                    $line('first', 1_204_000, 'them', 'I will pay for the logo next week.', '2026-12-01T15:17:32+03:00'),
                ]],
            ['what' => 'offer', 'id' => $story['facts']['payment']->id, 'topic' => ['id' => 'first-payment', 'kind' => 'payment', 'names' => ['en' => 'First payment', 'ar' => 'الدفعة الأولى', 'ur' => 'پہلی ادائیگی']],
                'by' => 'me', 'value' => ['kind' => 'percent', 'value' => 50], 'at' => '2026-12-08T10:06:10+03:00', 'checked' => false,
                'proof' => [$line('second', 370_000, 'me', 'Fifty percent before we start.', '2026-12-08T10:06:10+03:00')]],
        ],
        'sentences' => ['state' => 'none', 'items' => []],
    ]);
});

it('puts first what is late, then a yes that waits, then the promises by their day, then offers; at most six', function () {
    $story = packStory();
    ['file' => $file, 'topics' => $topics, 'calls' => $calls] = $story;
    $promise = fn (string $slug, ?string $due) => packSaid($calls['third'], packTopic($file, $slug, 'promise', ['en' => $slug]), 5000, "The {$slug}.", ['value' => array_filter(['kind' => 'day', 'value' => 'tomorrow', 'due' => $due])]);
    packDeal($calls['third'], $topics['app'], 9000, 'Two thousand for the app.', 2000, ['status' => 'accepted', 'closed_by' => null, 'verdict' => null, 'confirmed_at' => null]);
    $promise('text', null);
    $promise('photos', '2026-12-24');
    expect(beforeOpen($file))->toBe(['promise photos', 'yes_waits mobile-app', 'promise logo-payment', 'promise text', 'offer first-payment']);

    // The day itself still counts, in the person's own time zone: it is 25 December in Riyadh, and still the 24th in New York.
    $story['user']->forceFill(['timezone' => 'America/New_York'])->save();
    $this->travelTo(packTime('2026-12-25 06:00'));
    expect(beforeOpen($file)[0])->toBe('yes_waits mobile-app');

    $promise('contract', '2026-12-01');
    $promise('invoice', '2026-11-30');
    expect(beforeOpen($file))->toBe(['promise invoice', 'promise contract', 'yes_waits mobile-app', 'promise photos', 'promise logo-payment', 'promise text']);
});

it('says whose yes waits for the person', function (string $said, string $yes) {
    $story = packStory();
    packDeal($story['calls']['third'], $story['topics']['app'], 9000, 'Two thousand for the app.', 2000, ['status' => 'accepted', 'said_by' => $said, 'closed_by' => null, 'verdict' => null, 'confirmed_at' => null,
        'answer' => ['segment_index' => 1, 'said_by' => $yes, 'quote' => 'Yes, agreed.', 'start_ms' => 13_000, 'end_ms' => 14_000]]);
    [$waits] = array_values(array_filter(BeforeCall::of($story['file']->fresh())['open'], fn (array $open): bool => $open['what'] === 'yes_waits'));

    expect($waits)->toMatchArray(['by' => $said, 'yes_by' => $yes])
        // The proof says the same: the words, and then the yes of the other side.
        ->and(array_column($waits['proof'], 'said_by'))->toBe([$said, $yes]);
})->with(['they said yes to ours' => ['me', 'them'], 'we said yes to theirs' => ['them', 'me']]);

it('shows an offer only while it is the newest word on its topic', function (array $newer, bool $shown) {
    $story = packStory();
    packSaid($story['calls']['third'], $story['topics']['payment'], 1000, 'Newer words.', $newer);

    expect(in_array('offer first-payment', beforeOpen($story['file']), true))->toBe($shown);
})->with([
    'another offer' => [['status' => 'offered', 'value' => ['kind' => 'percent', 'value' => 40]], true],
    'somebody named another number' => [['value' => ['kind' => 'percent', 'value' => 30]], false],
    'they agreed' => [['status' => 'agreed', 'closed_by' => 'user', 'value' => ['kind' => 'percent', 'value' => 40], 'answer' => ['quote' => 'Yes.', 'start_ms' => 5000]], false],
    'something without a number' => [['value' => null], true],
]);

it('says who said the yes that waits, and asks about none that is older than the deal', function () {
    $story = packStory();
    ['file' => $file, 'topics' => $topics, 'calls' => $calls] = $story;
    $waits = ['status' => 'accepted', 'closed_by' => null, 'verdict' => null, 'confirmed_at' => null];
    $page = fn (): array => array_map(fn (array $open): array => [$open['topic']['id'], $open['by'], $open['yes_by'], $open['value']['value']],
        array_values(array_filter(BeforeCall::of($file->fresh())['open'], fn (array $open): bool => $open['what'] === 'yes_waits')));
    packDeal($calls['first'], $topics['website'], 100_000, 'Four thousand five hundred.', 4500, $waits); // Fourteen minutes before the deal.
    packDeal($calls['third'], $topics['app'], 9000, 'Two thousand for the app.', 2000, $waits);
    packDeal($calls['third'], $topics['discount'], 12_000, 'I give you a hundred less.', 100, [...$waits, 'said_by' => 'me', 'answer' => ['said_by' => 'them', 'quote' => 'Good.', 'start_ms' => 15_000]]);
    expect($page())->toBe([['discount', 'me', 'them', 100], ['mobile-app', 'them', 'me', 2000]]);

    // While a call is unread no deal is sure, and the old yes is as old as before.
    packCall($file, '2026-12-20 10:00', read: false);
    expect($page())->toHaveCount(2);
    packDeal($calls['third'], $topics['website'], 20_000, 'Four thousand eight hundred.', 4800, $waits);
    // A newer one beside the deal is asked too, as "Which one is right?", and not a second time here.
    [$newer, $deal] = BeforeCall::of($file->fresh())['which']['facts'];
    expect([$newer['topic']['id'], $newer['by'], $newer['yes_by'], $newer['value']['value'], $deal['status']])->toBe(['website', 'them', 'me', 4800, 'agreed'])
        ->and($page())->toHaveCount(2);
});

it('shows a promise once, as a promise, however it stands', function (array $how) {
    $story = packStory();
    packSaid($story['calls']['third'], $story['topics']['logo'], 900_000, 'I pay it on Sunday.', [...$how, 'value' => ['kind' => 'weekday', 'value' => 'sunday', 'due' => '2026-12-27']]);

    expect(beforeOpen($story['file']))->toBe(['promise logo-payment', 'offer first-payment']);
})->with([
    'with a yes' => [['status' => 'accepted', 'answer' => ['said_by' => 'me', 'quote' => 'Good.', 'start_ms' => 905_000]]],
    'nobody answered it' => [['status' => 'offered']],
]);

it('still shows an offer behind which something was only promised', function () {
    $story = packStory();
    packSaid($story['calls']['third'], $story['topics']['payment'], 900_000, 'I send you the paper on Sunday.', ['kind' => 'promise', 'status' => 'offered', 'value' => ['kind' => 'weekday', 'value' => 'sunday', 'due' => '2026-12-27']]);

    expect(beforeOpen($story['file']))->toContain('offer first-payment')->toContain('promise first-payment');
});

it('says that a value was only "about" so much', function () {
    $story = packStory();
    $about = ['value' => ['kind' => 'amount', 'value' => 4000, 'unit' => 'riyal', 'soft' => true]];
    packSaid($story['calls']['third'], $story['topics']['payment'], 1000, 'Around four thousand.', ['status' => 'offered', ...$about]);
    $offer = fn (): array => collect(BeforeCall::of($story['file']->fresh())['open'])->firstWhere('what', 'offer');
    expect($offer())->toMatchArray(['value' => ['kind' => 'amount', 'value' => 4000, 'unit' => 'riyal'], 'soft' => true]);

    packSaid($story['calls']['third'], $story['topics']['payment'], 5000, 'Four thousand.', ['status' => 'offered', 'value' => ['kind' => 'amount', 'value' => 4000, 'unit' => 'riyal']]);
    expect($offer())->not->toHaveKey('soft');
});

it('says how much of the file is read, and nothing more of a file nobody read', function () {
    $story = packStory();
    packDoor();
    // While a later call is not read, nobody can say what was agreed last. What is open stays open.
    packCall($story['file'], '2026-12-20 10:00', read: false);
    $answer = beforeAsk($story)->assertOk();
    expect($answer->json('read'))->toBe(['done' => 4, 'of' => 5])
        ->and($answer->json('last_agreed'))->toBeNull()
        ->and($answer->json('open'))->toHaveCount(2);

    $empty = Client::factory()->create(['user_id' => $story['user']->id, 'name' => 'New Person']);
    beforeAsk($story, $empty->id)->assertOk()->assertExactJson(['file' => ['id' => $empty->id, 'name' => 'New Person', 'kind' => null], 'where' => null, 'where_guess' => null, 'where_ask' => true, 'read' => ['done' => 0, 'of' => 0],
        'counts' => ['calls' => 0, 'voice_notes' => 0, 'documents' => 0, 'knows' => 0, 'agreed' => 0, 'open' => 0, 'last_call_at' => null], 'last_agreed' => null, 'which' => null, 'open' => [], 'sentences' => ['state' => 'none', 'items' => []]]);
});

it('shows nothing of a private rule, also not that there is one', function () {
    $story = packStory();
    packDoor();
    $with = (string) beforeAsk($story)->assertOk()->getContent();
    expect($with)->not->toContain('4,321')->not->toContain('"value":4321')->not->toContain('discount')->not->toContain('over 700')->toContain('Five thousand for the website');

    $door = Known::of($story['file'])->door;
    array_map(fn (array $rule) => $door->removeRule($rule['id']), $door->privateRules());
    expect(beforeAsk($story)->getContent())->toBe($with);
});

it('shows each person their own file only, with nothing of any other', function () {
    $files = factsTwoOfEverything();
    packDoor();
    foreach ($files as $name => $w) {
        $token = Fx::token(Fx::device($w['user'], ['workspace_id' => $w['client']->workspace_id]));
        foreach ($files as $other => $o) {
            $answer = $this->api($token)->getJson("/api/madad/projects/{$o['client']->id}/before");
            $own = substr($name, 0, 2) === substr($other, 0, 2);
            expect($answer->status())->toBe($own ? 200 : 404, "{$name} asks for {$other}")
                ->and(factsForeignMarkers($answer->getContent(), $files, $own ? $other : 'none'))->toBe([])
                ->and(str_contains((string) $answer->getContent(), 'MARKRULE'))->toBeFalse()
                ->and(str_contains((string) $answer->getContent(), "MARKFACT{$other}"))->toBe($own);
        }
    }
});
