<?php

declare(strict_types=1);

use App\Enums\SourceApp;
use App\Enums\WorkspaceRole;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientFact;
use App\Models\User;
use App\Services\Madad\Facts\Claim;
use App\Services\Madad\Facts\Found;
use App\Services\Madad\Facts\Gates;
use App\Services\Madad\Facts\Lines;
use App\Services\Madad\ProjectFacts;
use App\Services\Madad\Reading\Claims;
use App\Services\Madad\Reading\NamedTopic;
use App\Services\Madad\Reading\Saver;
use App\Services\Workspaces\Workspaces;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/after_world.php';

/*
| The whole way of what Madad learns (MM-04): a call is over, it is read, the page after it shows what was heard, the person
| answers with one tap, and the next call knows it: the relay in its pack, the person on the page before it. Every part has
| tests of its own; these are about the joints between them. The model that reads is a list here, and all that is said is
| invented.
*/

uses(ApiClient::class);

beforeEach(function (): void {
    assistRelaySetUp();
    packDoor();
    test()->travelTo(packTime('2026-12-25 11:00'));
});

/** @return array{user: User, file: Client, now: CaptureSession} one person, one client of theirs nothing is known about, and a call that runs now */
function wayWorld(): array
{
    $user = User::factory()->create(['timezone' => 'Asia/Riyadh']);
    $file = Client::factory()->create(['user_id' => $user->id, 'name' => 'James · Harbor Foods', 'kind' => 'client']);

    return ['user' => $user, 'file' => $file, 'now' => CaptureSession::factory()->open()->create(['user_id' => $user->id, 'workspace_id' => $file->workspace_id])];
}

/**
 * A call that is over and written down, not read yet.
 *
 * @param  list<array{0: string, 1: string}>  $said  who and what, half a minute apart
 */
function wayCall(array $world, string $at, array $said, string $language = 'en'): CaptureSession
{
    $call = packCall($world['file'], $at, read: false, app: SourceApp::Zoom);
    $call->finalTranscript->update(['language' => $language, 'completed_at' => now(), 'segments' => array_map(fn (array $line, int $n): array => ['channel' => $line[0] === 'Me' ? 1 : 2, 'speaker' => $line[0],
        'start_ms' => $n * 30_000, 'end_ms' => $n * 30_000 + 4000, 'text' => $line[1]], $said, array_keys($said))]);

    return $call->refresh();
}

/**
 * The call is read: what a model says about it goes through the gates into the file, as the job does it.
 *
 * @param  list<Claim>  $claims
 * @param  array<string, array{0: string, 1: array<string, string>}>  $topics  key => kind and names
 */
function wayRead(array $world, CaptureSession $call, array $claims, array $topics): void
{
    ['file' => $file, 'user' => $user] = $world;
    $door = ProjectFacts::of($file->id, (int) $file->workspace_id, (int) $user->id);
    $words = $call->finalTranscript;
    $lines = Lines::ofCall($words->segments);
    $taken = $door->takeToRead(['source_type' => 'call', 'capture_session_id' => $call->id, 'transcript_id' => $words->id, 'happened_at' => $call->started_at],
        ['text_hash' => 'h-'.$call->id, 'reader' => 'kf-1', 'prompt' => 'p-1']) ?? throw new LogicException('Taken already.');
    $known = array_map(NamedTopic::known(...), array_column($door->topics(), null, 'id'));
    $fresh = array_filter(array_map(fn (array $topic): ?NamedTopic => NamedTopic::fresh($topic[0], $topic[1], [], $lines), $topics));
    $said = (new Claims($claims, [...$known, ...$fresh]))->where($lines);
    $saved = (new Saver)->save($door, $taken, $said, Gates::run('call', $lines, $said->claims, $call->started_at), fn (Found $found): array => [
        'capture_session_id' => $call->id, 'transcript_id' => $words->id, 'made_by' => 'after_call', 'happened_at' => $call->started_at->copy()->addMilliseconds((int) $found->quote->line->startMs)]);
    expect($saved)->toBe(count($claims));
}

