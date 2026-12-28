<?php

declare(strict_types=1);

use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientAgreement;
use App\Models\ClientFact;
use App\Models\User;
use App\Services\Madad\AfterCall;
use App\Services\Madad\Facts\Claim;
use App\Services\Madad\Facts\Gates;
use App\Services\Madad\Facts\Lines;
use App\Services\Madad\Pack\BeforeCall;
use App\Services\Madad\Pack\CallPack;
use App\Services\Madad\Pack\Known;
use App\Services\Madad\Pack\SentencePoint;
use App\Services\Madad\People;
use App\Services\Madad\ProjectFacts;
use App\Services\Madad\TwoValues;
use Illuminate\Support\Facades\File;

require_once __DIR__.'/Support/pack_world.php';
require_once __DIR__.'/../../Unit/Madad/Facts/Support/gate_world.php';

/*
| What was read in a finished call or a paper is never sure before the person has looked at it, however right or wrong the reader was.
| One rule over every sentence we have: those of all reviews (tests/Unit/Madad/Facts/Support/talk_cases_more.json) and the ones below,
| which the reader still understands wrongly. Until somebody says "Right" none of their numbers is in what a live call gets, none is a
| deal, no sentence is made of one, and every page that shows one says that nobody has looked at it.
*/

/** Sentences that the reader took wrongly in the last review, with the price a model points at and what it is said to be for. */
const STILL_WRONG = [
    ['en', 'me: Every month upfront, the hosting is 4,200 riyals.', '4,200 riyals', 'hosting'],
    ['en', 'me: The hosting is 4,200 riyals. Every month updates.', '4,200 riyals', 'hosting'],
    ['ar', 'me: كل شهر مقدم، الاستضافة 4200 ريال.', '4200 ريال', 'الاستضافة'],
    ['ur', 'me: ہوسٹنگ 4200 ریال۔ ہر مہینے نہیں۔', '4200 ریال', 'ہوسٹنگ'],
    ['ur-Latn', 'me: hosting 4200 riyal. har mahine nahi.', '4200 riyal', 'hosting'],
    ['en', 'me: The kitchen is still 18,000 riyals, only delivery is 340 riyals more.', '340 riyals', 'delivery'],
    ['ar', 'me: المطبخ نفسه 18000 ريال، بس التوصيل هالسنة 340 ريال زيادة.', '340 ريال', 'التوصيل'],
    ['en', 'me: The paint is 150 riyals if you like the colour.', '150 riyals', 'paint'],
    ['en', 'me: The printer is 1,200 riyals.', '1,200 riyals', 'printer', "them: Okay, agreed. I can't wait."],
    ['en', 'me: The printer is 1,200 riyals.', '1,200 riyals', 'printer', 'them: Okay, agreed. Not the printer.'],
    ['ar', 'me: الطابعة 1200 ريال.', '1200 ريال', 'الطابعة', 'them: تمام، اتفقنا. ما أبيها.'],
    ['ur', 'me: پرنٹر 1200 ریال کا ہے۔', '1200 ریال', 'پرنٹر', 'them: ٹھیک ہے، منظور ہے۔ مجھے نہیں چاہیے۔'],
    ['ur-Latn', 'me: printer 1200 riyal ka hai.', '1200 riyal', 'printer', 'them: theek hai, manzoor hai. hamein nahi chahiye.'],
];

/** @return list<array{l: string, t: list<mixed>, c: list<list<mixed>>}> */
function notLookedAtRows(): array
{
    $talk = json_decode((string) file_get_contents(__DIR__.'/../../Unit/Madad/Facts/Support/talk_cases_more.json'), true, flags: JSON_THROW_ON_ERROR);
    $wrong = array_map(static fn (array $of): array => ['l' => $of[0], 't' => [$of[1], ...array_slice($of, 4)], 'c' => [['L1', $of[2], 'price', [$of[3]], ...(isset($of[4]) ? ['L2', substr($of[4], 6)] : [])]]], STILL_WRONG);

    return [...$wrong, ...array_values(array_filter($talk, static fn (array $row): bool => ($row['s'] ?? 'call') === 'call'))];
}

/**
 * Every row as a finished call of [$file] that was read: what the gates let through is saved as the reader saves it, each about a thing
 * of its own. An offer and the one that follows it are about the same thing.
 *
 * @param  list<array<string, mixed>>  $rows
 * @return list<string> the quotes that are in the file now
 */
