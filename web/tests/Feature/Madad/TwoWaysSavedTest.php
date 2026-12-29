<?php

declare(strict_types=1);

use App\Enums\TranscriptKind;
use App\Models\ClientFact;
use App\Models\ClientFactSource;
use App\Models\User;
use App\Services\CredentialVault;
use App\Services\InterfaceFlags;
use App\Services\Madad\Facts\Claim;
use App\Services\Madad\KnownForExport;
use App\Services\Madad\Pack\BeforeCall;
use App\Services\Madad\Pack\CallPack;
use App\Services\Madad\Pack\Known;
use App\Services\Madad\People;
use App\Services\Madad\ProjectFacts;
use App\Services\Madad\Reading\Claims;
use App\Services\Madad\Reading\FactModel;
use App\Services\Madad\Reading\NamedTopic;
use App\Services\Madad\TwoValues;
use App\Services\TranscriptEditor;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/Support/reading_world.php';

/*
| What two engines heard differently waits in its project with both readings, on the whole way from the finished words to the file. It
| is known nowhere: not before the next call, not in it, not after it, not on the page of an agreement. The person takes one reading,
| or neither, and that holds. All people, days and prices are invented.
*/

beforeEach(function () {
    config(['madad.open' => true]);
    app(InterfaceFlags::class)->set(InterfaceFlags::MD_PEOPLE, true, 0, [], [], 'everyone');
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    $this->model = new ReadCallJobModel;
    app()->instance(FactModel::class, new TwoWaysModel($this->model));
    Queue::fake();
    $this->freezeSecond();
    $this->travelTo('2027-08-03 10:00:00');
});

/** Says of every promise what it is about, as the real one does: the photos. */
final class TwoWaysModel implements FactModel
{
    public function __construct(private readonly ReadCallJobModel $model) {}

    public function read(string $source, array $lines, array $topics, Closure $pay): Claims
    {
        $said = $this->model->read($source, $lines, $topics, $pay);
        $about = static fn (Claim $claim): Claim => $claim->kind !== 'promise' || preg_match('/photos|الصور|تصویریں/u', $claim->quote) !== 1 ? $claim : new Claim($claim->ref, $claim->quote, 'promise', 'said', topic: 'Photos', topicWords: ['photos', 'الصور', 'تصویریں']);

        return new Claims(array_map($about, $said->claims), array_filter([...$said->topics, 'Photos' => NamedTopic::fresh('promise', ['en' => 'photos', 'ar' => 'الصور', 'ur' => 'تصویریں'], [], $lines)]));
    }

    public function version(): string
    {
        return $this->model->version();
    }
}

const TWO_DAYS = ['I will send the photos by 21 August.', 'I will send the photos by 25 August.'];

const TWO_PRICES = ['The website is five thousand riyals.', 'The website is nine thousand riyals.'];

/** The second engine has heard other words in a line, or is no longer asked about it (null). */
function twoWaysSays(array $w, ?string $second, int $line = 0): array
{
    $segments = $w['transcript']->refresh()->segments;
    unset($segments[$line]['check']);
    $segments[$line] = $second === null ? $segments[$line] : [...$segments[$line], 'check' => ['provider' => 'groq', 'label' => 'Groq', 'text' => $second]];
    $w['transcript']->update(['segments' => $segments]);

    return $w;
}

/** A call that was read, whose first line two engines heard differently. */
function twoWaysCall(array $w, array $readings = TWO_DAYS, string $by = 'Me', array $then = [['Client', 'Good.']], array $call = []): array
{
    $w = twoWaysSays(readJobCall($w, [[$by, $readings[0]], ...$then], $call), $readings[1]);
    readJobRun();

    return $w;
}

/** @return list<string> what is known in the file: its kind, its value, the last day that keeps it, how it stands */
function twoWaysKnown(array $w): array
{
    $rows = array_map(fn (array $fact): string => preg_replace('/ +/', ' ', trim($fact['kind'].' '.($fact['value']['value'] ?? '').' '.($fact['value']['due'] ?? '').' '.$fact['status'].' '.$fact['verdict'])), readJobDoor($w)->facts());
    sort($rows);

    return $rows;
}

/** @return list<array{0: string, 1: string|null}> the words of both readings of all that waits */
function twoWaysAsked(array $w): array
{
    return array_map(static fn (array $fact): array => [$fact['quote'], $fact['second']['quote'] ?? null], readJobDoor($w)->heardTwoWays());
}

