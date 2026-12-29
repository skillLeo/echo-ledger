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
| the way to the call, nothing to press on them, and nothing of it anywhere else. All people, days and prices are invented.
*/

uses(ApiClient::class);

beforeEach(function (): void {
    ['user' => $this->person, 'file' => $this->file, 'calls' => $this->calls, 'topics' => $this->topics] = packStory();
    packDoor();
    $this->actingAs($this->person, 'web');
    Filament::setCurrentPanel('app');
});

afterEach(fn () => Fx::cleanupDisks());

/** The whole row: both readings are a list in it. */
const TWO_WAYS_ROW = '#<li class="pp-row pp-two".*?</ul>.*?</li>#s';

/** The words of the row, without tags and the marks around a value. */
function twoWaysRow(string $html): string
{
    preg_match(TWO_WAYS_ROW, $html, $row);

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

it('shows both readings at their thing, with the words and the minute, and nothing to press', function (string $lang, string $thing, string $first, string $second, string $mark): void {
    app()->setLocale($lang);
    packTwoWays($this->calls['third'], $this->topics['logo'], $lang);
    $html = Livewire::test(Person::class, ['project' => $this->file->id])->assertOk()->html();
    [$one, $two] = TWO_WAYS_SAID[$lang];

    expect(twoWaysRow($html))->toContain($thing)->toContain($first)->toContain($second)->toContain("“{$one}”")->toContain("“{$two}”")->toContain($mark)->toContain('5:10')
        ->and($html)->toContain('?t=310000');
    preg_match(TWO_WAYS_ROW, $html, $row);
    expect($row[0])->not->toContain('<button')->not->toContain('wire:click')->and(substr_count($row[0], '<a '))->toBe(1);
    // It stands right behind the row of its thing.
    $logo = array_find(People::one($this->file)['topics'], static fn (array $row): bool => $row['topic']['id'] === 'logo-payment')['id'];
    preg_match_all('/data-two-ways|wire:key="fact-\w+"/', $html, $rows);
    expect(array_count_values($rows[0])['data-two-ways'])->toBe(1)->and($rows[0][array_search('data-two-ways', $rows[0], true) - 1])->toBe("wire:key=\"fact-{$logo}\"");
})->with([
    'en' => ['en', 'Logo payment', 'by Monday 21 December', 'by Friday 25 December', 'Not heard clearly'],
    'ar' => ['ar', 'دفعة الشعار', 'الموعد: الإثنين 21 ديسمبر', 'الموعد: الجمعة 25 ديسمبر', 'لم أسمع هذه الكلمة بوضوح'],
    'ur' => ['ur', 'لوگو کی ادائیگی', '21 دسمبر', '25 دسمبر', 'یہ لفظ صاف سنائی نہیں دیا'],
]);

it('shows a promise and its day once', function (?string $topic): void {
    $promise = packTwoWays($this->calls['third'], $this->topics['logo'], 'en');
    // As a reading saves it: a promise and a day of the same thing are two topics with one name.
    $own = $topic === 'own' ? packTopic($this->file, 'logo-payment-date', 'date', ['en' => 'logo payment', 'ar' => 'دفعة الشعار'])->id : null;
    $promise->replicate()->fill(['kind' => 'date', 'topic_id' => $topic === 'same' ? $promise->topic_id : $own, 'fingerprint' => null])->save();

    expect(twoWaysDoor()->heardTwoWays())->toHaveCount(1)->and(twoWaysDoor()->heardTwoWays()[0]['topic_id'])->toBeIn([$promise->topic_id, $own ?? $promise->topic_id]);
})->with(['the day has the same topic' => ['same'], 'the day has a topic of its own' => ['own'], 'the day is about nothing' => [null]]);

it('shows the yes in the one row about two facts, whichever of them has it', function (bool $isFirst, ?string $topic): void {
    $price = packTwoWays($this->calls['third'], $this->topics['app'], 'en', price: true);
    $own = $topic === 'own' ? packTopic($this->file, 'mobile-app-payment', 'payment', ['en' => 'Mobile app'])->id : null;
    $payment = $price->replicate()->fill(['kind' => 'payment', 'topic_id' => $own, 'status' => 'offered', 'answer' => null, 'second' => [...$price->second, 'status' => 'offered', 'answer' => null], 'fingerprint' => null]);
    // Whichever was saved first, or was said a moment later.
    $payment->fill(['happened_at' => $isFirst ? $price->happened_at->copy()->subSecond() : $price->happened_at->copy()->addSecond()])->save();

    [$row] = twoWaysDoor()->heardTwoWays();
    expect(twoWaysDoor()->heardTwoWays())->toHaveCount(1)->and($row['answer']['quote'] ?? null)->toBe('Okay, agreed.')->and($row['topic_id'])->not->toBeNull()
        ->and(twoWaysRow(Livewire::test(Person::class, ['project' => $this->file->id])->html()))->toContain('“Okay, agreed.”');
})->with(['the other one is older' => [true], 'the other one is newer' => [false]])->with(['a topic of its own' => ['own'], 'about nothing' => [null]]);

it('shows two things that were said in one sentence apart', function (): void {
    $promise = packTwoWays($this->calls['third'], $this->topics['logo'], 'en');
    $promise->replicate()->fill(['kind' => 'date', 'topic_id' => packTopic($this->file, 'photos-date', 'date', ['en' => 'Photos'])->id, 'fingerprint' => null])->save();

    expect(array_column(twoWaysDoor()->heardTwoWays(), 'kind'))->toEqualCanonicalizing(['promise', 'date']);
});

it('shows a price with a yes to it together with that yes', function (): void {
    $fact = packTwoWays($this->calls['third'], $this->topics['app'], 'en', price: true);
    $row = twoWaysRow(Livewire::test(Person::class, ['project' => $this->file->id])->html());

    expect($row)->toContain('Not heard clearly')->toContain('5,000 riyals')->toContain('9,000 riyals')->toContain('“Okay, agreed.”')->and($fact->status)->toBe('accepted');
});

it('shows the page of a file in which nothing else is known', function (): void {
    ClientFact::query()->withoutGlobalScopes()->where('client_id', $this->file->id)->delete();
    packTwoWays($this->calls['third'], $this->topics['logo'], 'en');
    $html = Livewire::test(Person::class, ['project' => $this->file->id])->html();

    expect(twoWaysRow($html))->toContain('Not heard clearly')->and($html)->not->toContain('Madad knows nothing here yet');
});

it('gives the apps both readings apart from what is known, and takes no answer to them', function (): void {
    $before = twoWaysApi($this->person, 'GET', "projects/{$this->file->id}")->assertOk()->json();
    $fact = packTwoWays($this->calls['third'], $this->topics['logo'], 'en');
    $answer = twoWaysApi($this->person, 'GET', "projects/{$this->file->id}")->assertOk()->json();
    [$one, $two] = TWO_WAYS_SAID['en'];

    expect($before)->not->toHaveKey('two_ways')->and(array_diff_key($answer, ['two_ways' => 0]))->toBe($before)->and($answer['two_ways'])->toHaveCount(1)
        ->and($answer['two_ways'][0])->toMatchArray(['id' => $fact->id, 'kind' => 'promise', 'by' => 'them'])->not->toHaveKey('asks')->topic->toMatchArray(['id' => 'logo-payment'])
        ->readings->toBe([['quote' => $one, 'value' => ['kind' => 'date', 'value' => ['day' => 21, 'month' => 12]], 'due' => '2026-12-21'], ['quote' => $two, 'value' => ['kind' => 'date', 'value' => ['day' => 25, 'month' => 12]], 'due' => '2026-12-25']])
        ->and($answer['two_ways'][0]['proof'][0])->toMatchArray(['kind' => 'call', 'start_ms' => 310_000]);

    // No answer for a fact is one for this, and there is no other.
    $was = $fact->refresh()->getRawOriginal();
    foreach ([['answer' => 'right'], ['answer' => 'not_important'], ['answer' => 'fix', 'text' => '27 December']] as $body) {
        twoWaysApi($this->person, 'POST', "facts/{$fact->id}/answer", $body)->assertStatus(409);
    }
    foreach (['first', 'second', 'neither'] as $which) {
        twoWaysApi($this->person, 'POST', "facts/{$fact->id}/answer", ['answer' => $which])->assertStatus(422);
    }
    expect($fact->refresh()->getRawOriginal())->toBe($was)->and(People::one($this->file)['two_ways'])->toHaveCount(1);
});

it('is an unknown address for everybody else', function (): void {
    $fact = packTwoWays($this->calls['third'], $this->topics['logo'], 'en');
    $stranger = User::factory()->create();

    twoWaysApi($stranger, 'POST', "facts/{$fact->id}/answer", ['answer' => 'right'])->assertNotFound();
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
    twoWaysApi($this->person, 'POST', "facts/{$fact->id}/answer", ['answer' => 'right'])->assertNotFound();
    expect($fact->refresh())->proof_state->toBe('doubt')->verdict->toBeNull();
});
