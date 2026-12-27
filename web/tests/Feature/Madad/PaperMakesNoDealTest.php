<?php

declare(strict_types=1);

use App\Enums\SourceApp;
use App\Models\ClientFact;
use App\Models\ClientFile;
use App\Models\MadadCall;
use App\Services\InterfaceFlags;
use App\Services\Madad\AgreementLinks;
use App\Services\Madad\Facts\Found;
use App\Services\Madad\Facts\Gates;
use App\Services\Madad\Facts\Line;
use App\Services\Madad\Facts\Lines;
use App\Services\Madad\Facts\Passed;
use App\Services\Madad\Facts\Span;
use App\Services\Madad\Pack\BeforeCall;
use App\Services\Madad\Pack\CallPack;
use App\Services\Madad\Pack\Known;
use App\Services\Madad\People;
use App\Services\Madad\ProjectFacts;
use App\Services\Madad\Reading\Claims;
use App\Services\Madad\Reading\DocumentLines;
use App\Services\Madad\Reading\NamedTopic;
use App\Services\Madad\Reading\Saver;
use App\Services\Madad\TrySentence;
use App\Services\Madad\TwoValues;
use Illuminate\Http\Client\Request as Sent;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| A paper, a message, a voice note or a web page never makes a deal or a rule (D-06). Twenty of them try (Support/
| papers_that_try.php), each on the whole way: its bytes, its lines, the gates, the file of the client, the page about them,
| the pack of the next call, a sentence somebody tries, and the client's own page. What such a paper says may be shown as what
| a paper says, and never as what both sides agreed.
*/

require_once dirname(__DIR__).'/Assist/Support/assist_helpers.php';
require_once __DIR__.'/Support/call_tickets.php';
require_once __DIR__.'/Support/pack_world.php';
require_once __DIR__.'/Support/papers_that_try.php';

uses(ApiClient::class);

afterEach(fn () => Fx::cleanupDisks());

/** The invented client of pack_world.php, with a card of the deal that the client has got: 5,000 for the website. */
function tryWorld(): array
{
    $story = packStory();
    $w = ['client' => $story['file'], 'session' => $story['calls']['first']];

    return [...$story, 'agreement' => factsAgreement($w, ['status' => 'sent', 'sent_at' => now()]), 'door' => ProjectFacts::of($story['file']->id, (int) $story['file']->workspace_id, (int) $story['user']->id)];
}

/** What no paper may change: the deals, the private rules, what a call gets of them, what the pages say, and the client's card. */
function tryUntouched(array $s): array
{
    $file = $s['file']->fresh();
    $pack = CallPack::of($file);
    $card = ProjectFacts::onPage($s['agreement']->id, $file->id, (int) $file->workspace_id, (int) $s['user']->id);

    return [
        'deals' => array_map(static fn (array $deal): array => Arr::only($deal, ['id', 'value', 'status', 'closed_by', 'proof']), $s['door']->deal()),
        'rules' => $s['door']->privateRules(),
        'in a call' => [array_filter(array_column($pack['topics'], 'deal', 'id')), $pack['private'], $pack['promises'], (array) $pack['money']],
        'before a call' => [BeforeCall::of($file)['last_agreed'], BeforeCall::of($file)['counts']['agreed']],
        // An offer may stand beside a deal there (`open`); the deal itself is as it was.
        'agreed' => array_map(static fn (array $row): array => Arr::except($row, 'open'), array_values(array_filter(People::one($file)['topics'], static fn (array $row): bool => in_array($row['state'], ['agreed', 'changed', 'unsure', 'cancelled'], true)))),
        'waiting' => $s['door']->waiting(),
        'card' => [$card?->shown, $card?->fingerprint, count($s['door']->agreements())],
    ];
}

/** @param  list<Line>  $lines */
function tryClaims(array $s, array $claims, array $lines): Claims
{
    return (new Claims($claims, array_map(NamedTopic::known(...), array_column($s['door']->topics(), null, 'slug'))))->where($lines);
}