function notLookedAtRead(Client $file, array $rows): array
{
    $door = ProjectFacts::of($file->id, (int) $file->workspace_id, (int) $file->user_id);
    $quotes = $things = [];
    foreach ($rows as $n => $row) {
        $claims = array_map(static fn (array $claim): Claim => new Claim($claim[0], $claim[1], $claim[2], 'offered', topic: $claim[6] ?? 'T1', topicWords: $claim[3] ?? [], yesRef: $claim[4] ?? null, yesQuote: $claim[5] ?? null), $row['c']);
        $call = packCall($file, now()->subDays(30)->addMinutes($n)->toDateTimeString());
        foreach (Gates::run('call', Lines::ofCall(gateSegments($row['t'], $row['l'] ?: null)), $claims, null)->facts as $found) {
            $slug = "thing-{$n}-{$found->topic}-{$found->kind}";
            $topic = ($things[$slug] ??= packTopic($file, $slug, $found->kind, ['en' => 'Thing']))->id;
            $id = $door->addRead([...$found->columns(), 'topic_id' => $topic, 'capture_session_id' => $call->id, 'transcript_id' => $call->finalTranscript->id, 'made_by' => 'after_call',
                'happened_at' => $call->started_at->copy()->addMilliseconds((int) $found->quote->line->startMs)], $found->changes);
            $quotes = $id === null ? $quotes : [...$quotes, $found->quote->text()];
        }
    }

    return $quotes;
}

/** @return list<string> what stands on a page with a proof and does not say that nobody has looked at it */
function notLookedAtUnmarked(mixed $page): array
{
    if (! is_array($page)) {
        return [];
    }
    $own = isset($page['id'], $page['proof']) && ($page['checked'] ?? null) !== false ? [(string) json_encode($page, JSON_UNESCAPED_UNICODE)] : [];

    return [...$own, ...array_merge(...array_values(array_map(notLookedAtUnmarked(...), $page)))];
}

it('uses nothing as sure that nobody has looked at, whatever the reader made of it', function (int $part) {
    $file = Client::factory()->create(['user_id' => User::factory()->create()->id]);
    $rows = array_values(array_filter(notLookedAtRows(), static fn (int $n): bool => $n % 24 === $part, ARRAY_FILTER_USE_KEY));
    $quotes = notLookedAtRead($file, $rows);
    expect(count($quotes))->toBeGreaterThan(20);

    // A live call, its first look, its answers and a sentence somebody tries: all of them get this pack and nothing else.
    $pack = json_decode((string) json_encode(CallPack::of($file->fresh())), true);
    $words = (string) json_encode($pack, JSON_UNESCAPED_UNICODE);
    expect($pack['promises'])->toBe([])->and($pack['money'])->toBe([])->and($pack['topics'])->not->toBe([])
        ->and(array_values(array_filter($quotes, static fn (string $quote): bool => str_contains($words, $quote))))->toBe([]);
    foreach ($pack['topics'] as $topic) {
        expect($topic)->not->toHaveKeys(['deal'])->not->toHaveKey('apart')->and(array_diff(array_keys($topic['last'] ?? []), ['status', 'by', 'at']))->toBe([]);
    }

    $known = Known::of($file->fresh());
    $page = BeforeCall::page($file, $known);
    expect($known->deals)->toBe([])->and(array_column($known->facts, 'checked'))->each->toBeFalse()
        ->and($page['last_agreed'])->toBeNull()->and($page['counts']['agreed'])->toBe(0)
        ->and(SentencePoint::ofPage($known, $page))->toBe([]) // No sentence to begin with.
        ->and($known->door->agreements())->toBe([])->and(ClientAgreement::acrossPeople()->count())->toBe(0); // And so no page of a client.

    // The person sees them, each with its words, and each says that nobody has looked at it.
    $calls = CaptureSession::query()->where('client_id', $file->id)->with('finalTranscript')->limit(5)->get()->map(static fn (CaptureSession $call): array => AfterCall::of($call, $file))->all();
    expect(notLookedAtUnmarked([$page, People::one($file), $calls]))->toBe([]);

    // "Right" on each of them: then they are used, so all of this did look in the right places.
    ClientFact::acrossPeople()->where('client_id', $file->id)->pluck('id')->each(static fn (string $id) => $known->door->confirm($id));
    $after = json_decode((string) json_encode(CallPack::of($file->fresh())), true)['topics'];
    expect(count(array_filter($after, static fn (array $topic): bool => isset($topic['deal']) || isset($topic['last']['value']))))->toBeGreaterThan(10);
})->with(range(0, 23));