/** @return array<string, mixed> what the person's own app gets */
function wayGet(array $world, string $path): array
{
    return test()->api(Fx::token(Fx::device($world['user'])))->getJson('/api/madad/'.$path)->assertOk()->json();
}

/** @return array<string, mixed> the page before a call */
function wayBefore(array $world): array
{
    return wayGet($world, "projects/{$world['file']->id}/before");
}

/** What the relay knows of [$slug] in the call that runs now: the deal's number, or null. */
function wayDeal(array $world, string $slug): int|float|null
{
    $topics = packAsk($world['now']->id, $world['file']->id)->assertOk()->json('topics');

    return array_column($topics, null, 'id')[$slug]['deal']['value']['value'] ?? null;
}

const WAY_CALL = [
    ['Me', 'The website is five thousand riyals.'],
    ['Client', 'Okay, agreed.'],
    ['Me', 'The mobile app is three thousand riyals.'],
    ['Client', 'Let me think about the app.'],
    ['Me', 'I will send the contract on Monday.'],
    ['Client', 'Good.'],
];

/** @return array{0: list<Claim>, 1: array<string, array{0: string, 1: array<string, string>}>} what a good model says about it */
function wayClaims(): array
{
    return [[
        new Claim('L1', 'The website is five thousand riyals', 'price', 'offered', topic: 'web', yesRef: 'L2', yesQuote: 'Okay, agreed.'),
        new Claim('L3', 'The mobile app is three thousand riyals', 'price', 'offered', topic: 'app'),
        new Claim('L5', 'I will send the contract on Monday', 'promise', 'said', topic: 'paper'),
    ], ['web' => ['price', ['en' => 'Website']], 'app' => ['price', ['en' => 'Mobile app']], 'paper' => ['promise', ['en' => 'Contract']]]];
}

/** The one promise the page after [$call] shows as a next step. */
function wayStep(array $world, CaptureSession $call): array
{
    return collect(wayGet($world, "calls/{$call->id}/after")['steps'])->sole();
}

/** @return array<string, array<string, mixed>> what the page after [$call] shows as learned, by topic */
function wayLearned(array $world, CaptureSession $call): array
{
    $after = wayGet($world, "calls/{$call->id}/after");
    expect($after['state'])->toBe('ready');

    return array_combine(array_map(fn (array $entry): string => $entry['topic']['id'], $after['learned']), $after['learned']);
}

it('knows a deal in the next call after one tap, and not before it', function () {
    $world = wayWorld();
    $call = wayCall($world, '2026-12-25 10:00', WAY_CALL);
    // It is written down and nobody has read it: the page waits, and nothing is known.
    expect(wayGet($world, "calls/{$call->id}/after"))->toMatchArray(['state' => 'reading', 'learned' => []]);

    wayRead($world, $call, ...wayClaims());
    $learned = wayLearned($world, $call);
    expect(array_map(fn (array $entry): string => $entry['status'], $learned))->toBe(['website-price' => 'accepted'])
        ->and(wayStep($world, $call))->toMatchArray(['what' => 'promise', 'by' => 'me', 'late' => false, 'times' => 1])
        ->and($learned['website-price'])->toMatchArray(['by' => 'me', 'yes_by' => 'them', 'value' => ['kind' => 'amount', 'value' => 5000, 'unit' => 'riyal']])
        ->and(array_column($learned['website-price']['proof'], 'quote'))->toBe(['The website is five thousand riyals.', 'Okay, agreed']);

    // They said yes, and the person has said nothing: no deal, not for the relay and not on a page.
    expect(wayDeal($world, 'website-price'))->toBeNull()
        ->and(wayBefore($world))->toMatchArray(['last_agreed' => null, 'which' => null])
        ->and(array_column(wayBefore($world)['open'], 'what'))->toBe(['yes_waits', 'promise', 'offer']);

    factAnswer($world, $learned['website-price']['id'], ['answer' => 'right'])->assertOk()->assertJsonPath('fact.status', 'agreed');

    expect(wayDeal($world, 'website-price'))->toBe(5000)
        ->and(wayBefore($world)['last_agreed'])->toMatchArray(['id' => $learned['website-price']['id'], 'closed_by' => 'user', 'proof' => $learned['website-price']['proof']])
        ->and(array_column(wayBefore($world)['open'], 'what'))->toBe(['promise', 'offer'])
        ->and(wayGet($world, "projects/{$world['file']->id}")['topics'][0])->toMatchArray(['state' => 'agreed', 'id' => $learned['website-price']['id']])
        ->and(wayGet($world, 'projects')['projects'][0])->toMatchArray(['agreed' => 1, 'open' => 2]);
});