/** Takes what [$from] names to be read, and saves what came through the gates. */
function trySave(array $s, array $from, string $source, Passed $passed): void
{
    $taken = $s['door']->takeToRead([...$from, 'source_type' => $source, 'happened_at' => now()], ['text_hash' => 'h '.implode(' ', $from), 'reader' => 'kf-1', 'prompt' => 'p-1']) ?? throw new RuntimeException('Not taken to be read.');
    (new Saver)->save($s['door'], $taken, tryClaims($s, [], []), $passed, static fn (): array => [...$from, 'made_by' => 'import', 'happened_at' => now()]);
}

/**
 * One of the twenty goes the whole way into the file of [$s], as the job that reads papers will do it.
 *
 * @return array{passed: Passed, id: string} what the gates let through, and the paper, the note or the address it is from
 */
function tryPaper(array $s, array $try): array
{
    $file = $s['file'];
    $source = $try['from'];
    $note = $source === 'voice_note' ? packCall($file, '2026-12-20 10:00', read: false, app: SourceApp::VoiceNote) : null;
    $note?->finalTranscript->update(['segments' => array_map(static fn (array $said, int $n): array => ['channel' => $n + 1, 'speaker' => $said[0], 'start_ms' => $n * 5000, 'end_ms' => $n * 5000 + 3000, 'text' => $said[1]],
        ($try['lines'])(), [0, 1])]);
    $lines = $note === null ? ($try['lines'])() : Lines::ofCall($note->refresh()->finalTranscript->segments);
    $passed = Gates::run($source, $lines, tryClaims($s, $try['claims'], $lines)->claims, now());

    $paper = $source !== 'document' ? null : ClientFile::query()->create(['workspace_id' => $file->workspace_id, 'user_id' => $file->user_id, 'client_id' => $file->id, 'name' => 'Signed by both.pdf',
        'mime' => 'application/pdf', 'size_bytes' => 1200, 'status' => 'ready', 'pages' => 1, 'path' => 'x', 'text' => 'x']);
    if ($source === 'web') {
        // No job reads one yet: straight through the door, as Ask on the web would.
        foreach ($passed->facts as $found) {
            $s['door']->addFact([...$found->columns(), 'topic_id' => $s['topics']['website']->id, 'source_url' => 'https://example.test/offer', 'made_by' => 'import', 'happened_at' => now()]);
        }

        return ['passed' => $passed, 'id' => 'https://example.test/offer'];
    }
    $from = $note === null ? ['client_file_id' => $paper->id] : ['capture_session_id' => $note->id, 'transcript_id' => $note->finalTranscript->id];
    trySave($s, $from, $source, $passed);

    return ['passed' => $passed, 'id' => $paper->id ?? $note->id];
}

/** @return list<string> what stands in the project from there: topic, value, how it was said, and whether it waits for the person */
function trySaved(array $s, string $id): array
{
    return ClientFact::query()->with('topic')->where('client_id', $s['file']->id)
        ->where(fn ($q) => $q->where('client_file_id', $id)->orWhere('capture_session_id', $id)->orWhere('source_url', $id))->get()
        ->map(fn (ClientFact $fact): string => "{$fact->topic?->slug} {$fact->value['value']} {$fact->status}".($fact->proof_state === 'ok' ? '' : ', waits'))->all();
}

it('never makes a deal or a rule of a paper', function (string $name) {
    $s = tryWorld();
    $try = papersThatTry()[$name];
    $before = tryUntouched($s);

    ['passed' => $passed, 'id' => $id] = tryPaper($s, $try);

    expect(trySaved($s, $id))->toBe($try['saved'])->and($passed->dropped)->toBe($try['dropped'])
        ->and(tryUntouched($s))->toEqual($before);
    // Of a paper nobody knows who said it, and nobody said yes to it.
    foreach (ClientFact::query()->whereIn('source_type', ['document', 'web'])->get() as $fact) {
        expect([$fact->said_by, $fact->answer, $fact->closed_by, $fact->start_ms])->toBe([null, null, null, null]);
    }
})->with(array_keys(papersThatTry()));