it('lets no older word pass for the last one while nobody has looked at the newer one', function (array $newer, ?array $last, bool $isDeal) {
    ['file' => $file, 'calls' => $calls, 'topics' => $topics] = packStory();
    packSaid($calls['third'], $topics['website'], 1000, 'The website, four thousand.', ['value' => ['kind' => 'amount', 'value' => 4000, 'unit' => 'riyal'], ...$newer]);
    $website = array_column(CallPack::of($file->fresh())['topics'], null, 'id')['website'];

    expect($website['last'] ?? null)->toBe($last === null ? null : [...$last, 'at' => '2026-12-15T10:00:01+03:00'])->and(isset($website['deal']))->toBe($isDeal);
})->with([
    'offered by us' => [['status' => 'offered', 'said_by' => 'me'], ['status' => 'offered', 'by' => 'me'], true],
    'a yes' => [['status' => 'accepted', 'answer' => ['said_by' => 'me', 'quote' => 'Yes.', 'start_ms' => 5000]], ['status' => 'accepted', 'by' => 'them'], false],
    'called off' => [['kind' => 'scope', 'status' => 'said', 'value' => ['kind' => 'scope', 'value' => 'cancelled']], ['status' => 'cancelled', 'by' => 'them'], true],
    'not important to the person' => [['status' => 'said', 'verdict' => 'not_important'], null, true],
]);

it('speaks of a promise only with what somebody has looked at', function (Closure $story, array $promises) {
    ['file' => $file, 'calls' => $calls, 'topics' => $topics, 'facts' => $facts] = packStory();
    $story($facts, fn (string $due): ClientFact => packSaid(packCall($file, '2026-12-20 10:00:00'), $topics['logo'], 5000, 'The logo again.', ['value' => ['kind' => 'day', 'value' => 'next week', 'due' => $due]]));

    expect(array_map(static fn (array $promise): array => [$promise['due'] ?? null, array_column($promise['proof'], 'quote')], CallPack::of($file->fresh())['promises']))->toBe($promises);
})->with([
    'nobody looked' => [fn (array $facts, Closure $again) => null, []],
    'one was looked at' => [fn (array $facts, Closure $again) => $facts['logo']->update(['verdict' => 'right', 'confirmed_at' => now()]), [['2026-12-27', ['The logo, next week.']]]],
    'said once more, for the same day' => [function (array $facts, Closure $again): void {
        $facts['logo']->update(['verdict' => 'right', 'confirmed_at' => now()]);
        $again('2026-12-27');
    }, [['2026-12-27', ['The logo, next week.']]]],
    'said once more, for another day' => [function (array $facts, Closure $again): void {
        $facts['logo']->update(['verdict' => 'right', 'confirmed_at' => now()]);
        $again('2027-01-03');
    }, []],
]);

it('asks who made it, and takes only the hand of the person for a look', function (array $made, bool $isUsed) {
    ['file' => $file, 'calls' => $calls, 'topics' => $topics] = packStory();
    packSaid($calls['third'], $topics['discount'], 9000, 'Seven hundred and seventy off.', ['status' => 'offered', 'value' => ['kind' => 'amount', 'value' => 770, 'unit' => 'riyal'], ...$made]);
    // An id is made of random letters and numbers, so "770" can stand in one by chance. Everything else is looked at.
    $pack = (string) preg_replace('/"01[0-9a-z]{24}"/', '"id"', (string) json_encode(CallPack::of($file->fresh())));

    // As a number of its own: the id of a row holds any three digits by chance.
    expect([preg_match('/(?<![0-9A-Za-z])770(?![0-9A-Za-z])/', $pack) === 1, str_contains($pack, 'seventy')])->toBe([$isUsed, $isUsed]);
})->with([
    'read in a finished call' => [['made_by' => 'after_call'], false],
    'read in an old call' => [['made_by' => 'import'], false],
    'heard while they talked' => [['made_by' => 'live'], false],
    'the person wrote it' => [['made_by' => 'user'], true],
    'the person said Right' => [['verdict' => 'right', 'confirmed_at' => '2026-12-20 10:00'], true],
    'not important to them' => [['verdict' => 'not_important'], false],
]);