it('takes a correction and a "not important" into the next call', function () {
    $world = wayWorld();
    $call = wayCall($world, '2026-12-25 10:00', WAY_CALL);
    wayRead($world, $call, ...wayClaims());
    $learned = wayLearned($world, $call);

    factAnswer($world, $learned['website-price']['id'], ['answer' => 'fix', 'text' => '4,500'])->assertOk()->assertJsonPath('fact.value.value', 4500);
    factAnswer($world, wayStep($world, $call)['id'], ['answer' => 'not_important'])->assertOk();

    expect(wayDeal($world, 'website-price'))->toBe(4500)
        ->and(wayBefore($world)['last_agreed']['value']['value'])->toBe(4500)
        ->and(array_column(wayBefore($world)['open'], 'what'))->toBe(['offer'])
        ->and(packAsk($world['now']->id, $world['file']->id)->json('promises') ?? [])->toBe([]);
    // The page after the call still says what was heard, and what stands now.
    expect(wayLearned($world, $call)['website-price'])->toMatchArray(['answer' => 'fixed'])->toHaveKey('now.value.value', 4500);
});

it('lets a promise go with "not important", also the same one from an earlier call', function () {
    $world = wayWorld();
    $contract = ['paper' => ['promise', ['en' => 'Contract']]];
    $first = wayCall($world, '2026-12-23 10:00', [['Me', 'I will send the contract on Friday.'], ['Client', 'Good.']]);
    wayRead($world, $first, [new Claim('L1', 'I will send the contract on Friday', 'promise', 'said', topic: 'paper')], $contract);
    $second = wayCall($world, '2026-12-25 10:00', [['Me', 'I will send the contract on Monday.'], ['Client', 'Good.']]);
    wayRead($world, $second, [new Claim('L1', 'I will send the contract on Monday', 'promise', 'said', topic: 'paper')], $contract);
    // Made twice, open once, with the newest words.
    expect(wayStep($world, $second))->toMatchArray(['times' => 2])->toHaveKey('proof.0.quote', 'I will send the contract on Monday.')
        ->and(array_column(wayBefore($world)['open'], 'id'))->toBe([wayStep($world, $second)['id']])
        ->and(wayGet($world, 'projects')['projects'][0]['open'])->toBe(1);

    factAnswer($world, wayStep($world, $second)['id'], ['answer' => 'not_important'])->assertOk();

    expect(wayGet($world, "calls/{$first->id}/after")['steps'])->toBe([])
        ->and(wayBefore($world))->toMatchArray(['open' => []])
        ->and(wayBefore($world)['counts']['open'])->toBe(0)
        ->and(wayGet($world, 'projects')['projects'][0])->toMatchArray(['open' => 0, 'to_settle' => []])
        ->and(packAsk($world['now']->id, $world['file']->id)->json('promises') ?? [])->toBe([]);
});