/** Everything that is told or shown as known: the pack of the next call, the page before it, the lists of the file. */
function twoWaysTold(array $w): string
{
    $file = $w['client']->refresh();
    $door = readJobDoor($w);
    $known = Known::of($file);

    return (string) json_encode([CallPack::of($file), BeforeCall::of($file), $door->facts(), $door->waiting(), $door->doubts(), $door->deal(), $door->counts(), $known->facts, $known->deals, $door->heardIn($w['session']->id),
    ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
}

it('keeps a promise with two days as in doubt, with both readings, and never as known', function (string $line, string $second, string $first, string $other) {
    $w = twoWaysCall(readJobFile(), [$line, $second]);

    expect(twoWaysKnown($w))->toBe([])->and(twoWaysAsked($w))->toBe([[$line, $second]])
        ->and(readJobDoor($w)->heardTwoWays()[0])->kind->toBe('promise')->said_by->toBe('me')->value->toMatchArray(['due' => $first])->two_ways->toBeTrue()
        ->and(readJobDoor($w)->heardTwoWays()[0]['second']['value']['due'] ?? null)->toBe($other)
        ->and(readJobSource($w))->state->toBe('read')->kept->toBe(0)->dropped->toBe(['unclear' => 1]);
})->with([
    'en' => [...TWO_DAYS, '2027-08-21', '2027-08-25'],
    'ar' => ['سأرسل الصور يوم 21 أغسطس.', 'سأرسل الصور يوم 25 أغسطس.', '2027-08-21', '2027-08-25'],
    'ur' => ['میں 21 اگست تک تصویریں بھیج دوں گا۔', 'میں 25 اگست تک تصویریں بھیج دوں گا۔', '2027-08-21', '2027-08-25'],
]);

it('tells the next call and every page exactly what they were told without it', function (array $readings, string $by, array $then) {
    $said = [['Client', 'The app is three thousand riyals.'], ['Me', 'I must think about it.']];
    $told = [];
    foreach ([$readings, ['We looked at the garden for a while.', null]] as $n => [$first, $second]) {
        $w = readJobFile();
        $w = twoWaysCall($w, [$first, $second ?? 'We looked at the garden for a time.'], $by, [...$then, ...$said]);
        expect(readJobDoor($w)->heardTwoWays())->toHaveCount($n === 0 ? 1 : 0);
        // The same file but for ids, and for the one line that is read.
        $told[] = preg_replace(['/01[0-9a-hjkmnp-tv-z]{24}/i', '/"(line|start_ms|end_ms|segment_index|workspace_id|user_id)":\d+/', '/Invented Trading \w+/'], '-', twoWaysTold($w));
        expect($told[$n])->not->toContain($readings[1])->not->toContain($readings[0]);
    }

    expect($told[0])->toBe($told[1]);
})->with([
    'a promise' => [TWO_DAYS, 'Me', []],
    'a price with a yes' => [TWO_PRICES, 'Me', [['Client', 'Okay, agreed.']]],
]);

it('takes the reading that the person taps, and it is a fact like any other', function (string $which, array $fact, string $words) {
    $w = twoWaysCall(readJobFile());
    $door = readJobDoor($w);
    $id = $door->heardTwoWays()[0]['id'];

    expect($door->heardRight($id, $which))->toBe('stands')->and(twoWaysAsked($w))->toBe([])->and(twoWaysKnown($w))->toBe($fact)
        ->and($door->fact($id))->quote->toBe($words)->checked->toBeTrue()->two_ways->toBeFalse()
        ->and($door->fact($id)['proof'][0])->toMatchArray(['kind' => 'call', 'recording_id' => $w['session']->id, 'start_ms' => 0, 'said_by' => 'me', 'quote' => $words]);
    // The same press once more changes nothing, and another one comes too late.
    expect($door->heardRight($id, $which))->toBe('stands')->and($door->heardRight($id, $which === 'first' ? 'second' : 'first'))->toBeNull()
        ->and($door->heardRight($id, 'neither'))->toBeNull()->and(twoWaysKnown($w))->toBe($fact);
})->with([
    'the first' => ['first', ['promise 21-8 2027-08-21 said right'], TWO_DAYS[0]],
    'the second' => ['second', ['promise 25-8 2027-08-25 said right'], TWO_DAYS[1]],
]);

it('asks about a word that the first engine was not sure of, and keeps the answer', function (string $lang, array $readings, array $marks, string $which, Closure $later) {
    $w = twoWaysSays(readJobCall(readJobFile(), [['Me', $readings[0]], ['Client', 'Hm.'], ['Client', 'Good.']]), $readings[1]);
    $segments = $w['transcript']->refresh()->segments;
    $segments[0] = [...$segments[0], ...$marks, 'language' => $lang];
    $w['transcript']->update(['segments' => $segments, 'meta' => ['double_check' => ['provider' => 'groq', 'checked' => 1, 'disagreements' => 1]]]);
    readJobRun();
    $door = readJobDoor($w);
    expect($door->facts())->toBe([])->and($door->heardTwoWays())->toHaveCount(1)->and(twoWaysAsked($w)[0][0])->toContain(explode(' ', $readings[0])[0]);

    $door->heardRight($door->heardTwoWays()[0]['id'], $which);
    $right = ($lang === 'en' ? ['first' => 5000, 'second' => 9000] : ['first' => '21-8', 'second' => '25-8'])[$which];
    $known = static fn (): array => array_map(static fn (array $fact): mixed => $fact['value']['value'], readJobDoor($w)->facts());
    expect($known())->toBe([$right]);
    foreach ([1, 2] as $n) {
        $later($w, $n);
        readJobRun();
        expect($known())->toBe([$right])->and(twoWaysAsked($w))->toBe([])->and(twoWaysBeside($w))->toBe([]);
    }
})->with([
    'en' => ['en', TWO_PRICES, ['words' => [['text' => 'five', 'start_ms' => 0, 'end_ms' => 300, 'confidence' => 0.1]]]],
    'en, the whole line' => ['en', TWO_PRICES, ['uncertain' => true]],
    'ar' => ['ar', ['سأرسل لك الصور يوم 21 أغسطس.', 'سأرسل لك الصور يوم 25 أغسطس.'], ['words' => [['text' => '21', 'start_ms' => 0, 'end_ms' => 300, 'confidence' => 0.1]]]],
    'ur' => ['ur', ['میں 21 اگست تک تصویریں بھیج دوں گا۔', 'میں 25 اگست تک تصویریں بھیج دوں گا۔'], ['words' => [['text' => '21', 'start_ms' => 0, 'end_ms' => 300, 'confidence' => 0.1]]]],
])->with(['first', 'second'])->with([
    'another line is corrected' => [fn (array $w, int $n) => app(TranscriptEditor::class)->edit($w['transcript']->refresh(), [2 => "Very good, number {$n}."])],
    'the call is read once more' => [function (array $w, int $n): void {
        readJobSource($w)->update(['state' => 'waiting', 'reason' => 'asked', 'text_hash' => null, 'tries' => 0, 'parts' => 0, 'read_at' => null]);
        readJobNext($w);
    }],
]);

it('leaves it out when neither is right, and asks no more', function () {
    $w = twoWaysCall(readJobFile());
    $door = readJobDoor($w);
    $id = $door->heardTwoWays()[0]['id'];

    expect($door->heardRight($id, 'neither'))->toBe('out')->and(twoWaysAsked($w))->toBe([])->and(twoWaysKnown($w))->toBe([])
        ->and($door->heardRight($id, 'neither'))->toBe('out')->and($door->heardRight($id, 'first'))->toBeNull()->and($door->confirm($id))->toBeFalse()->and($door->fact($id))->toBeNull();
});

it('leaves it out when the right reading is no such fact', function () {
    $w = twoWaysCall(readJobFile(), ['The website is five thousand riyals.', 'The website is not five thousand riyals.']);
    $door = readJobDoor($w);
    $id = $door->heardTwoWays()[0]['id'];

    expect($door->heardTwoWays()[0]['second'])->toBe(['quote' => 'The website is not five thousand riyals.'])->and($door->heardRight($id, 'second'))->toBe('out')
        ->and($door->heardRight($id, 'second'))->toBe('out')->and($door->heardRight($id, 'first'))->toBeNull()->and(twoWaysKnown($w))->toBe([])->and(twoWaysAsked($w))->toBe([]);
});

it('has the old answers do nothing to it', function () {
    $w = twoWaysCall(readJobFile());
    $door = readJobDoor($w);
    $id = $door->heardTwoWays()[0]['id'];

    expect($door->confirm($id))->toBeFalse()->and($door->notImportant($id))->toBeFalse()->and($door->fix($id, 'by 23 August', ['kind' => 'date', 'value' => '23-8']))->toBeNull()
        ->and($door->heardRight(ClientFact::query()->withoutGlobalScopes()->whereKey($id)->value('id'), 'first'))->toBe('stands');
    // Nor does this answer reach a fact that both engines heard.
    $sure = readJobCall($w, [['Me', 'I will send the plan by 30 August.'], ['Client', 'Good.']]);
    readJobRun();
    $plain = array_find($door->facts(), fn (array $fact): bool => $fact['source']['recording_id'] === $sure['session']->id);
    foreach (['first', 'second', 'neither'] as $which) {
        expect($door->heardRight($plain['id'], $which))->toBeNull();
    }
    expect($door->fact($plain['id']))->verdict->toBeNull();
});

it('makes a yes in the call the deal with the reading that is right', function (string $which, int $price) {
    $w = twoWaysCall(readJobFile(), TWO_PRICES, 'Me', [['Client', 'Okay, agreed.']]);
    $door = readJobDoor($w);
    expect($door->waiting())->toBe([])->and($door->deal())->toBe([])->and($door->heardTwoWays()[0]['proof'])->toHaveCount(2);

    expect($door->heardRight($door->heardTwoWays()[0]['id'], $which))->toBe('stands');

    expect(array_values($door->deal()))->toHaveCount(1)->and(array_first($door->deal()))->status->toBe('agreed')->closed_by->toBe('user')->and(array_first($door->deal())['value']['value'])->toBe($price);
})->with(['the first' => ['first', 5000], 'the second' => ['second', 9000]]);

it('never touches a deal by itself, and asks which of two prices is right after the tap', function () {
    $w = readJobCall(readJobFile(), [['Me', 'The website is four thousand riyals.'], ['Client', 'Okay, agreed.']], ['started_at' => now()->subDay(), 'ended_at' => now()->subDay()->addMinutes(10)]);
    readJobRun();
    $door = readJobDoor($w);
    expect($door->confirm($door->waiting()[0]['id']))->toBeTrue()->and(array_first($door->deal())['value']['value'])->toBe(4000);

    twoWaysCall($w, TWO_PRICES, 'Me', [['Client', 'I must think about it.']]);
    expect(array_first($door->deal())['value']['value'])->toBe(4000)->and($door->doubts())->toBe([])->and($door->heardTwoWays())->toHaveCount(1);

    expect($door->heardRight($door->heardTwoWays()[0]['id'], 'second'))->toBe('stands');
    expect(array_first($door->deal())['value']['value'])->toBe(4000)->and(array_map(fn (array $fact): mixed => $fact['value']['value'], $door->doubts()))->toBe([9000])
        ->and(Known::of($w['client'])->topics)->not->toBe([])->and($door->heardTwoWays())->toBe([]);
});

/** A deal of a day before: the website for this many thousand. */
function twoWaysDeal(array $w, string $thousand = 'four'): array
{
    $w = readJobCall($w, [['Me', "The website is {$thousand} thousand riyals."], ['Client', 'Okay, agreed.']], ['started_at' => now()->subDay(), 'ended_at' => now()->subDay()->addMinutes(10)]);
    readJobRun();
    readJobDoor($w)->confirm(readJobDoor($w)->waiting()[0]['id']);

    return $w;
}

/** @return list<mixed> the prices that wait beside another one: "Which one is right?" */
function twoWaysBeside(array $w): array
{
    return array_map(static fn (array $fact): mixed => $fact['value']['value'], readJobDoor($w)->doubts());
}

/** The same call with a new transcript: its first line in these words, and in these of the second engine. */
function twoWaysAnew(array $w, string $line, ?string $second, array $then): void
{
    $lines = readJobLines([['Me', $line], ...$then]);
    $second === null ?: $lines[0]['check'] = ['provider' => 'groq', 'label' => 'Groq', 'text' => $second];
    $new = $w['session']->transcripts()->create(['kind' => TranscriptKind::Alternate, 'provider' => 'groq', 'status' => 'completed', 'language' => 'en', 'text' => 'x', 'segments' => $lines]);
    $w['session']->transcripts()->where('kind', TranscriptKind::Previous)->delete(); // a call keeps one
    $w['transcript']->update(['kind' => TranscriptKind::Previous]);
    $new->update(['kind' => TranscriptKind::Final, 'completed_at' => now()]);
    readJobNext($w);
}

it('shows the yes that belongs to only one of the readings, before anybody makes a deal of it', function (string $yes, string $which, string $status) {
    $w = twoWaysCall(readJobFile(), TWO_PRICES, 'Me', [['Client', $yes]]);
    $door = readJobDoor($w);
    [$row] = $door->heardTwoWays();
    expect($row['proof'])->toHaveCount(2)->and($row['proof'][1]['quote'])->toContain('agreed')->and($door->waiting())->toBe([])->and($door->deal())->toBe([]);

    expect($door->heardRight($row['id'], $which))->toBe('stands')->and($door->fact($row['id']))->status->toBe($status);
})->with([
    'a yes to the second, and it is the second' => ['Okay, agreed, nine thousand.', 'second', 'agreed'],
    'a yes to the second, but it is the first' => ['Okay, agreed, nine thousand.', 'first', 'offered'],
    'a yes to the first, and it is the first' => ['Okay, agreed, five thousand.', 'first', 'agreed'],
    'a yes to the first, but it is the second' => ['Okay, agreed, five thousand.', 'second', 'offered'],
]);

it('keeps the answer about a price that waits beside a deal, and asks nothing twice', function (array $then, string $which, int $price, Closure $later) {
    $w = twoWaysCall(twoWaysDeal(readJobFile()), TWO_PRICES, 'Me', $then);
    readJobDoor($w)->heardRight(readJobDoor($w)->heardTwoWays()[0]['id'], $which);
    $all = static fn (): array => [twoWaysKnown($w), twoWaysBeside($w), array_map(static fn (array $fact): mixed => [$fact['value']['value'], $fact['status']], [...array_values(readJobDoor($w)->deal()), ...readJobDoor($w)->waiting()])];
    $before = $all();
    expect($before[0])->toContain('price 4000 agreed right')->and($before[1])->toBe([$price])->and(twoWaysAsked($w))->toBe([]);

    $later($w, $then);
    readJobRun();

    expect(twoWaysAsked($w))->toBe([])->and($all())->toBe($before);
    // And then the person says which price counts: one deal, and no question is left.
    $door = readJobDoor($w);
    $door->choose($door->doubts()[0]['topic_id'], $door->doubts()[0]['id']);
    expect($door->doubts())->toBe([])->and(array_column(array_column($door->deal(), 'value'), 'value'))->toBe([$price]);
})->with([
    'nobody said yes' => [[['Client', 'I must think about it.'], ['Client', 'Good.']]],
    'with a yes' => [[['Client', 'Okay, agreed.'], ['Client', 'Good.']]],
])->with(['the first' => ['first', 5000], 'the second' => ['second', 9000]])->with([
    'another line is corrected' => [fn (array $w, array $then) => app(TranscriptEditor::class)->edit($w['transcript']->refresh(), [2 => 'Very good.'])],
    'the call is read once more' => [function (array $w, array $then): void {
        readJobSource($w)->update(['state' => 'waiting', 'reason' => 'asked', 'text_hash' => null, 'tries' => 0, 'parts' => 0, 'read_at' => null]);
        readJobNext($w);
    }],
    'the call has a new transcript' => [fn (array $w, array $then) => twoWaysAnew($w, ...[...TWO_PRICES, $then])],
]);

it('asks about two things of one line apart, and one tap answers for one of them', function (string $which, array $known) {
    $w = twoWaysCall(readJobFile(), ['The website is five thousand riyals. The app is five thousand riyals.', 'The website is nine thousand riyals. The app is nine thousand riyals.'], 'Me', [['Client', 'I must think about it.']]);
    $door = readJobDoor($w);
    $slugs = array_column($door->topics(), 'slug', 'id');
    $things = fn (): array => array_map(fn (array $fact): string => $slugs[$fact['topic_id']], $door->heardTwoWays());
    expect($things())->toEqualCanonicalizing(['website-price', 'app-price']);

    $app = array_find($door->heardTwoWays(), fn (array $fact): bool => $slugs[$fact['topic_id']] === 'app-price');
    $door->heardRight($app['id'], $which);

    expect($things())->toBe(['website-price'])->and(readJobFacts($w))->toBe($known);
})->with([['first', ['app-price 5000 offered']], ['second', ['app-price 9000 offered']], ['neither', []]]);

it('keeps every later answer about a reading that was taken', function (array $readings, string $which, Closure $answer, Closure $later) {
    $then = [['Client', 'I must think about it.'], ['Client', 'Good.']];
    $w = twoWaysCall(readJobFile(), $readings, 'Me', $then);
    $door = readJobDoor($w);
    [$row] = $door->heardTwoWays();
    $door->heardRight($row['id'], $which);
    $answer($door, $row['id'], $row['kind'] === 'price');
    $before = twoWaysKnown($w);

    foreach ([1, 2] as $_) {
        $later($w, $readings, $then);
        readJobRun();
        expect(twoWaysAsked($w))->toBe([])->and(twoWaysKnown($w))->toBe($before)->and(twoWaysBeside($w))->toBe([]);
    }
})->with(['a day' => [TWO_DAYS], 'a price' => [TWO_PRICES]])->with(['first', 'second'])->with([
    'nothing more' => [fn (ProjectFacts $door, string $id, bool $isPrice) => null],
    'not important' => [fn (ProjectFacts $door, string $id, bool $isPrice) => $door->notImportant($id)],
    'fixed' => [fn (ProjectFacts $door, string $id, bool $isPrice) => $isPrice ? $door->fix($id, '7,000 riyals', ['kind' => 'amount', 'value' => 7000, 'unit' => 'riyal'], 'en')
        : $door->fix($id, '27 August', ['kind' => 'date', 'value' => '27-8', 'due' => '2027-08-27'], 'en')],
])->with([
    'another line is corrected' => [function (array $w): void {
        static $n = 0;
        app(TranscriptEditor::class)->edit($w['transcript']->refresh(), [2 => 'Very good, number '.(++$n).'.']);
    }],
    'the call is read once more' => [function (array $w): void {
        readJobSource($w)->update(['state' => 'waiting', 'reason' => 'asked', 'text_hash' => null, 'tries' => 0, 'parts' => 0, 'read_at' => null]);
        readJobNext($w);
    }],
    'the call has a new transcript' => [function (array $w, array $readings, array $then): void {
        $w['transcript'] = $w['session']->refresh()->finalTranscript;
        twoWaysAnew($w, $readings[0], $readings[1], $then);
    }],
]);

/** All that the person sees of a file, without ids: what is known, what waits for their yes, two prices, two readings. */
function twoWaysSeen(array $w): array
{
    $door = readJobDoor($w);
    $says = static fn (array $facts): array => array_map(static fn (array $fact): string => $fact['kind'].' '.json_encode($fact['value']).' '.$fact['status'].' '.$fact['verdict'], $facts);

    // What was put right is history, and says how it stood then.
    $known = array_values(array_filter(twoWaysKnown($w), static fn (string $row): bool => ! str_ends_with($row, ' fixed')));

    return [$known, $says($door->waiting()), $says($door->doubts()), $says(array_values($door->deal())), twoWaysAsked($w)];
}

/** What the person did with the reading they took. */
function twoWaysAnswer(ProjectFacts $door, string $id, string $answer, bool $isPrice): void
{
    match ($answer) {
        'nothing more' => null,
        'not important' => $door->notImportant($id),
        'fixed' => $isPrice ? $door->fix($id, '7,000 riyals', ['kind' => 'amount', 'value' => 7000, 'unit' => 'riyal'], 'en') : $door->fix($id, '27 August', ['kind' => 'date', 'value' => '27-8', 'due' => '2027-08-27'], 'en'),
    };
}

it('asks once more when a new transcript has for sure what the person said was wrong', function (array $readings, string $answer, array $known) {
    $then = [['Client', 'I must think about it.'], ['Client', 'Good.']];
    $w = twoWaysCall(readJobFile(), $readings, 'Me', $then);
    $door = readJobDoor($w);
    $row = $door->heardTwoWays()[0];
    $door->heardRight($row['id'], 'second');
    twoWaysAnswer($door, $row['id'], $answer, $row['kind'] === 'price');
    $w['transcript'] = $w['session']->refresh()->finalTranscript;
    twoWaysAnew($w, $readings[0], null, $then);
    readJobRun();

    $question = [array_map(static fn (string $words): string => rtrim($words, '.'), $readings)];
    $asked = static fn (): array => array_map(static fn (array $two): array => array_map(static fn (?string $words): string => rtrim((string) $words, '.'), $two), twoWaysAsked($w));
    expect($asked())->toBe($question)->and(twoWaysKnown($w))->toBe($known)->and(twoWaysBeside($w))->toBe([]);

    // Another line is corrected, and the call is read once more: it is still a question, and still one.
    app(TranscriptEditor::class)->edit($w['session']->refresh()->finalTranscript, [2 => 'Very good.']);
    readJobRun();
    expect($asked())->toBe($question)->and(twoWaysKnown($w))->toBe($known);
    ClientFactSource::query()->withoutGlobalScopes()->where('transcript_id', $w['session']->refresh()->finalTranscript->id)->first()->update(['state' => 'waiting', 'reason' => 'asked', 'text_hash' => null, 'tries' => 0, 'parts' => 0, 'read_at' => null]);
    readJobNext($w);
    readJobRun();
    expect($asked())->toBe($question)->and(twoWaysKnown($w))->toBe($known);
})->with([
    'a day' => [TWO_DAYS, 'nothing more', []], 'a day, not important' => [TWO_DAYS, 'not important', []],
    'a price' => [TWO_PRICES, 'nothing more', []], 'a price, not important' => [TWO_PRICES, 'not important', []],
]);

it('asks nothing once more when they typed what is right, for that stands', function (array $readings, string $known, string $how) {
    $lines = twoWaysTalk([['Me', ...$readings], ['Client', 'I must think about it.'], ['Client', 'Good.']]);
    $w = readJobCall(readJobFile(), [['Me', 'x']]);
    $w['transcript']->update(['segments' => $lines]);
    readJobRun();
    $door = readJobDoor($w);
    $row = $door->heardTwoWays()[0];
    $door->heardRight($row['id'], 'second');
    twoWaysAnswer($door, $row['id'], 'fixed', $row['kind'] === 'price');
    unset($lines[0]['check']);
    twoWaysOnce('new')($w, $lines);
    expect(twoWaysSeen($w))->toBe([[$known], [], [], [], []]);

    twoWaysOnce($how)($w, $lines);
    expect(twoWaysSeen($w))->toBe([[$known], [], [], [], []]);
})->with(['a day' => [TWO_DAYS, 'promise 27-8 2027-08-27 said'], 'a price' => [TWO_PRICES, 'price 7000 offered']])->with(['edit', 'again', 'new']);

it('shows the yes of the older words once more, and it is a deal again', function (string $which, string $yes, ?string $then, string $status) {
    $prices = ['first' => 5000, 'second' => 9000];
    $w = readJobCall(readJobFile(), [['Me', 'x']]);
    $lines = twoWaysTalk([['Me', ...TWO_PRICES], ['Client', $yes], ['Client', 'Good.']]);
    $w['transcript']->update(['segments' => $lines]);
    readJobRun();
    $door = readJobDoor($w);
    $door->heardRight($door->heardTwoWays()[0]['id'], $which);
    expect(array_column(array_column($door->deal(), 'value'), 'value'))->toBe([$prices[$which]]);

    // Now both engines hear the other price for sure, and the yes as before or not.
    $new = twoWaysTalk([['Me', TWO_PRICES[$which === 'first' ? 1 : 0]], ['Client', $then ?? $yes], ['Client', 'Good.']]);
    twoWaysOnce('new')($w, $new);
    [$row] = $door->heardTwoWays();
    expect($door->deal())->toBe([])->and($row['second']['value']['value'])->toBe($prices[$which])->and($row['second']['answer']['quote'] ?? null)->toBe($status === 'agreed' ? 'Okay, agreed' : null)
        ->and($row['answer']['quote'] ?? null)->toBe(in_array($then, ['I must think about it.', 'Okay, agreed, six thousand.'], true) ? null : 'Okay, agreed')->and($row['answer']['segment_index'] ?? 1)->toBe(1);

    $door->heardRight($row['id'], 'second');
    $stands = array_values(array_filter($door->facts(), static fn (array $fact): bool => $fact['replaced_at'] === null));
    expect($stands)->toHaveCount(1)->and($stands[0]['value']['value'])->toBe($prices[$which])->and($stands[0]['status'])->toBe($status)->and($door->deal())->toHaveCount($status === 'agreed' ? 1 : 0);
})->with([
    'a yes to the second' => ['second', 'Okay, agreed, nine thousand.', null, 'agreed'],
    'a yes to the first' => ['first', 'Okay, agreed, five thousand.', null, 'agreed'],
    'a yes to whatever it was' => ['second', 'Okay, agreed.', null, 'agreed'],
    'no yes is heard any more' => ['second', 'Okay, agreed, nine thousand.', 'I must think about it.', 'offered'],
    'the yes is one to the other price now' => ['second', 'Okay, agreed, nine thousand.', 'Okay, agreed, five thousand.', 'offered'],
    'the yes names a third price now' => ['second', 'Okay, agreed.', 'Okay, agreed, six thousand.', 'offered'],
    'a yes with a day in it' => ['second', 'Okay, agreed, see you on 12 August.', null, 'agreed'],
    'a yes to the first with a day in it' => ['first', 'Okay, agreed, see you on 12 August.', null, 'agreed'],
]);

it('keeps the answer to the question that came once more', function (array $readings, array $values, string $yes, string $which, Closure $later) {
    $then = [['Client', $yes], ['Client', 'Good.']];
    $w = twoWaysCall(readJobFile(), $readings, 'Me', $then);
    readJobDoor($w)->heardRight(readJobDoor($w)->heardTwoWays()[0]['id'], 'second');
    twoWaysAnew($w, $readings[0], null, $then);
    readJobRun();
    $id = readJobDoor($w)->heardTwoWays()[0]['id'];
    $says = $which === 'neither' ? 'out' : 'stands';
    expect(readJobDoor($w)->heardRight($id, $which))->toBe($says)->and(readJobDoor($w)->heardRight($id, $which))->toBe($says)->and(readJobDoor($w)->isAsked($id))->toBeTrue();
    // What stands now, without what it was put right from.
    $stands = static fn (): array => array_values(array_unique(array_map(static fn (array $fact): string => $fact['value']['value'].' '.$fact['status'], array_filter(readJobDoor($w)->facts(), static fn (array $fact): bool => $fact['replaced_at'] === null))));
    $isDeal = is_int($values['first']) && $yes === 'Okay, agreed.';
    $right = $which === 'neither' ? [] : [$values[$which].' '.($isDeal ? 'agreed' : (is_int($values['first']) ? 'offered' : 'said'))];
    expect($stands())->toBe($right)->and(twoWaysAsked($w))->toBe([])->and(readJobDoor($w)->waiting())->toBe([])->and(readJobDoor($w)->deal())->toHaveCount($isDeal && $right !== [] ? 1 : 0);

    foreach ([1, 2] as $_) {
        $w['transcript'] = $w['session']->refresh()->finalTranscript;
        $later($w, $readings, $then);
        readJobRun();
        expect($stands())->toBe($right)->and(twoWaysAsked($w))->toBe([])->and(twoWaysBeside($w))->toBe([])->and(readJobDoor($w)->waiting())->toBe([])->and(readJobDoor($w)->deal())->toHaveCount($isDeal && $right !== [] ? 1 : 0);
    }
})->with([
    'a day' => [TWO_DAYS, ['first' => '21-8', 'second' => '25-8']],
    'a price' => [TWO_PRICES, ['first' => 5000, 'second' => 9000]],
])->with(['with a yes' => ['Okay, agreed.'], 'nobody said yes' => ['I must think about it.']])->with(['first', 'second', 'neither'])->with([
    'another line is corrected' => [function (array $w): void {
        static $n = 0;
        app(TranscriptEditor::class)->edit($w['transcript'], [2 => 'Very good, number '.(++$n).'.']);
    }],
    'the call is read once more' => [function (array $w): void {
        ClientFactSource::query()->withoutGlobalScopes()->where('transcript_id', $w['transcript']->id)->first()->update(['state' => 'waiting', 'reason' => 'asked', 'text_hash' => null, 'tries' => 0, 'parts' => 0, 'read_at' => null]);
        readJobNext($w);
    }],
    'the call has a new transcript, heard two ways' => [fn (array $w, array $readings, array $then) => twoWaysAnew($w, $readings[0], $readings[1], $then)],
    'the call has a new transcript, the two the other way round' => [fn (array $w, array $readings, array $then) => twoWaysAnew($w, $readings[1], $readings[0], $then)],
]);

it('lets the words that the person puts right in a new transcript count as in the first one', function (array $readings, string $which, string $answer, string $yes, bool $isTyped) {
    $then = [['Client', $yes], ['Client', 'Good.']];
    $all = [];
    foreach ([false, true] as $isAnew) {
        $w = twoWaysCall(readJobFile(), $readings, 'Me', $then);
        $door = readJobDoor($w);
        $row = $door->heardTwoWays()[0];
        $door->heardRight($row['id'], $which);
        twoWaysAnswer($door, $row['id'], $answer, $row['kind'] === 'price');
        if ($isAnew) {
            twoWaysAnew($w, $readings[0], $readings[1], $then);
            readJobRun();
        }
        $other = $readings[$which === 'first' ? 1 : 0];
        app(TranscriptEditor::class)->edit($w['session']->refresh()->finalTranscript, [0 => $isTyped ? 'Yes, '.lcfirst($other) : $other]);
        readJobRun();
        $all[] = twoWaysSeen($w);
    }

    expect($all[1])->toBe($all[0])->and($all[0][4])->toBe([]);
    // What they typed is seen, and what they took before it is not. The words of the first engine are the line as it stands: then nothing
    // was typed, and what they said before holds.
    $isTypedNow = $which === 'first' || $isTyped;
    $typed = $readings === TWO_PRICES ? ['first' => 5000, 'second' => 9000] : ['first' => '21-8', 'second' => '25-8'];
    $seen = implode(' ', [...$all[0][0], ...$all[0][1], ...$all[0][2]]);
    expect(str_contains($seen, (string) $typed[$which === 'first' ? 'second' : 'first']))->toBe($isTypedNow)
        ->and(str_contains($seen, (string) $typed[$which]))->toBe(! $isTypedNow && $answer === 'nothing more')
        ->and(str_contains($seen, $readings === TWO_PRICES ? '7000' : '27-8'))->toBe($answer === 'fixed');
})->with(['a day' => [TWO_DAYS], 'a price' => [TWO_PRICES]])->with(['first', 'second'])->with(['nothing more', 'not important', 'fixed'])->with(['with a yes' => ['Okay, agreed.'], 'nobody said yes' => ['I must think about it.']])->with(['in other words' => [true], 'in the words of the other engine' => [false]]);

it('knows in a new transcript that the other price was wrong, also beside a deal', function () {
    $then = [['Client', 'I must think about it.']];
    $w = twoWaysCall(twoWaysDeal(readJobFile()), TWO_PRICES, 'Me', $then);
    readJobDoor($w)->heardRight(readJobDoor($w)->heardTwoWays()[0]['id'], 'second');
    twoWaysAnew($w, TWO_PRICES[0], null, $then);
    readJobRun();

    expect(twoWaysAsked($w))->toHaveCount(1)->and(twoWaysBeside($w))->not->toContain(5000)->and(array_column(array_column(readJobDoor($w)->deal(), 'value'), 'value'))->toBe([4000]);
});

/** A call of these lines, each as [side, words] or [side, words, what the second engine heard], twenty seconds apart. */
function twoWaysTalk(array $said): array
{
    $lines = array_map(static fn (array $line, int $n): array => [...$line, 'start_ms' => $n * 20000, 'end_ms' => $n * 20000 + 4000], readJobLines(array_map(static fn (array $one): array => [$one[0], $one[1]], $said)), array_keys($said));

    return array_map(static fn (array $line, int $n): array => isset($said[$n][2]) ? [...$line, 'check' => ['provider' => 'groq', 'label' => 'Groq', 'text' => $said[$n][2]]] : $line, $lines, array_keys($lines));
}

/** @return Closure(array, array): void the same words once more: a line is corrected, the call is read again, or it has a new transcript */
function twoWaysOnce(string $how): Closure
{
    return static function (array $w, array $lines) use ($how): void {
        $now = $w['session']->refresh()->finalTranscript;
        if ($how === 'edit') {
            static $n = 0;
            app(TranscriptEditor::class)->edit($now, [count($lines) - 1 => 'Very good, number '.(++$n).'.']);
        } elseif ($how === 'again') {
            ClientFactSource::query()->withoutGlobalScopes()->where('transcript_id', $now->id)->first()->update(['state' => 'waiting', 'reason' => 'asked', 'text_hash' => null, 'tries' => 0, 'parts' => 0, 'read_at' => null]);
            readJobNext($w);
        } else {
            $new = $w['session']->transcripts()->create(['kind' => TranscriptKind::Alternate, 'provider' => 'groq', 'status' => 'completed', 'language' => 'en', 'text' => 'x', 'segments' => $lines]);
            $w['session']->transcripts()->where('kind', TranscriptKind::Previous)->delete();
            $now->update(['kind' => TranscriptKind::Previous]);
            $new->update(['kind' => TranscriptKind::Final, 'completed_at' => now()]);
            readJobNext($w);
        }
        readJobRun();
    };
}

it('loses no later price of the call when a reading was taken, and still asks which one counts', function (string $yes, string $which, string $how) {
    $talk = array_map(static fn (int $n): array => [$n % 2 === 1 ? 'Me' : 'Client', "We looked at the garden, part {$n}."], range(1, 4));
    $lines = twoWaysTalk([['Me', ...TWO_PRICES], ['Client', $yes], ...$talk, ['Me', 'The website is six thousand riyals.'], ['Client', $yes], ['Client', 'Good.']]);
    $w = readJobCall(readJobFile(), [['Me', 'x']]);
    $w['transcript']->update(['segments' => $lines]);
    readJobRun();
    $this->travel(5)->minutes();
    $door = readJobDoor($w);
    $door->heardRight($door->heardTwoWays()[0]['id'], $which);
    $taken = ['first' => 5000, 'second' => 9000][$which];
    $all = static fn (): array => [array_map(static fn (array $fact): mixed => $fact['value']['value'], readJobDoor($w)->facts()), twoWaysBeside($w), twoWaysAsked($w)];
    expect($all())->toBe([[6000], [$taken], []]);

    foreach ([1, 2] as $_) {
        $this->travel(5)->minutes();
        twoWaysOnce($how)($w, $lines);
        expect($all())->toBe([[6000], [$taken], []]);
    }
})->with(['nobody said yes' => ['I must think about it.'], 'with a yes' => ['Okay, agreed.']])->with(['first', 'second'])->with(['edit', 'again', 'new']);

it('takes no other line of the call away with an answer about one', function (array $readings, int $line, string $which, string $how) {
    $talk = [['Client', 'I must think about it.']];
    $lines = twoWaysTalk([...($line === 0 ? [] : [['Me', $readings[0]]]), ['Me', ...$readings], ...$talk, ...($line === 0 ? [['Me', $readings[0]]] : []), ['Client', 'Good.']]);
    $w = readJobCall(readJobFile(), [['Me', 'x']]);
    $w['transcript']->update(['segments' => $lines]);
    readJobRun();
    $this->travel(5)->minutes();
    $door = readJobDoor($w);
    // The same day said again for sure settles it in the call itself: it is known from the later line, and nothing is asked.
    $isSettled = $readings === TWO_DAYS && $line === 0;
    expect($door->heardTwoWays())->toHaveCount($isSettled ? 0 : 1)->and(array_map(static fn (array $fact): array => [$fact['value']['value'], $fact['source']['line']], $door->facts()))->toBe([[$readings === TWO_PRICES ? 5000 : '21-8', $line === 0 ? 2 : 0]]);
    $isSettled ?: $door->heardRight($door->heardTwoWays()[0]['id'], $which);
    $all = static fn (): array => [array_map(static fn (array $fact): string => $fact['value']['value'].' at '.$fact['source']['line'], readJobDoor($w)->facts()), twoWaysBeside($w), twoWaysAsked($w)];
    $before = $all();
    // What both engines heard in the other line is there, known or beside the one that was taken.
    expect(implode(' ', $before[0]).' '.implode(' ', $before[1]))->toContain($readings === TWO_PRICES ? '5000' : '21-8')->and($before[2])->toBe([]);

    foreach ([1, 2] as $_) {
        $this->travel(5)->minutes();
        twoWaysOnce($how)($w, $lines);
        expect($all())->toBe($before);
    }
})->with(['a day' => [TWO_DAYS], 'a price' => [TWO_PRICES]])->with(['said again later' => [0], 'said before' => [1]])->with(['first', 'second', 'neither'])->with(['edit', 'again', 'new']);

it('takes no thing from a sure price when a later one is in doubt, and asks about both after the answer', function (array $mark, string $yes, string $which, string $how) {
    $lines = twoWaysTalk([['Me', 'The website is six thousand riyals.'], ['Client', $yes], ['Client', 'We looked at the garden.'], ['Me', ...TWO_PRICES], ['Client', 'Good.']]);
    $w = readJobCall(readJobFile(), [['Me', 'x']]);
    $lines[3] = [...$lines[3], ...$mark];
    $w['transcript']->update(['segments' => $lines]);
    readJobRun();
    $this->travel(5)->minutes();
    $door = readJobDoor($w);
    $website = array_find($door->topics(), static fn (array $topic): bool => $topic['kind'] === 'price')['id'];
    $all = static fn (): array => [array_map(static fn (array $fact): array => [$fact['value']['value'], $fact['topic_id']], readJobDoor($w)->facts()), array_map(static fn (array $fact): array => [$fact['value']['value'], $fact['topic_id']], readJobDoor($w)->doubts()), twoWaysAsked($w)];
    $six = [6000, $website];
    $isDeal = $yes === 'Okay, agreed.';
    expect($all())->toBe([[$six], [], [TWO_PRICES]])->and($door->waiting())->toHaveCount($isDeal ? 1 : 0);

    $door->heardRight($door->heardTwoWays()[0]['id'], $which);
    $taken = ['first' => 5000, 'second' => 9000][$which] ?? null;
    $after = $all();
    // One of them is known and the other one waits beside it, or both wait: the person is asked, and none is lost.
    expect($after[2])->toBe([])->and([...$after[0], ...$after[1]])->toEqualCanonicalizing($taken === null ? [$six] : [$six, [$taken, $website]])
        ->and(TwoValues::ask(Known::of($w['client']->refresh()))['facts'] ?? [])->toHaveCount($taken === null ? 0 : 2);
    foreach ([1, 2] as $_) {
        $this->travel(5)->minutes();
        twoWaysOnce($how)($w, $lines);
        expect($all())->toBe($after);
    }
})->with([
    'a word was not sure' => [['words' => [['text' => 'five', 'start_ms' => 60000, 'end_ms' => 60300, 'confidence' => 0.1]]]], 'the line was not sure' => [['uncertain' => true]],
])->with(['nobody said yes' => ['I must think about it.'], 'with a yes' => ['Okay, agreed.']])->with(['first', 'second', 'neither'])->with(['edit', 'again', 'new']);

it('still asks about a sure price beside an old deal when a later one is in doubt', function (string $which) {
    $w = twoWaysDeal(readJobFile());
    $w = readJobCall($w, [['Me', 'x']]);
    $lines = twoWaysTalk([['Me', 'The website is six thousand riyals.'], ['Client', 'Okay, agreed.'], ['Client', 'We looked at the garden.'], ['Me', ...TWO_PRICES], ['Client', 'I must think about it.']]);
    $w['transcript']->update(['segments' => [...array_slice($lines, 0, 3), [...$lines[3], 'uncertain' => true], $lines[4]]]);
    readJobRun();
    $door = readJobDoor($w);
    $website = array_find($door->topics(), static fn (array $topic): bool => $topic['kind'] === 'price')['id'];
    $says = static fn (array $facts): array => array_map(static fn (array $fact): array => [$fact['value']['value'], $fact['topic_id']], $facts);
    // The old deal is known, and the 6,000 that got a yes waits beside it, as without the price in doubt.
    expect($says($door->facts()))->toBe([[4000, $website]])->and($says($door->doubts()))->toBe([[6000, $website]])->and($says($door->waiting()))->toBe([[6000, $website]])->and(twoWaysAsked($w))->toBe([TWO_PRICES]);

    $door->heardRight($door->heardTwoWays()[0]['id'], $which);
    $taken = ['first' => [[5000, $website]], 'second' => [[9000, $website]], 'neither' => []][$which];
    $door = readJobDoor($w);
    expect($says($door->facts()))->toBe([[4000, $website]])->and($says($door->doubts()))->toEqualCanonicalizing([[6000, $website], ...$taken])->and($says($door->waiting()))->toBe([[6000, $website]])->and(twoWaysAsked($w))->toBe([]);
})->with(['first', 'second', 'neither']);

it('finds the line of an answer again when new words have it some seconds later or earlier', function (array $readings, array $values, int $by, bool $isSure, string $answer) {
    $talk = [['Client', 'I must think about it.'], ['Client', 'Good.']];
    $w = readJobCall(readJobFile(), [['Me', 'x']]);
    $w['transcript']->update(['segments' => array_map(static fn (array $line): array => [...$line, 'start_ms' => $line['start_ms'] + 30000, 'end_ms' => $line['end_ms'] + 30000], twoWaysTalk([['Me', ...$readings], ...$talk]))]);
    readJobRun();
    $door = readJobDoor($w);
    $row = $door->heardTwoWays()[0];
    $door->heardRight($row['id'], $answer === 'typed' ? 'second' : $answer);
    $answer !== 'typed' ?: twoWaysAnswer($door, $row['id'], 'fixed', $row['kind'] === 'price');
    $this->travel(5)->minutes();

    $lines = twoWaysTalk([['Me', ...($isSure ? [$readings[0]] : $readings)], ...$talk]);
    $lines[0] = [...$lines[0], 'start_ms' => 30000 + $by * 1000, 'end_ms' => 34000 + $by * 1000];
    twoWaysOnce('new')($w, $lines);
    // What they took or typed stands, or both are asked about once more. It is never turned round without a word.
    [$known, $asked] = match (true) {
        $answer === 'neither' => [[], []],
        $answer === 'second' && $isSure => [[], [$readings]],
        default => [[$values[$answer]], []],
    };
    expect(array_map(static fn (string $row): string => str_replace(' right', '', $row), twoWaysSeen($w)[0]))->toBe($known)->and(twoWaysAsked($w))->toBe($asked)->and(twoWaysBeside($w))->toBe([]);
})->with([
    'a price' => [TWO_PRICES, ['first' => 'price 5000 offered', 'second' => 'price 9000 offered', 'typed' => 'price 7000 offered']],
    'a day' => [TWO_DAYS, ['first' => 'promise 21-8 2027-08-21 said', 'second' => 'promise 25-8 2027-08-25 said', 'typed' => 'promise 27-8 2027-08-27 said']],
])->with([3, 7, 20, 30, -7, -20])->with(['heard for sure now' => [true], 'heard differently again' => [false]])->with(['first', 'second', 'neither', 'typed']);

it('still asks what two engines heard differently when the person chooses between two other prices', function (bool $isEdited) {
    $w = twoWaysDeal(readJobFile());
    $w = readJobCall($w, [['Me', 'The website is six thousand riyals.'], ['Client', 'I must think about it.']], ['started_at' => now()->subHours(5), 'ended_at' => now()->subHours(4)]);
    readJobRun();
    $door = readJobDoor($w);
    [$six] = $door->doubts();
    $w = twoWaysCall($w, TWO_PRICES, 'Me', [['Client', 'Okay, agreed.'], ['Client', 'Good.']]);
    expect(twoWaysAsked($w))->toBe([TWO_PRICES]);

    $isEdited ? app(TranscriptEditor::class)->edit($w['transcript']->refresh(), [2 => 'Very good.']) : null; // They choose while code looks at new words.
    expect($door->choose($six['topic_id'], $six['id']))->not->toBeNull()->and(array_first($door->deal())['value']['value'])->toBe(6000);
    readJobRun();

    expect(twoWaysAsked($w))->toBe([TWO_PRICES])->and(array_first($door->deal())['value']['value'])->toBe(6000);
})->with(['at once' => [false], 'while its words are looked at' => [true]]);

it('puts a sure fact in doubt when the second engine comes late, and brings it back when both hear the same', function () {
    $w = readJobCall(readJobFile(), [['Me', TWO_DAYS[0]], ['Client', 'Good.']]);
    readJobRun();
    $id = readJobDoor($w)->facts()[0]['id'];
    expect(twoWaysKnown($w))->toBe(['promise 21-8 2027-08-21 said'])->and(twoWaysAsked($w))->toBe([]);

    twoWaysSays($w, TWO_DAYS[1]);
    readJobRun();
    expect(twoWaysKnown($w))->toBe([])->and(twoWaysAsked($w))->toBe([TWO_DAYS])->and(readJobDoor($w)->heardTwoWays()[0]['id'])->toBe($id)->and(readJobSource($w)->kept)->toBe(0);

    twoWaysSays($w, 'I will send photos by August 21.');
    readJobRun();
    expect(twoWaysKnown($w))->toBe(['promise 21-8 2027-08-21 said'])->and(twoWaysAsked($w))->toBe([])->and(readJobDoor($w)->facts()[0])->id->toBe($id)->second->toBeNull()->and($this->model->asked)->toBe(1);
});

it('shows nothing of it while its words are looked at again', function () {
    $w = twoWaysCall(readJobFile());
    app(TranscriptEditor::class)->edit($w['transcript']->refresh(), [1 => 'Very good.']);

    expect(twoWaysAsked($w))->toBe([])->and(twoWaysKnown($w))->toBe([]);
    readJobRun();
    expect(twoWaysAsked($w))->toBe([TWO_DAYS])->and(twoWaysKnown($w))->toBe([]);
});

it('lets the words that the person puts right settle it', function (int $day, ?string $before) {
    $w = twoWaysCall(readJobFile());
    $before === null ?: readJobDoor($w)->heardRight(readJobDoor($w)->heardTwoWays()[0]['id'], $before);

    app(TranscriptEditor::class)->edit($w['transcript']->refresh(), [0 => "I will send all the photos by {$day} August."]);
    readJobRun();

    expect(twoWaysAsked($w))->toBe([])->and(array_map(fn (array $fact): string => $fact['value']['due'], readJobDoor($w)->facts()))->toBe(["2027-08-{$day}"])->and($this->model->asked)->toBe(1);
})->with([
    'to the first' => [21, null], 'to the second' => [25, null], 'to another day' => [27, null],
    'after the first' => [25, 'first'], 'after the second' => [21, 'second'], 'after the second, to the same' => [25, 'second'], 'after the second, to another day' => [27, 'second'], 'after neither, to another day' => [27, 'neither'],
]);

it('keeps the answer whatever comes later', function (string $which, array $fact, Closure $later) {
    $w = twoWaysCall(readJobFile());
    readJobDoor($w)->heardRight(readJobDoor($w)->heardTwoWays()[0]['id'], $which);
    expect(twoWaysKnown($w))->toBe($fact);

    $later($w);
    readJobRun();

    expect(twoWaysKnown($w))->toBe($fact)->and(twoWaysAsked($w))->toBe([]);
})->with([
    'the first' => ['first', ['promise 21-8 2027-08-21 said right']],
    'the second' => ['second', ['promise 25-8 2027-08-25 said right']],
    'neither' => ['neither', []],
])->with([
    'another line is corrected' => [fn (array $w) => app(TranscriptEditor::class)->edit($w['transcript']->refresh(), [1 => 'Very good.'])],
    'the call is read once more' => [function (array $w): void {
        readJobSource($w)->update(['state' => 'waiting', 'reason' => 'asked', 'text_hash' => null, 'tries' => 0, 'parts' => 0, 'read_at' => null]);
        readJobNext($w);
    }],
]);

it('knows the answer in a new transcript of the same call', function (string $which, array $said, array $fact) {
    $w = twoWaysCall(readJobFile());
    readJobDoor($w)->heardRight(readJobDoor($w)->heardTwoWays()[0]['id'], $which);
    [$line, $second] = $said;
    $new = $w['session']->transcripts()->create(['kind' => TranscriptKind::Alternate, 'provider' => 'groq', 'status' => 'completed', 'language' => 'en', 'text' => 'x', 'segments' => array_map(fn (array $one, int $n): array => $n === 0 && $second !== null ? [...$one, 'check' => ['provider' => 'groq', 'label' => 'Groq', 'text' => $second]] : $one,
        readJobLines([['Me', $line], ['Client', 'Good.']]), [0, 1])]);
    $w['transcript']->update(['kind' => TranscriptKind::Previous]);
    $new->update(['kind' => TranscriptKind::Final, 'completed_at' => now()]);
    readJobNext($w);
    readJobRun();

    expect(twoWaysKnown($w))->toBe($fact)->and(twoWaysAsked($w))->toBe([]);
})->with([
    'the first, heard two ways again' => ['first', TWO_DAYS, ['promise 21-8 2027-08-21 said right']],
    'the first, heard by both' => ['first', [TWO_DAYS[0], null], ['promise 21-8 2027-08-21 said right']],
    'the second, heard two ways again' => ['second', TWO_DAYS, ['promise 25-8 2027-08-25 said right']],
    'neither, heard two ways again' => ['neither', TWO_DAYS, []],
    'neither, and both hear the first' => ['neither', [TWO_DAYS[0], null], []],
    'neither, and both hear the second' => ['neither', [TWO_DAYS[1], null], []],
    'neither, the two the other way round' => ['neither', [TWO_DAYS[1], TWO_DAYS[0]], []],
]);

it('settles no older promise while it is in doubt, nor when neither was right', function () {
    $w = readJobCall(readJobFile(), [['Me', 'I will send the photos by 10 August.'], ['Client', 'Good.']], ['started_at' => now()->subDay(), 'ended_at' => now()->subDay()->addMinutes(10)]);
    readJobRun();
    $open = fn (): array => array_column(array_filter(array_merge(...array_column(People::one($w['client']->refresh())['topics'], 'open')), fn (array $point): bool => $point['what'] === 'promise'), 'due');
    expect($open())->toBe(['2027-08-10']);
    twoWaysCall($w);
    expect(readJobDoor($w)->dismissedPromises())->toBe([])->and(twoWaysKnown($w))->toBe(['promise 10-8 2027-08-10 said']);

    readJobDoor($w)->heardRight(readJobDoor($w)->heardTwoWays()[0]['id'], 'neither');

    expect(readJobDoor($w)->dismissedPromises())->toBe([])->and(twoWaysKnown($w))->toBe(['promise 10-8 2027-08-10 said'])->and($open())->toBe(['2027-08-10']);
});

it('goes with its call: into Trash, back from it, and for good', function () {
    $w = twoWaysCall(readJobFile());
    $w['session']->delete();
    expect(twoWaysAsked($w))->toBe([]);
    $w['session']->restore();
    expect(twoWaysAsked($w))->toBe([TWO_DAYS]);

    $w['session']->forceDelete();
    expect(twoWaysAsked($w))->toBe([])->and(ClientFact::query()->withoutGlobalScopes()->where('client_id', $w['client']->id)->count())->toBe(0);
});

it('belongs to the one who has the file, and to nobody else', function () {
    $w = twoWaysCall(readJobFile());
    $id = readJobDoor($w)->heardTwoWays()[0]['id'];
    $other = User::factory()->create();

    expect(ProjectFacts::ofFact($id, (int) $other->current_workspace_id, (int) $other->id))->toBeNull()
        ->and(ProjectFacts::ofFact($id, (int) $w['client']->workspace_id, (int) $other->id))->toBeNull();
    // Another file of the same person does not know it either.
    $second = readJobFile();
    expect(twoWaysAsked($second))->toBe([])->and(fn () => readJobDoor($second)->heardRight($id, 'first'))->toThrow(LogicException::class);
});

it('is in the export of the person as what it is', function () {
    $w = twoWaysCall(readJobFile());
    $facts = KnownForExport::of($w['client'])['files']['facts.json']['facts'];

    expect($facts)->toHaveCount(1)->and($facts[0])->proof->toBe('doubt')->checked->toBeFalse()->quote->toBe(TWO_DAYS[0])->and($facts[0]['other_reading']['quote'])->toBe(TWO_DAYS[1]);
});

it('adds nothing where the second engine heard the same, or was not asked', function (?string $second) {
    $w = twoWaysSays(readJobCall(readJobFile(), [['Me', TWO_DAYS[0]], ['Client', 'Good.']]), $second);
    readJobRun();

    expect(twoWaysAsked($w))->toBe([])->and(twoWaysKnown($w))->toBe(['promise 21-8 2027-08-21 said'])->and(People::one($w['client']))->not->toHaveKey('two_ways');
})->with(['not asked' => [null], 'the same day in other words' => ['I will send photos by August 21.']]);