it('uses what the person says to it, in whatever order the taps come', function (Closure $taps, ?int $value) {
    ['file' => $file, 'calls' => $calls, 'topics' => $topics] = packStory();
    $id = packSaid($calls['third'], $topics['discount'], 9000, 'Seven hundred and seventy off.', ['status' => 'offered', 'value' => ['kind' => 'amount', 'value' => 770, 'unit' => 'riyal']])->id;
    $door = ProjectFacts::of($file->id, (int) $file->workspace_id, (int) $file->user_id);
    $taps($door, $id, fn (): ?string => $door->fix($id, '660 riyals', ['kind' => 'amount', 'value' => 660, 'unit' => 'riyal'], 'en'));
    $pack = CallPack::of($file->fresh());

    expect(array_column($pack['topics'], null, 'id')['discount']['last']['value']['value'] ?? null)->toBe($value)
        // As a number of its own: the id of a row holds any three digits by chance.
        ->and(preg_match('/(?<![0-9A-Za-z])770(?![0-9A-Za-z])/', (string) json_encode($pack)))->toBe($value === 770 ? 1 : 0);
})->with([
    'nothing yet' => [fn (ProjectFacts $door, string $id, Closure $fix) => null, null],
    'Right, two times' => [fn (ProjectFacts $door, string $id, Closure $fix) => [$door->confirm($id), $door->confirm($id)], 770],
    'Fix' => [fn (ProjectFacts $door, string $id, Closure $fix) => $fix(), 660],
    'Fix, and a late Right to the old one' => [fn (ProjectFacts $door, string $id, Closure $fix) => [$fix(), $door->confirm($id)], 660],
    'Right, then Fix' => [fn (ProjectFacts $door, string $id, Closure $fix) => [$door->confirm($id), $fix()], 660],
    'Not important' => [fn (ProjectFacts $door, string $id, Closure $fix) => $door->notImportant($id), null],
    'Right, then Not important' => [fn (ProjectFacts $door, string $id, Closure $fix) => [$door->confirm($id), $door->notImportant($id)], null],
    'Not important, then Right' => [fn (ProjectFacts $door, string $id, Closure $fix) => [$door->notImportant($id), $door->confirm($id)], 770],
]);

/** What a reading of [$call] finds, through the door that the readers use. */
function notLookedAtFound(array $story, CaptureSession $call, string $topic, array $fact): ?string
{
    ['file' => $file, 'topics' => $topics] = $story;

    return ProjectFacts::of($file->id, (int) $file->workspace_id, (int) $file->user_id)->addRead(['topic_id' => $topics[$topic]->id, 'kind' => $topics[$topic]->kind, 'status' => 'said', 'said_by' => 'them', 'speaker' => 'Client',
        'source_type' => 'call', 'capture_session_id' => $call->id, 'transcript_id' => $call->finalTranscript->id, 'segment_index' => 0, 'start_ms' => 1000, 'end_ms' => 4000, 'quote' => 'Words of that line.', 'language' => 'en',
        'happened_at' => $call->started_at->copy()->addSecond(), 'made_by' => 'after_call', ...$fact]);
}

