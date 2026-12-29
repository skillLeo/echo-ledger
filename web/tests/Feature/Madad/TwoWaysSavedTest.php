<?php

declare(strict_types=1);

use App\Enums\TranscriptKind;
use App\Models\ClientFact;
use App\Models\ClientFactSource;
use App\Models\User;
use App\Services\CredentialVault;
use App\Services\InterfaceFlags;
use App\Services\Madad\Facts\Claim;
use App\Services\Madad\Facts\Line;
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
| is known nowhere: not before the next call, not in it, not after it, not on the page of an agreement. Nobody answers it there: when
| the person puts the words of the call right, it is a fact like any other. All people, days and prices are invented.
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

/** Says of every promise what it is about, as the real one does: the photos. And it reads a price in digits too. */
final class TwoWaysModel implements FactModel
{
    public function __construct(private readonly ReadCallJobModel $model) {}

    public function read(string $source, array $lines, array $topics, Closure $pay): Claims
    {
        $said = $this->model->read($source, $lines, $topics, $pay);
        $about = static fn (Claim $claim): Claim => $claim->kind !== 'promise' || preg_match('/photos|الصور|تصویریں/u', $claim->quote) !== 1 ? $claim : new Claim($claim->ref, $claim->quote, 'promise', 'said', topic: 'Photos', topicWords: ['photos', 'الصور', 'تصویریں']);

        $digits = array_values(array_filter(array_map(static fn (Line $line): ?Claim => preg_match('/the website is [\d,]+ riyals/i', $line->text, $words) === 1 ? new Claim($line->ref, $words[0], 'price', 'offered', topic: 'Website') : null, $lines)));

        return new Claims([...array_map($about, $said->claims), ...$digits], array_filter([...($digits === [] ? [] : ['Website' => NamedTopic::fresh('price', ['en' => 'Website'], [], $lines)]), ...$said->topics, 'Photos' => NamedTopic::fresh('promise', ['en' => 'photos', 'ar' => 'الصور', 'ur' => 'تصویریں'], [], $lines)]));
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

it('shows a word that the first engine was not sure of too, whatever is read once more', function (string $lang, array $readings, array $marks, Closure $later) {
    $w = twoWaysSays(readJobCall(readJobFile(), [['Me', $readings[0]], ['Client', 'Hm.'], ['Client', 'Good.']]), $readings[1]);
    $segments = $w['transcript']->refresh()->segments;
    $segments[0] = [...$segments[0], ...$marks, 'language' => $lang];
    $w['transcript']->update(['segments' => $segments, 'meta' => ['double_check' => ['provider' => 'groq', 'checked' => 1, 'disagreements' => 1]]]);
    readJobRun();
    $is = static fn (): array => [twoWaysKnown($w), twoWaysAsked($w), twoWaysBeside($w)];
    expect($is())->toBe([[], [$readings], []]);

    foreach ([1, 2] as $n) {
        $later($w, $n);
        readJobRun();
        expect($is())->toBe([[], [$readings], []]);
    }
})->with([
    'en' => ['en', TWO_PRICES, ['words' => [['text' => 'five', 'start_ms' => 0, 'end_ms' => 300, 'confidence' => 0.1]]]],
    'en, the whole line' => ['en', TWO_PRICES, ['uncertain' => true]],
    'ar' => ['ar', ['سأرسل لك الصور يوم 21 أغسطس.', 'سأرسل لك الصور يوم 25 أغسطس.'], ['words' => [['text' => '21', 'start_ms' => 0, 'end_ms' => 300, 'confidence' => 0.1]]]],
    'ur' => ['ur', ['میں 21 اگست تک تصویریں بھیج دوں گا۔', 'میں 25 اگست تک تصویریں بھیج دوں گا۔'], ['words' => [['text' => '21', 'start_ms' => 0, 'end_ms' => 300, 'confidence' => 0.1]]]],
])->with([
    'another line is corrected' => [fn (array $w, int $n) => app(TranscriptEditor::class)->edit($w['transcript']->refresh(), [2 => "Very good, number {$n}."])],
    'the call is read once more' => [function (array $w, int $n): void {
        readJobSource($w)->update(['state' => 'waiting', 'reason' => 'asked', 'text_hash' => null, 'tries' => 0, 'parts' => 0, 'read_at' => null]);
        readJobNext($w);
    }],
]);

it('has no answer do anything to it', function (array $readings) {
    $w = twoWaysCall(readJobFile(), $readings, 'Me', [['Client', 'Okay, agreed.']]);
    $door = readJobDoor($w);
    $row = $door->heardTwoWays()[0];
    $was = ClientFact::query()->withoutGlobalScopes()->findOrFail($row['id'])->getRawOriginal();

    expect($door->confirm($row['id']))->toBeFalse()->and($door->notImportant($row['id']))->toBeFalse()->and($door->fix($row['id'], 'by 23 August', ['kind' => 'date', 'value' => '23-8']))->toBeNull()
        ->and($door->choose((string) $row['topic_id'], $row['id']))->toBeNull()->and($door->fact($row['id']))->toBeNull();
    expect(ClientFact::query()->withoutGlobalScopes()->findOrFail($row['id'])->getRawOriginal())->toBe($was)->and(twoWaysAsked($w))->toBe([$readings])->and($door->waiting())->toBe([])->and($door->deal())->toBe([]);
})->with(['a day' => [TWO_DAYS], 'a price with a yes' => [TWO_PRICES]]);

it('has the yes in the call wait for the person as soon as the price is put right', function (string $price, int $value) {
    $w = twoWaysCall(readJobFile(), TWO_PRICES, 'Me', [['Client', 'Okay, agreed.']]);
    $door = readJobDoor($w);
    expect($door->waiting())->toBe([])->and($door->deal())->toBe([])->and($door->heardTwoWays()[0]['proof'])->toHaveCount(2);

    app(TranscriptEditor::class)->edit($w['transcript']->refresh(), [0 => "The website is {$price} thousand riyals."]);
    readJobRun();

    expect(twoWaysAsked($w))->toBe([])->and($door->waiting())->toHaveCount(1)->and($door->waiting()[0]['value']['value'])->toBe($value)->and($door->deal())->toBe([]);
    expect($door->confirm($door->waiting()[0]['id']))->toBeTrue()->and(array_first($door->deal()))->status->toBe('agreed')->closed_by->toBe('user')->and(array_first($door->deal())['value']['value'])->toBe($value);
})->with(['the other reading' => ['nine', 9000], 'neither of the two' => ['seven', 7000]]);

it('never touches a deal, and asks which of two prices is right when the words are put right', function () {
    $w = twoWaysDeal(readJobFile());
    $door = readJobDoor($w);
    expect(array_first($door->deal())['value']['value'])->toBe(4000);

    $w = twoWaysCall($w, TWO_PRICES, 'Me', [['Client', 'I must think about it.']]);
    expect(array_first($door->deal())['value']['value'])->toBe(4000)->and($door->doubts())->toBe([])->and($door->heardTwoWays())->toHaveCount(1);

    app(TranscriptEditor::class)->edit($w['transcript']->refresh(), [0 => TWO_PRICES[1]]);
    readJobRun();
    expect(array_first($door->deal())['value']['value'])->toBe(4000)->and(twoWaysBeside($w))->toBe([9000])->and(Known::of($w['client'])->topics)->not->toBe([])->and($door->heardTwoWays())->toBe([]);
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

it('shows the yes that belongs to only one of the readings, and makes no deal of it', function (string $yes) {
    $w = twoWaysCall(readJobFile(), TWO_PRICES, 'Me', [['Client', $yes]]);
    $door = readJobDoor($w);
    [$row] = $door->heardTwoWays();

    expect($row['proof'])->toHaveCount(2)->and($row['proof'][1]['quote'])->toContain('agreed')->and($door->waiting())->toBe([])->and($door->deal())->toBe([])->and($door->facts())->toBe([]);
})->with(['a yes to the second' => ['Okay, agreed, nine thousand.'], 'a yes to the first' => ['Okay, agreed, five thousand.']]);

it('shows two things of one line apart', function () {
    $w = twoWaysCall(readJobFile(), ['The website is five thousand riyals. The app is five thousand riyals.', 'The website is nine thousand riyals. The app is nine thousand riyals.'], 'Me', [['Client', 'I must think about it.']]);
    $door = readJobDoor($w);
    $slugs = array_column($door->topics(), 'slug', 'id');
    expect(array_map(fn (array $fact): string => $slugs[$fact['topic_id']], $door->heardTwoWays()))->toEqualCanonicalizing(['website-price', 'app-price']);

    // The person puts the price of the app right: the one of the website is still not clear only where they left it so.
    app(TranscriptEditor::class)->edit($w['transcript']->refresh(), [0 => 'The website is five thousand riyals. The app is nine thousand riyals.']);
    readJobRun();
    expect($door->heardTwoWays())->toBe([])->and(readJobFacts($w))->toEqualCanonicalizing(['website-price 5000 offered', 'app-price 9000 offered']);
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

it('changes nothing about the sure prices of the call, whatever comes once more', function (array $said, string $yes, string $how) {
    $talk = array_map(static fn (int $n): array => [$n % 2 === 1 ? 'Me' : 'Client', "We looked at the garden, part {$n}."], range(1, 4));
    $all = static fn (array $w): array => [array_map(static fn (array $fact): array => [$fact['value']['value'], $fact['topic_id'] !== null, $fact['status']], readJobDoor($w)->facts()), twoWaysBeside($w), array_map(static fn (array $fact): mixed => $fact['value']['value'], readJobDoor($w)->waiting())];
    $seen = [];
    foreach ([TWO_PRICES, ['We looked at the house.', null]] as $n => $doubt) {
        $doubt = ['Me', ...array_filter($doubt)];
        $lines = twoWaysTalk([...array_map(static fn (?string $line): array => $line === null ? $doubt : ['Me', $line], $said), ['Client', $yes], ...$talk, ['Client', 'Good.']]);
        $w = readJobCall(readJobFile(), [['Me', 'x']]);
        $w['transcript']->update(['segments' => $lines]);
        readJobRun();
        $seen[$n] = [$all($w)];
        expect(twoWaysAsked($w))->toBe($n === 0 ? [TWO_PRICES] : []);
        foreach ([1, 2] as $_) {
            $this->travel(5)->minutes();
            twoWaysOnce($how)($w, $lines);
            $seen[$n][] = $all($w);
            expect(twoWaysAsked($w))->toBe($n === 0 ? [TWO_PRICES] : []);
        }
    }

    // As in a call in which nothing was heard differently.
    expect($seen[0])->toBe($seen[1])->and($seen[0][0][0])->not->toBe([]);
})->with([
    'a sure price after it' => [[null, 'The website is six thousand riyals.']],
    'the same price for sure before it' => [[TWO_PRICES[0], null]],
    'one before and one after' => [['The website is six thousand riyals.', null, 'The website is seven thousand riyals.']],
])->with(['nobody said yes' => ['I must think about it.'], 'with a yes' => ['Okay, agreed.']])->with(['edit', 'again', 'new']);

it('keeps every answer about what was heard for sure when the same line is in doubt later', function (array $readings, string $answer, string $how) {
    $said = [['Client', 'I must think about it.'], ['Client', 'Good.']];
    $lines = twoWaysTalk([['Me', $readings[0]], ...$said]);
    $w = readJobCall(readJobFile(), [['Me', 'x']]);
    $w['transcript']->update(['segments' => $lines]);
    readJobRun();
    $door = readJobDoor($w);
    [$fact] = $door->facts();
    $isPrice = $fact['kind'] === 'price';
    match ($answer) {
        'right' => $door->confirm($fact['id']),
        'fixed' => $door->fix($fact['id'], $isPrice ? 'seven thousand riyals' : 'by 27 August', $isPrice ? ['kind' => 'amount', 'value' => 7000, 'unit' => 'riyal'] : ['kind' => 'date', 'value' => '27-8']),
        'not important' => $door->notImportant($fact['id']),
    };
    $known = twoWaysKnown($w);

    foreach ([1, 2] as $_) {
        $this->travel(5)->minutes();
        $how === 'new' ?: twoWaysSays($w, $readings[1]);
        twoWaysOnce($how)($w, twoWaysTalk([['Me', ...$readings], ...$said]));
        // What they said stands, or waits with its line: never as an answer about the readings, and never as another one.
        expect(array_diff(twoWaysKnown($w), $known))->toBe([])->and(twoWaysBeside($w))->toBe([])
            ->and(ClientFact::query()->withoutGlobalScopes()->where('proof_state', 'doubt')->whereNotNull('confirmed_at')->exists())->toBeFalse();
    }
    if ($how !== 'new') {
        // Both engines hear the same by now: all is as the person left it.
        twoWaysSays($w, null);
        twoWaysOnce($how)($w, $lines);
        expect(twoWaysKnown($w))->toBe($known)->and(twoWaysAsked($w))->toBe([]);
    }
})->with(['a day' => [TWO_DAYS], 'a price' => [TWO_PRICES]])->with(['right', 'fixed', 'not important'])->with(['edit', 'again', 'new']);

it('takes no thing from a sure price when a later one is in doubt', function (array $mark, string $yes, string $how) {
    $lines = twoWaysTalk([['Me', 'The website is six thousand riyals.'], ['Client', $yes], ['Client', 'We looked at the garden.'], ['Me', ...TWO_PRICES], ['Client', 'Good.']]);
    $w = readJobCall(readJobFile(), [['Me', 'x']]);
    $lines[3] = [...$lines[3], ...$mark];
    $w['transcript']->update(['segments' => $lines]);
    readJobRun();
    $door = readJobDoor($w);
    $website = array_find($door->topics(), static fn (array $topic): bool => $topic['kind'] === 'price')['id'];
    $all = static fn (): array => [array_map(static fn (array $fact): array => [$fact['value']['value'], $fact['topic_id']], readJobDoor($w)->facts()), array_map(static fn (array $fact): array => [$fact['value']['value'], $fact['topic_id']], readJobDoor($w)->doubts()), twoWaysAsked($w), count(readJobDoor($w)->waiting())];
    $six = [6000, $website];
    $is = [[$six], [], [TWO_PRICES], $yes === 'Okay, agreed.' ? 1 : 0];
    expect($all())->toBe($is);
    foreach ([1, 2] as $_) {
        $this->travel(5)->minutes();
        twoWaysOnce($how)($w, $lines);
        expect($all())->toBe($is);
    }

    // The words are put right: both prices are there, one known and one beside it, and the person is asked. None is lost.
    app(TranscriptEditor::class)->edit($w['session']->refresh()->finalTranscript, [3 => TWO_PRICES[1]]);
    readJobRun();
    $after = $all();
    expect($after[2])->toBe([])->and([...$after[0], ...$after[1]])->toEqualCanonicalizing([$six, [9000, $website]])->and(TwoValues::ask(Known::of($w['client']->refresh()))['facts'] ?? [])->toHaveCount(2);
})->with([
    'a word was not sure' => [['words' => [['text' => 'five', 'start_ms' => 60000, 'end_ms' => 60300, 'confidence' => 0.1]]]], 'the line was not sure' => [['uncertain' => true]],
])->with(['nobody said yes' => ['I must think about it.'], 'with a yes' => ['Okay, agreed.']])->with(['edit', 'again', 'new']);

it('still asks about a sure price beside an old deal when a later one is in doubt', function () {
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
});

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

it('lets the words that the person puts right settle it', function (array $said, string $line, string $due) {
    $w = twoWaysCall(readJobFile(), $said);

    app(TranscriptEditor::class)->edit($w['transcript']->refresh(), [0 => $line]);
    readJobRun();

    // It is a fact like any other: with its words and its minute, and the person can say what they say about every fact.
    [$fact] = readJobDoor($w)->facts();
    expect(twoWaysAsked($w))->toBe([])->and(readJobDoor($w)->facts())->toHaveCount(1)->and($fact)->quote->toBe($line)->two_ways->toBeFalse()->in_doubt->toBeFalse()->verdict->toBeNull()->and($fact['value']['due'])->toBe($due)
        ->and($fact['proof'][0])->toMatchArray(['kind' => 'call', 'recording_id' => $w['session']->id, 'start_ms' => 0, 'said_by' => 'me', 'quote' => $line])
        ->and(readJobDoor($w)->confirm($fact['id']))->toBeTrue()->and($this->model->asked)->toBe(1);
})->with([
    'en, the first' => [TWO_DAYS, 'I will send all the photos by 21 August.', '2027-08-21'],
    'en, the second' => [TWO_DAYS, TWO_DAYS[1], '2027-08-25'],
    'en, another day' => [TWO_DAYS, 'I will send the photos by 27 August.', '2027-08-27'],
    'ar, the second' => [['سأرسل الصور يوم 21 أغسطس.', 'سأرسل الصور يوم 25 أغسطس.'], 'سأرسل الصور يوم 25 أغسطس.', '2027-08-25'],
    'ur, the second' => [['میں 21 اگست تک تصویریں بھیج دوں گا۔', 'میں 25 اگست تک تصویریں بھیج دوں گا۔'], 'میں 25 اگست تک تصویریں بھیج دوں گا۔', '2027-08-25'],
]);

it('lets them settle it in a new transcript of the call too, and in words with other numbers', function (string $line, ?string $second, array $known, array $asked) {
    $w = twoWaysCall(readJobFile(), TWO_PRICES, 'Me', [['Client', 'I must think about it.']]);
    twoWaysAnew($w, $line, $second, [['Client', 'I must think about it.']]);
    readJobRun();

    expect(twoWaysKnown($w))->toBe($known)->and(twoWaysAsked($w))->toBe($asked)->and(twoWaysBeside($w))->toBe([]);
})->with([
    'both hear the first' => [TWO_PRICES[0], null, ['price 5000 offered'], []],
    'both hear the second' => [TWO_PRICES[1], null, ['price 9000 offered'], []],
    'in digits' => ['The website is 5,000 riyals.', null, ['price 5000 offered'], []],
    'the two the other way round' => [TWO_PRICES[1], TWO_PRICES[0], [], [[TWO_PRICES[1], TWO_PRICES[0]]]],
    'no price in it any more' => ['We looked at the garden.', null, [], []],
]);

it('settles no older promise while it is in doubt', function () {
    $w = readJobCall(readJobFile(), [['Me', 'I will send the photos by 10 August.'], ['Client', 'Good.']], ['started_at' => now()->subDay(), 'ended_at' => now()->subDay()->addMinutes(10)]);
    readJobRun();
    $open = fn (): array => array_column(array_filter(array_merge(...array_column(People::one($w['client']->refresh())['topics'], 'open')), fn (array $point): bool => $point['what'] === 'promise'), 'due');
    expect($open())->toBe(['2027-08-10']);

    twoWaysCall($w);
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
    expect(twoWaysAsked($second))->toBe([])->and(readJobDoor($second)->fact($id))->toBeNull();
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