it('asks about five things at most, the yes first, and keeps the others for the person\'s own page', function () {
    $world = wayWorld();
    $names = ['Logo', 'Menu', 'Video', 'Poster', 'Banner', 'Flyer'];
    $said = array_map(fn (string $name, int $n): array => ['Client', "The {$name} is ".($n + 1).',000 riyals.'], $names, array_keys($names));
    $call = wayCall($world, '2026-12-25 10:00', [['Me', 'The website is nine thousand riyals.'], ['Client', 'Okay, agreed.'], ['Me', 'Good.'], ['Me', 'What do the small things cost?'], ...$said]);
    wayRead($world, $call, [
        new Claim('L1', 'The website is nine thousand riyals', 'price', 'offered', topic: 'web', yesRef: 'L2', yesQuote: 'Okay, agreed.'),
        ...array_map(fn (string $name, int $n): Claim => new Claim('L'.($n + 5), "The {$name} is ".($n + 1).',000 riyals', 'price', 'said', topic: $name), $names, array_keys($names)),
    ], ['web' => ['price', ['en' => 'Website']], ...array_combine($names, array_map(fn (string $name): array => ['price', ['en' => $name]], $names))]);

    $learned = wayLearned($world, $call);
    expect(array_keys($learned))->toHaveCount(5)->and(array_key_first($learned))->toBe('website-price');
    foreach ($learned as $entry) {
        factAnswer($world, $entry['id'], ['answer' => 'right'])->assertOk();
    }

    // The same five, each at its place with its answer: no sixth one moves up.
    $after = wayLearned($world, $call);
    expect(array_keys($after))->toBe(array_keys($learned))->and(array_unique(array_column($after, 'answer')))->toBe(['right'])
        ->and(wayGet($world, "projects/{$world['file']->id}")['topics'])->toHaveCount(7);
});

it('asks once which of two prices is right, and the answer is the deal of the next call', function (int $right) {
    $world = wayWorld();
    $first = wayCall($world, '2026-12-24 10:00', WAY_CALL);
    wayRead($world, $first, ...wayClaims());
    factAnswer($world, wayLearned($world, $first)['website-price']['id'], ['answer' => 'right'])->assertOk();

    test()->travelTo(packTime('2026-12-26 11:00'));
    $second = wayCall($world, '2026-12-26 10:00', [['Me', 'The website is six thousand riyals now.'], ['Client', 'Okay, agreed.']]);
    // Between the call and its reading nobody knows whether the price still holds.
    expect(wayDeal($world, 'website-price'))->toBeNull();
    wayRead($world, $second, [new Claim('L1', 'The website is six thousand riyals', 'price', 'offered', topic: 'web', yesRef: 'L2', yesQuote: 'Okay, agreed.')], ['web' => ['price', ['en' => 'Website']]]);

    $which = wayBefore($world)['which'];
    expect(array_map(fn (array $fact): string => $fact['status'].' '.$fact['value']['value'], $which['facts']))->toBe(['accepted 6000', 'agreed 5000'])
        ->and($which['topic'])->toBe(['id' => 'website-price', 'kind' => 'price', 'names' => ['en' => 'Website']])
        // Its yes is not asked a second time beside it, and the checks say nothing about a price nobody is sure of.
        ->and(array_column(wayBefore($world)['open'], 'what'))->not->toContain('yes_waits')
        ->and(wayDeal($world, 'website-price'))->toBeNull();

    topicAnswer($world, $which['topic_id'], ['later' => true])->assertOk()->assertExactJson(['fact' => null]);
    // Put off for today: not asked again in another form either. The person's own page still has it.
    expect(wayBefore($world)['which'])->toBeNull()->and(array_column(wayBefore($world)['open'], 'what'))->not->toContain('yes_waits')
        ->and(array_column(array_column(wayGet($world, "projects/{$world['file']->id}")['topics'], null, 'id')[$which['facts'][1]['id']]['open'], 'what'))->toBe(['yes_waits'])
        ->and(wayDeal($world, 'website-price'))->toBeNull();

    test()->travelTo(packTime('2026-12-27 11:00'));
    $which = wayBefore($world)['which'];
    $chosen = array_column(array_map(fn (array $fact): array => ['id' => $fact['id'], 'value' => $fact['value']['value']], $which['facts']), 'id', 'value')[$right];
    topicAnswer($world, $which['topic_id'], ['fact_id' => $chosen])->assertOk()->assertJsonPath('fact.status', 'agreed');

    foreach (['2026-12-27 11:05', '2026-12-29 11:00'] as $later) {
        test()->travelTo(packTime($later));
        expect(wayDeal($world, 'website-price'))->toBe($right)
            ->and(wayBefore($world))->toMatchArray(['which' => null])
            ->and(wayBefore($world)['last_agreed']['value']['value'])->toBe($right)
            ->and(array_column(wayBefore($world)['open'], 'what'))->not->toContain('yes_waits');
    }
})->with(['the new one' => 6000, 'the old one' => 5000]);