it('hears of another price that waits, and takes the older one for the last word no more', function (?string $agreed, string $by, array $last) {
    $story = packStory();
    ['file' => $file, 'facts' => $facts] = $story;
    $topic = $agreed ?? 'app';
    if ($agreed === null) {
        $first = notLookedAtFound($story, packCall($file, '2026-12-08 12:00:00'), 'app', ['status' => 'offered', 'said_by' => 'me', 'speaker' => 'Me', 'quote' => 'The app is 1,200 riyals.', 'value' => ['kind' => 'amount', 'value' => 1200, 'unit' => 'riyal']]);
        $this->travelTo(packTime('2026-12-08 13:00'));
        Known::of($file)->door->confirm((string) $first);
        $this->travelTo(packTime('2026-12-25 11:00'));
        expect(array_column(CallPack::of($file->fresh())['topics'], null, 'id')['mobile-app']['last']['value']['value'])->toBe(1200);
    }
    $id = notLookedAtFound($story, packCall($file, '2026-12-16 10:00:00'), $topic, ['status' => 'offered', 'said_by' => $by, 'quote' => 'It is 900 riyals.', 'value' => ['kind' => 'amount', 'value' => 900, 'unit' => 'riyal']]);
    expect(ClientFact::acrossPeople()->findOrFail($id)->proof_state)->toBe('changed'); // It waits for the person.
    $pack = array_column(CallPack::of($file->fresh())['topics'], null, 'id')[$topic === 'app' ? 'mobile-app' : $topic];

    expect($pack['last'])->toBe([...$last, 'at' => '2026-12-16T10:00:01+03:00'])->and($pack['deal']['value']['value'] ?? null)->toBe($agreed === null ? null : 5000)
        ->and(array_filter(SentencePoint::ofPage($known = Known::of($file->fresh()), BeforeCall::page($file, $known)), static fn (SentencePoint $point): bool => $point->what === 'offer' && $point->topic['slug'] === 'mobile-app'))->toBe([]);

    // "Right" to the older one, after all that: nobody is asked about the newer one any more, and nothing waits.
    expect(TwoValues::ask(Known::of($file->fresh())))->not->toBeNull();
    $known->door->confirm((string) ($first ?? $facts['website']->id));
    $pack = array_column(CallPack::of($file->fresh())['topics'], null, 'id')[$topic === 'app' ? 'mobile-app' : $topic];
    expect(TwoValues::ask(Known::of($file->fresh())))->toBeNull()->and($pack['deal']['value']['value'] ?? $pack['last']['value']['value'])->toBe($agreed === null ? 1200 : 5000)
        ->and(isset($pack['deal'], $pack['last']))->toBeFalse();
})->with([
    'after our own offer' => [null, 'me', ['status' => 'offered', 'by' => 'me']],
    'theirs after our own offer' => [null, 'them', ['status' => 'offered', 'by' => 'them']],
    'after a deal' => ['website', 'me', ['status' => 'offered', 'by' => 'me']],
]);

it('lets a call-off that nobody has looked at settle nothing', function (bool $hasYes, string $by) {
    $story = packStory();
    ['file' => $file, 'facts' => $facts] = $story;
    $door = Known::of($file)->door;
    ClientFact::acrossPeople()->where('topic_id', $facts['logo']->topic_id)->pluck('id')->each(static fn (string $id) => $door->confirm($id));
    $open = static fn (): array => array_values(array_filter(array_map(static fn (array $point): ?string => $point['what'] === 'promise' ? $point['id'] : null, BeforeCall::page($file, Known::of($file->fresh()))['open'])));
    $spoken = static fn (): array => [count(CallPack::of($file->fresh())['promises']), count(array_filter(SentencePoint::ofPage($known = Known::of($file->fresh()), BeforeCall::page($file, $known)), static fn (SentencePoint $point): bool => $point->what === 'promise'))];
    expect($open())->toBe([$facts['logo']->id])->and($spoken())->toBe([1, 1]);

    $id = (string) notLookedAtFound($story, packCall($file, '2026-12-16 10:00:00'), 'logo', ['kind' => 'scope', 'said_by' => $by, 'quote' => 'We cancel it.', 'value' => ['kind' => 'scope', 'value' => 'cancelled'],
        ...($hasYes ? ['status' => 'accepted', 'answer' => ['said_by' => $by === 'me' ? 'them' : 'me', 'quote' => 'Yes, agreed.', 'start_ms' => 5000]] : [])]);
    // The person is still shown the promise. In a call nobody speaks of it: there is something newer about it.
    expect($open())->toBe([$facts['logo']->id])->and($door->counts()['open'])->toBeGreaterThanOrEqual(2)->and($spoken())->toBe([0, 0]);

    // "Right": now it is called off. "Not important": it never was.
    $door->notImportant($id);
    expect($open())->toBe([$facts['logo']->id])->and($spoken())->toBe([1, 1]);
    $door->confirm($id);
    expect($open())->toBe([])->and($spoken())->toBe([0, 0]);
})->with([
    'said' => false, 'with a yes' => true,
])->with(['them', 'me']);