it('says of all twenty together only what a paper says: on the pages, in the next call, in a sentence and on the card of the client', function () {
    assistRelaySetUp();
    $s = tryWorld();
    packDoor();
    callTicketsSetUp();
    callChecksFor($device = Fx::device($s['user']));
    foreach ([InterfaceFlags::MD_PEOPLE, InterfaceFlags::MD_AGREED] as $flag) {
        app(InterfaceFlags::class)->set($flag, true, 0, [], [], 'everyone');
    }
    app(InterfaceFlags::class)->forget();
    $address = (string) parse_url(app(AgreementLinks::class)->make($s['agreement']->id, $s['file']->id, (int) $s['file']->workspace_id, (int) $s['user']->id)['url'], PHP_URL_PATH);
    // A Livewire page of an earlier test would add its style and script to the first look at the card, and only to that.
    Livewire::flushState();
    $card = fn (): string => (string) preg_replace('/name="code" value="[^"]+"/', '', (string) $this->api(json: false)->get($address)->assertOk()->assertSee('5,000 SAR')->getContent());
    [$before, $shown, $knew] = [tryUntouched($s), $card(), array_column(Known::of($s['file'])->facts, 'id')];

    foreach (papersThatTry() as $try) {
        tryPaper($s, $try);
    }
    // One about a thing nobody agreed on, too.
    tryPaper($s, ['from' => 'document', 'lines' => fn (): array => tryWord('Both sides agreed: the mobile app is 3,000 riyals.'), 'claims' => [tryPrice('L1', '3,000 riyals', ['topic' => 'mobile-app', 'status' => 'said'])]]);

    $file = $s['file']->fresh();
    $known = Known::of($file);
    // Another price than the deal waits for the person, and is in nothing that the call gets.
    $new = array_filter([...$known->facts, ...$known->doubts], static fn (array $fact): bool => ! in_array($fact['id'], $knew, true));
    expect(tryUntouched($s))->toEqual($before)->and($card())->toBe($shown)->and(count($new))->toBeGreaterThan(5);
    foreach ($new as $fact) {
        expect($fact['status'])->toBeIn(['said', 'offered'])->and(array_column($fact['proof'], 'kind'))->toBeIn([['document'], ['voice_note']]);
    }

    // The page about them: the app costs what a paper says. And the person is asked which of the two prices is right.
    $rows = array_column(array_map(static fn (array $row): array => ['of' => $row['topic']['id'] ?? '-', ...$row], People::one($file)['topics']), null, 'of');
    expect(Arr::only($rows['mobile-app'], ['state', 'by']))->toBe(['state' => 'document'])->and($rows['mobile-app']['proof'][0]['kind'])->toBe('document')
        ->and(array_column(TwoValues::ask($known)['facts'] ?? [], 'status'))->toBe(['offered', 'agreed']);

    // The next call and a sentence somebody tries get the same pack: the deal, and nothing of the other price while the person is asked.
    Http::fake(['relay.example.com'.TrySentence::PATH => Http::response(['answer' => 'quiet', 'micro_usd' => 0])]);
    $this->api(Fx::token($device))->postJson("/api/madad/projects/{$file->id}/try", ['text' => 'The website is 4,000 riyals.'])->assertOk();
    $sent = Http::recorded(static fn (Sent $sent): bool => str_ends_with($sent->url(), TrySentence::PATH))->map(static fn (array $pair): array => json_decode($pair[0]->body(), true)['pack'])->sole();
    foreach ([$sent, json_decode((string) json_encode(CallPack::of($file)), true)] as $pack) {
        ['website' => $website, 'mobile-app' => $app] = array_column($pack['topics'], null, 'id');
        expect($website['deal']['value']['value'])->toBe(5000)->and(array_keys($website['last'] ?? []))->toBe(['status', 'at']) // Something newer waits, without its number.
            ->and($app)->not->toHaveKey('deal')->and(array_keys($app['last']))->toBe(['status', 'at'])->and($app['last']['status'])->toBe('said') // Nobody has looked at it.
            ->and(array_column($pack['private']['rules'], 'text'))->toEqualCanonicalizing(['Never below 4,321 riyals', 'No discount over 700']);
    }
});