it('goes the same way in Arabic and in Urdu', function (string $language, array $said, string $quote, string $yes, string $name) {
    $world = wayWorld();
    $call = wayCall($world, '2026-12-25 10:00', $said, $language);
    wayRead($world, $call, [new Claim('L1', $quote, 'price', 'offered', topic: 'web', yesRef: 'L2', yesQuote: $yes)], ['web' => ['price', [$language => $name]]]);

    [$learned] = array_values(wayLearned($world, $call));
    expect($learned)->toMatchArray(['status' => 'accepted', 'by' => 'them', 'yes_by' => 'me'])
        ->and($learned['value']['value'])->toBe(5000)->and($learned['topic']['names'])->toBe([$language => $name])
        ->and($learned['proof'][0]['quote'])->toBe($said[0][1]);
    factAnswer($world, $learned['id'], ['answer' => 'right'])->assertOk();

    expect(wayDeal($world, $learned['topic']['id']))->toBe(5000)->and(wayBefore($world)['last_agreed']['topic']['names'])->toBe([$language => $name]);
})->with([
    'Arabic' => ['ar', [['Client', 'الموقع بخمسة آلاف ريال.'], ['Me', 'تمام، اتفقنا.']], 'الموقع بخمسة آلاف ريال', 'اتفقنا', 'الموقع'],
    'Urdu' => ['ur', [['Client', 'ویب سائٹ کی قیمت پانچ ہزار ریال ہے۔'], ['Me', 'ٹھیک ہے، منظور ہے۔']], 'ویب سائٹ کی قیمت پانچ ہزار ریال', 'منظور ہے', 'ویب سائٹ'],
]);

it('keeps the way inside one person: a teammate gets nothing of it, and an answer of theirs changes nothing', function () {
    $world = wayWorld();
    $call = wayCall($world, '2026-12-25 10:00', WAY_CALL);
    wayRead($world, $call, ...wayClaims());
    $fact = wayLearned($world, $call)['website-price']['id'];
    $mate = User::factory()->create();
    app(Workspaces::class)->addMember($world['file']->workspace, $mate, WorkspaceRole::Admin);
    app(Workspaces::class)->switchTo($mate, $world['file']->workspace);
    $device = Fx::token(Fx::device($mate, ['workspace_id' => $world['file']->workspace_id]));

    foreach (["calls/{$call->id}/after", "projects/{$world['file']->id}", "projects/{$world['file']->id}/before"] as $path) {
        test()->api($device)->getJson('/api/madad/'.$path)->assertNotFound();
    }
    test()->api($device)->postJson("/api/madad/facts/{$fact}/answer", ['answer' => 'right'])->assertNotFound();
    app('auth')->forgetGuards();
    expect(ClientFact::query()->withoutGlobalScopes()->whereKey($fact)->sole()->verdict)->toBeNull()->and(wayDeal($world, 'website-price'))->toBeNull();
});
