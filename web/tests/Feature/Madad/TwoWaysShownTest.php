<?php

declare(strict_types=1);

use App\Filament\Pages\Madad\Person;
use App\Models\ClientFact;
use App\Models\User;
use App\Services\InterfaceFlags;
use App\Services\Madad\People;
use App\Services\Madad\ProjectFacts;
use Filament\Facades\Filament;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/pack_world.php';
require_once __DIR__.'/Support/two_ways_world.php';

/*
| What two engines heard differently, on the page of its person and for the apps (docs/MADAD_API.md): both readings at their thing,
| one press, and nothing of it anywhere else. All people, days and prices are invented.
*/

uses(ApiClient::class);

beforeEach(function (): void {
    ['user' => $this->person, 'file' => $this->file, 'calls' => $this->calls, 'topics' => $this->topics] = packStory();
    packDoor();
    $this->actingAs($this->person, 'web');
    Filament::setCurrentPanel('app');
});

afterEach(fn () => Fx::cleanupDisks());

/** The words of the row, without tags and the marks around a value. */
function twoWaysRow(string $html): string
{
    preg_match('#<li class="pp-row pp-two".*?</li>#s', $html, $row);

    return trim((string) preg_replace(['/[\x{2066}-\x{2069}]/u', '/[\s\x{a0}]+/u'], ['', ' '], html_entity_decode(strip_tags(str_replace('<', ' <', $row[0] ?? '')), ENT_QUOTES)));
}

function twoWaysApi(User $user, string $method, string $path, array $body = []): TestResponse
{
    return test()->api(Fx::token(Fx::device($user)))->json($method, "/api/madad/{$path}", $body);
}

function twoWaysDoor(): ProjectFacts
{
    return ProjectFacts::of(test()->file->id, (int) test()->file->workspace_id, (int) test()->person->id);
}

it('shows both readings at their thing, with the words, the question and the minute', function (string $lang, string $asks, string $first, string $second, string $mark, string $neither): void {
    app()->setLocale($lang);
    packTwoWays($this->calls['third'], $this->topics['logo'], $lang);
    $html = Livewire::test(Person::class, ['project' => $this->file->id])->assertOk()->html();
    [$one, $two] = TWO_WAYS_SAID[$lang];

    expect(twoWaysRow($html))->toContain($asks)->toContain($first)->toContain($second)->toContain("“{$one}”")->toContain("“{$two}”")->toContain($mark)->toContain($neither)->toContain('5:10')
        ->and($html)->toContain('?t=310000');
    // It stands right behind the row of its thing.
    $logo = array_find(People::one($this->file)['topics'], static fn (array $row): bool => $row['topic']['id'] === 'logo-payment')['id'];
    preg_match_all('/data-two-ways|wire:key="fact-\w+"/', $html, $rows);
    expect(array_count_values($rows[0])['data-two-ways'])->toBe(1)->and($rows[0][array_search('data-two-ways', $rows[0], true) - 1])->toBe("wire:key=\"fact-{$logo}\"");
})->with([
    'en' => ['en', 'Two dates. Which one is right?', 'by Monday 21 December', 'by Friday 25 December', 'Not heard clearly', 'Neither'],
    'ar' => ['ar', 'تاريخان. أيهما الصحيح؟', 'الموعد: الإثنين 21 ديسمبر', 'الموعد: الجمعة 25 ديسمبر', 'لم أسمع هذه الكلمة بوضوح', 'لا هذا ولا ذاك'],
    'ur' => ['ur', 'دو تاریخیں۔ کون سی درست ہے؟', '21 دسمبر', '25 دسمبر', 'یہ لفظ صاف سنائی نہیں دیا', 'دونوں نہیں'],
]);

it('takes one press, says what it did, and the row is gone', function (string $which, string $says, ?string $quote): void {
    $id = packTwoWays($this->calls['third'], $this->topics['logo'], 'en')->id;
    $page = Livewire::test(Person::class, ['project' => $this->file->id])->call('heard', $id, $which)->assertNotified($says);

    expect(twoWaysRow($page->html()))->toBe('')->and(twoWaysDoor()->fact($id)['quote'] ?? null)->toBe($quote);
    // The page was open on two screens: the other press comes too late, says so and changes nothing.
    $page->call('heard', $id, $which === 'first' ? 'second' : 'first')->assertNotified('Not saved. Please try again.');
    expect(twoWaysDoor()->fact($id)['quote'] ?? null)->toBe($quote);
})->with([
    'the first' => ['first', 'Saved as right', TWO_WAYS_SAID['en'][0]],
    'the second' => ['second', 'Saved as right', TWO_WAYS_SAID['en'][1]],
    'neither' => ['neither', 'Left out', null],
]);