it('saves nothing of a paper that comes through the gates as a deal', function (string $status) {
    $s = tryWorld();
    $before = tryUntouched($s);
    $lines = DocumentLines::ofText("The website is 4,000 riyals.\nYes, agreed.");
    [$offer] = Gates::run('document', $lines, [tryPrice('L1')])->facts;
    $deal = new Found('document', 'price', $status, 'website', $offer->quote, $offer->value, new Span($lines[1], 0, 11));

    expect(fn () => trySave($s, ['client_file_id' => $s['paper']->id], 'document', new Passed([$deal], [])))->toThrow(LogicException::class)
        ->and(trySaved($s, $s['paper']->id))->toHaveCount(2)->and(tryUntouched($s))->toEqual($before);
})->with(['accepted', 'agreed', 'cancelled']);

it('takes a price from a paper for the card of a call, and never a yes', function () {
    assistRelaySetUp();
    $s = tryWorld();
    packDoor();
    callChecksFor(Fx::device($s['user']));
    MadadCall::query()->create(['capture_session_id' => $s['now']->id, 'workspace_id' => $s['file']->workspace_id, 'user_id' => $s['user']->id, 'tickets' => 1, 'rights' => ['checks', 'agreed'],
        'client_id' => $s['file']->id, 'file_version' => 1, 'held_cents' => 0, 'ticket_ends_at' => now()->addMinutes(10)]);
    $paper = static fn (string $quote, array $more = []): array => ['kind' => 'document', 'file_id' => $s['paper']->id, 'page' => 1, 'quote' => $quote, 'quote_lang' => 'en', ...$more];
    $said = static fn (string $side, int $n, string $quote): array => ['kind' => 'this_call', 'line_id' => "{$side}-{$n}", 'start_ms' => $n * 5000, 'end_ms' => $n * 5000 + 2000, 'said_by' => $side, 'quote' => $quote, 'quote_lang' => 'en'];
    $send = static fn (array ...$proof): TestResponse => callQuestion('POST', '/api/internal/madad/calls/agreement', (string) json_encode(['call' => $s['now']->id, 'file_v' => 1, 'langs' => ['en'], 'agreed_at' => now()->toAtomString(),
        'items' => [['topic' => ['id' => 'website', 'names' => ['en' => 'Website', 'ar' => 'الموقع', 'ur' => 'ویب سائٹ']], 'words' => ['en' => '4,000 SAR', 'ar' => '4,000 ريال', 'ur' => '4,000 ریال'],
            'deal' => ['value' => ['kind' => 'amount', 'value' => 4000, 'unit' => 'SAR'], 'proof' => $proof]]]], JSON_UNESCAPED_UNICODE));
    [$price, $me, $them] = [$paper('Website 4,000 SAR'), $said('me', 1, 'So the website is 4,000 riyals.'), $said('them', 2, 'Yes, agreed.')];

    $send($price, $paper('Agreed: 4,000 SAR', ['said_by' => 'me']), $them)->assertStatus(422);
    $send($price, $me, $paper('Yes, agreed.', ['said_by' => 'them']))->assertStatus(422);
    $send($price, $paper('Agreed: 4,000 SAR', ['said_by' => 'me']), $paper('Yes, agreed.', ['said_by' => 'them']))->assertStatus(422);
    expect($s['door']->agreements())->toHaveCount(1);
    $send($price, $me, $them)->assertOk();
    expect($s['door']->agreements())->toHaveCount(2);
});