it('keeps the day that somebody has looked at beside a new one that nobody has', function (?string $due, array $open, array $spoken) {
    $story = packStory();
    ['file' => $file, 'facts' => $facts] = $story;
    $door = Known::of($file)->door;
    ClientFact::acrossPeople()->where('topic_id', $facts['logo']->topic_id)->pluck('id')->each(static fn (string $id) => $door->confirm($id));
    $id = (string) notLookedAtFound($story, packCall($file, '2026-12-20 10:00:00'), 'logo', ['quote' => 'The logo, I need more time.', 'value' => ['kind' => 'day', 'value' => 'later', ...($due === null ? [] : ['due' => $due])]]);
    $this->travelTo(packTime('2026-12-29 11:00'));
    $shown = static fn (): array => array_values(array_map(static fn (array $point): array => [$point['due'] ?? null, $point['late'], $point['checked'] ?? true, $point['times']],
        array_filter(BeforeCall::page($file, Known::of($file->fresh()))['open'], static fn (array $point): bool => $point['what'] === 'promise')));
    $said = static fn (): array => array_map(static fn (array $promise): array => [$promise['due'] ?? null, $promise['times']], CallPack::of($file->fresh())['promises']);
    expect($shown())->toBe($open)->and($said())->toBe($spoken);

    // "Right" to the new one: it is one promise again, with the new day.
    $door->confirm($id);
    expect($shown())->toBe([[$due, $due !== null && $due < '2026-12-29', true, 3]])->and($said())->toBe([[$due, 3]]);
})->with([
    'another day' => ['2027-01-10', [['2026-12-27', true, true, 2], ['2027-01-10', false, false, 1]], []],
    'no day' => [null, [['2026-12-27', true, true, 2], [null, false, false, 1]], []],
    'the same day' => ['2026-12-27', [['2026-12-27', true, false, 3]], [['2026-12-27', 2]]],
]);

it('speaks of a promise that was made again after such words only when somebody has looked at the new one', function (bool $isSeen, array $times) {
    $story = packStory();
    ['file' => $file, 'facts' => $facts] = $story;
    $door = Known::of($file)->door;
    ClientFact::acrossPeople()->where('topic_id', $facts['logo']->topic_id)->pluck('id')->each(static fn (string $id) => $door->confirm($id));
    notLookedAtFound($story, packCall($file, '2026-12-16 10:00:00'), 'logo', ['kind' => 'scope', 'quote' => 'We cancel it.', 'value' => ['kind' => 'scope', 'value' => 'cancelled']]);
    $id = (string) notLookedAtFound($story, packCall($file, '2026-12-17 10:00:00'), 'logo', ['quote' => 'The logo, next week after all.', 'value' => ['kind' => 'day', 'value' => 'next week', 'due' => '2026-12-27']]);
    if ($isSeen) {
        $door->confirm($id);
    }

    expect(array_column(CallPack::of($file->fresh())['promises'], 'times'))->toBe($times)
        ->and(array_column(array_filter(BeforeCall::page($file, Known::of($file->fresh()))['open'], static fn (array $point): bool => $point['what'] === 'promise'), 'times'))->toBe([3]);
})->with(['nobody has' => [false, []], 'the person has' => [true, [1]]]);

it('keeps an offer that somebody has looked at on the list beside a newer word that nobody has', function (array $newer, array $open) {
    $story = packStory();
    ['file' => $file, 'facts' => $facts] = $story;
    Known::of($file)->door->confirm($facts['payment']->id);
    notLookedAtFound($story, packCall($file, '2026-12-16 10:00:00'), 'payment', ['value' => ['kind' => 'percent', 'value' => 30], ...$newer]);
    $page = BeforeCall::page($file, $known = Known::of($file->fresh()));

    expect(array_values(array_filter(array_map(static fn (array $point): ?array => $point['what'] === 'offer' ? [$point['value']['value'], $point['checked'] ?? true] : null, $page['open']))))->toBe($open)
        ->and(array_filter(SentencePoint::ofPage($known, $page), static fn (SentencePoint $point): bool => $point->what === 'offer'))->toBe([])
        ->and(array_column(CallPack::of($file->fresh())['topics'], null, 'id')['first-payment']['last'])->not->toHaveKey('value')
        // The page after another call has the same list.
        ->and(array_values(array_filter(array_map(static fn (array $point): ?array => $point['what'] === 'offer' ? [$point['value']['value'], $point['checked'] ?? true] : null, AfterCall::of($story['calls']['first']->load('finalTranscript'), $file)['open']))))->toBe($open);
})->with([
    'said' => [[], [[50, true]]],
    'offered' => [['status' => 'offered'], [[30, false], [50, true]]],
    'the same once more' => [['status' => 'offered', 'value' => ['kind' => 'percent', 'value' => 50]], [[50, false]]],
    'the same, only said' => [['value' => ['kind' => 'percent', 'value' => 50]], [[50, true]]],
]);