it('asks once about a promise and its day, and one press answers for both', function (?string $topic, string $which): void {
    $promise = packTwoWays($this->calls['third'], $this->topics['logo'], 'en');
    // As a reading saves it: a promise and a day of the same thing are two topics with one name.
    $own = $topic === 'own' ? packTopic($this->file, 'logo-payment-date', 'date', ['en' => 'logo payment', 'ar' => 'دفعة الشعار'])->id : null;
    $day = $promise->replicate()->fill(['kind' => 'date', 'topic_id' => $topic === 'same' ? $promise->topic_id : $own, 'fingerprint' => null]);
    $day->save();
    expect(twoWaysDoor()->heardTwoWays())->toHaveCount(1)->and(twoWaysDoor()->heardTwoWays()[0]['topic_id'])->toBeIn([$promise->topic_id, $own ?? $promise->topic_id]);

    twoWaysDoor()->heardRight(twoWaysDoor()->heardTwoWays()[0]['id'], $which);
    expect(twoWaysDoor()->heardTwoWays())->toBe([])->and($promise->refresh()->verdict)->toBe($which === 'neither' ? 'not_important' : 'right')->and($day->refresh()->verdict)->toBe($promise->verdict)->and($day->quote)->toBe($promise->quote);
})->with(['the day has the same topic' => ['same'], 'the day has a topic of its own' => ['own'], 'the day is about nothing' => [null]])->with(['first', 'second', 'neither']);

it('shows the yes in the one question about two rows, whichever of them has it', function (bool $isFirst, ?string $topic): void {
    $price = packTwoWays($this->calls['third'], $this->topics['app'], 'en', price: true);
    $own = $topic === 'own' ? packTopic($this->file, 'mobile-app-payment', 'payment', ['en' => 'Mobile app'])->id : null;
    $payment = $price->replicate()->fill(['kind' => 'payment', 'topic_id' => $own, 'status' => 'offered', 'answer' => null, 'second' => [...$price->second, 'status' => 'offered', 'answer' => null], 'fingerprint' => null]);
    // Whichever was saved first, or was said a moment later.
    $payment->fill(['happened_at' => $isFirst ? $price->happened_at->copy()->subSecond() : $price->happened_at->copy()->addSecond()])->save();

    [$row] = twoWaysDoor()->heardTwoWays();
    expect(twoWaysDoor()->heardTwoWays())->toHaveCount(1)->and($row['answer']['quote'] ?? null)->toBe('Okay, agreed.')->and($row['topic_id'])->not->toBeNull()
        ->and(twoWaysRow(Livewire::test(Person::class, ['project' => $this->file->id])->html()))->toContain('“Okay, agreed.”');
    twoWaysDoor()->heardRight($row['id'], 'second');
    expect($price->refresh()->status)->toBe('agreed')->and($payment->refresh()->status)->toBe('offered')->and(twoWaysDoor()->heardTwoWays())->toBe([]);
})->with(['the other one is older' => [true], 'the other one is newer' => [false]])->with(['a topic of its own' => ['own'], 'about nothing' => [null]]);

it('answers an app with what stands now when they take the reading of older words', function (): void {
    $fact = packTwoWays($this->calls['third'], $this->topics['logo'], 'en');
    $fact->update(['second' => [...$fact->second, 'is_theirs' => true]]);

    $ids = [];
    foreach ([1, 2] as $press) {
        $answer = twoWaysApi($this->person, 'POST', "facts/{$fact->id}/answer", ['answer' => 'second'])->assertOk()->json('fact');
        expect($answer['value'])->toBe(['kind' => 'date', 'value' => ['day' => 25, 'month' => 12]], "press {$press}");
        $ids[] = $answer['id'];
    }
    expect(array_unique($ids))->toHaveCount(1)->and($ids[0])->not->toBe($fact->id)->and(ClientFact::query()->withoutGlobalScopes()->findOrFail($ids[0]))->source_type->toBe('user')->proof_state->toBe('ok');
});

it('asks apart about two things that were said in one sentence', function (): void {
    $promise = packTwoWays($this->calls['third'], $this->topics['logo'], 'en');
    $promise->replicate()->fill(['kind' => 'date', 'topic_id' => packTopic($this->file, 'photos-date', 'date', ['en' => 'Photos'])->id, 'fingerprint' => null])->save();

    twoWaysDoor()->heardRight($promise->id, 'second');
    expect(twoWaysDoor()->heardTwoWays())->toHaveCount(1)->and(twoWaysDoor()->heardTwoWays()[0]['kind'])->toBe('date');
});

it('shows a price with a yes to it together with that yes', function (): void {
    $fact = packTwoWays($this->calls['third'], $this->topics['app'], 'en', price: true);
    $row = twoWaysRow(Livewire::test(Person::class, ['project' => $this->file->id])->html());

    expect($row)->toContain('Two prices. Which one is right?')->toContain('5,000 riyals')->toContain('9,000 riyals')->toContain('“Okay, agreed.”')->and($fact->status)->toBe('accepted');
});

it('shows the page of a file in which nothing else is known', function (): void {
    ClientFact::query()->withoutGlobalScopes()->where('client_id', $this->file->id)->delete();
    packTwoWays($this->calls['third'], $this->topics['logo'], 'en');
    $html = Livewire::test(Person::class, ['project' => $this->file->id])->html();

    expect(twoWaysRow($html))->toContain('Two dates. Which one is right?')->and($html)->not->toContain('Madad knows nothing here yet');
});

it('gives the apps both readings apart from what is known, and takes their answer', function (string $which, ?string $quote): void {
    $before = twoWaysApi($this->person, 'GET', "projects/{$this->file->id}")->assertOk()->json();
    $fact = packTwoWays($this->calls['third'], $this->topics['logo'], 'en');
    $answer = twoWaysApi($this->person, 'GET', "projects/{$this->file->id}")->assertOk()->json();
    [$one, $two] = TWO_WAYS_SAID['en'];

    expect($before)->not->toHaveKey('two_ways')->and(array_diff_key($answer, ['two_ways' => 0]))->toBe($before)->and($answer['two_ways'])->toHaveCount(1)
        ->and($answer['two_ways'][0])->toMatchArray(['id' => $fact->id, 'kind' => 'promise', 'by' => 'them', 'asks' => 'dates'])->topic->toMatchArray(['id' => 'logo-payment'])
        ->readings->toBe([['quote' => $one, 'value' => ['kind' => 'date', 'value' => ['day' => 21, 'month' => 12]], 'due' => '2026-12-21'], ['quote' => $two, 'value' => ['kind' => 'date', 'value' => ['day' => 25, 'month' => 12]], 'due' => '2026-12-25']])
        ->and($answer['two_ways'][0]['proof'][0])->toMatchArray(['kind' => 'call', 'start_ms' => 310_000]);

    // The answers for a fact are none for this, and the other way round.
    twoWaysApi($this->person, 'POST', "facts/{$fact->id}/answer", ['answer' => 'right'])->assertStatus(409);
    twoWaysApi($this->person, 'POST', "facts/{$fact->id}/answer", ['answer' => 'third'])->assertStatus(422);
    foreach ([1, 2] as $press) {
        expect(twoWaysApi($this->person, 'POST', "facts/{$fact->id}/answer", ['answer' => $which])->assertOk()->json('fact.proof.0.quote'))->toBe($quote, "press {$press}");
    }
    twoWaysApi($this->person, 'POST', "facts/{$fact->id}/answer", ['answer' => $which === 'first' ? 'neither' : 'first'])->assertStatus(409);
    expect(People::one($this->file))->not->toHaveKey('two_ways');
})->with([
    'the first' => ['first', TWO_WAYS_SAID['en'][0]],
    'the second' => ['second', TWO_WAYS_SAID['en'][1]],
    'neither' => ['neither', null],
]);

it('is an unknown address for everybody else', function (): void {
    $fact = packTwoWays($this->calls['third'], $this->topics['logo'], 'en');
    $stranger = User::factory()->create();

    twoWaysApi($stranger, 'POST', "facts/{$fact->id}/answer", ['answer' => 'first'])->assertNotFound();
    twoWaysApi($stranger, 'GET', "projects/{$this->file->id}")->assertNotFound();
    expect($fact->refresh())->proof_state->toBe('doubt')->verdict->toBeNull();
});

it('is as before while it is switched off: no page, no answer, and nothing changes', function (): void {
    $fact = packTwoWays($this->calls['third'], $this->topics['logo'], 'en');
    foreach ([InterfaceFlags::MD_PEOPLE, InterfaceFlags::MD_WINDOW] as $flag) {
        app(InterfaceFlags::class)->set($flag, false, 0, [], []);
    }

    $this->get("/app/people/{$this->file->id}")->assertNotFound();
    twoWaysApi($this->person, 'GET', "projects/{$this->file->id}")->assertNotFound();
    twoWaysApi($this->person, 'POST', "facts/{$fact->id}/answer", ['answer' => 'first'])->assertNotFound();
    expect($fact->refresh())->proof_state->toBe('doubt')->verdict->toBeNull();
});