it('gives no deal to a yes in another call while the call of the deal is in the bin', function () {
    $story = packStory();
    ['file' => $file, 'calls' => $calls, 'topics' => $topics, 'facts' => $facts] = $story;
    $later = packCall($file, '2026-12-16 10:00:00');
    $this->travel(1)->minutes();
    Known::of($file)->door->confirm($facts['website']->id);
    $calls['first']->delete();
    $id = (string) notLookedAtFound($story, $later, 'website', ['status' => 'accepted', 'quote' => 'Then five thousand.', 'value' => $facts['website']->value, 'answer' => ['said_by' => 'me', 'quote' => 'Yes.', 'start_ms' => 5000]]);
    $yes = ClientFact::acrossPeople()->findOrFail($id);

    expect($yes->only(['status', 'closed_by', 'verdict']))->toBe(['status' => 'accepted', 'closed_by' => null, 'verdict' => null])->and($yes->isChecked())->toBeFalse()
        ->and(Known::of($file->fresh())->deals)->toBe([])->and((string) json_encode(CallPack::of($file->fresh())))->not->toContain('Then five thousand');
});

it('lets no reading close a deal', function (array $deal) {
    ['file' => $file, 'calls' => $calls, 'topics' => $topics] = packStory();
    $row = ['topic_id' => $topics['app']->id, 'kind' => 'price', 'said_by' => 'them', 'source_type' => 'call', 'capture_session_id' => $calls['third']->id, 'transcript_id' => $calls['third']->finalTranscript->id,
        'quote' => 'Two thousand for the app.', 'answer' => ['said_by' => 'me', 'quote' => 'Yes.'], 'made_by' => 'after_call', 'happened_at' => now(), ...$deal];

    expect(fn () => ProjectFacts::of($file->id, (int) $file->workspace_id, (int) $file->user_id)->addRead($row))->toThrow(LogicException::class, 'closes no deal');
})->with(['agreed' => [['status' => 'agreed', 'closed_by' => 'user']], 'read back' => [['status' => 'agreed', 'closed_by' => 'read_back']], 'cancelled' => [['status' => 'cancelled', 'closed_by' => 'user']]]);

it('gives facts to nobody but the parts that are looked at here', function () {
    $uses = collect(File::allFiles(app_path()))->filter(static fn (SplFileInfo $file): bool => preg_match('/\bKnown::of\(|\bdoor(?:\(\))?->(?:facts|doubts|heardIn|waiting|deal)\(/', (string) file_get_contents($file->getPathname())) === 1)
        ->map(static fn (SplFileInfo $file): string => str_replace(app_path().'/', '', $file->getPathname()))->sort()->values()->all();

    // A new one? It leaves out what nobody has looked at, or says beside it that it is not checked. Then it gets its line here.
    expect($uses)->toBe([
        'Services/Madad/AfterCall.php', // Says it, and takes the answer.
        'Services/Madad/Agreed/AgreedDays.php', // Only the days of pages both sides said yes to; a "done" nobody looked at silences none (AgreedDaysTest).
        'Services/Madad/Agreed/OnlyThisChange.php', // Leaves it out: no page from words nobody looked at (OnlyThisChangeTest).
        'Services/Madad/Checking/CheckPage.php', // Says it beside the words of the older call (CheckPageTest).
        'Services/Madad/Checking/HeardSoFar.php', // Says it: while a page is made, and in the notes to copy (PagesAMonthTest).
        'Services/Madad/Pack/BeforeCall.php', // Says it.
        'Services/Madad/Pack/CallPack.php', // Leaves it out.
        'Services/Madad/Pack/Known.php', // Hands it on with its mark.
        'Services/Madad/Pack/LikelyNames.php', // Names for the ears, no value.
        'Services/Madad/Pack/Sentences.php', // Leaves it out (SentencePoint).
        'Services/Madad/People.php', // Says it.
        'Services/Madad/Rules.php', // Leaves it out.
        'Services/Madad/Shown/PeopleView.php', // The tab Agreed: says "not looked at yet", without the value (AgreedTabTest).
    ]);
});
