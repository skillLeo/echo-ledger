<?php

declare(strict_types=1);

use App\Enums\SessionStatus;
use App\Enums\SourceApp;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientFact;
use App\Models\ClientFactSource;
use App\Models\UsageLedgerEntry;
use App\Models\User;
use App\Services\CredentialVault;
use App\Services\Madad\AiSteps;
use App\Services\Madad\Pack\Known;
use App\Services\Madad\Reading\PageNumbers;
use App\Services\Madad\Reading\PageWords;
use App\Services\Madad\Reading\Paying;
use App\Services\Madad\TwoValues;
use App\Services\TranscriptStore;
use App\Stt\Data\NormalizedTranscript;
use App\Stt\Data\Segment;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/after_world.php';
require_once __DIR__.'/Support/claude_says.php';
require_once __DIR__.'/Support/page_answers.php';
require_once __DIR__.'/Support/reading_on.php';
require_once __DIR__.'/../Api/Support/client_workspace_helpers.php';

/*
| The whole way of a fact (MM-03), with nothing left out but the companies: a paper is sent by the app and a call is written
| down, the queue's own worker reads both, the real class asks the model, the gates look, the person taps once, and the relay
| asks for the pack of the next call. Only the answers of the companies are given here. All that is said is invented.
*/

uses(ApiClient::class);

beforeEach(function (): void {
    assistRelaySetUp();
    packDoor();
    Storage::fake('recordings');
    Http::preventStrayRequests();
    fakeClientAi();
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    readingOn();
    app()->instance(PageNumbers::class, pageReader(array_fill(0, 3, [seenPage(1, ['5,500', '3,000'])])));
    app()->instance(PageWords::class, wordReader([]));
    test()->travelTo(packTime('2026-12-24 11:00'));
    $user = User::factory()->create(['timezone' => 'Asia/Riyadh']);
    $this->way = ['user' => $user, 'file' => Client::factory()->create(['user_id' => $user->id, 'name' => 'James · Harbor Foods', 'kind' => 'client'])];
});

/** Their offer, sent into the file by the app of the person. */
function factsWayPaper(array $way): void
{
    $offer = pagePdf([letters(72, 700, 'The website is 5,500 riyals.').letters(72, 684, 'The mobile app is 3,000 riyals.')]);
    test()->api(Fx::token(Fx::device($way['user'])))->post("/api/clients/{$way['file']->id}/files", ['file' => UploadedFile::fake()->createWithContent('Offer.pdf', $offer)])->assertCreated();
}

/**
 * A call that ended five minutes ago gets its words, as from the engine that wrote them down.
 *
 * @param  list<array{0: string, 1: string}>  $said  who and what, half a minute apart
 */
function factsWayCall(array $way, string $language, array $said): CaptureSession
{
    // What else follows a finished transcript (its title, the notes) waits on another queue: it is not what is looked at here.
    config(['queue.default' => 'database']);
    $call = CaptureSession::factory()->create(['user_id' => $way['user']->id, 'workspace_id' => $way['file']->workspace_id, 'client_id' => $way['file']->id, 'source_app' => SourceApp::Zoom,
        'started_at' => now()->subMinutes(35), 'ended_at' => now()->subMinutes(5), 'status' => SessionStatus::Processing]);
    $words = $call->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'assemblyai', 'status' => TranscriptStatus::Processing, 'language' => $language, 'text' => '', 'segments' => []]);
    $segments = array_map(static fn (array $line, int $n): Segment => new Segment($line[0] === 'Me' ? 1 : 2, $line[0], $n * 30_000, $n * 30_000 + 4000, $line[1], []), $said, array_keys($said));
    app(TranscriptStore::class)->complete($words, new NormalizedTranscript(implode("\n", array_column($said, 1)), $segments, $language, ['billed_audio_ms' => 30 * 60_000]));

    return $call->refresh();
}

/** The worker of the reading, as routes/console.php starts it each minute. */
function factsWayWorker(): void
{
    test()->travel(2)->minutes();
    Artisan::call('queue:work', ['connection' => 'madad-reading', '--queue' => 'madad-reading-next,madad-reading', '--stop-when-empty' => true, '--sleep' => 0, '--tries' => 1, '--timeout' => 0, '--memory' => 4096]);
}

/**
 * A model that reads well: it points at each of these sentences that stands in the question, with the yes when that stands
 * there too, and takes a thing the question names before it makes a new one.
 *
 * @param  list<array{0: string, 1: array{en: string, ar: string, ur: string}, 2?: string}>  $prices  the words of a price, the names of its thing, the words of the yes
 */
function factsWayReader(array $prices): Closure
{
    return static function (RequestInterface $asked) use ($prices): ResponseInterface {
        $rows = array_filter(array_map(static fn (string $row): mixed => json_decode($row, true), explode("\n", json_decode((string) $asked->getBody(), true)['messages'][0]['content'])), is_array(...));
        $line = static fn (string $words): ?string => array_find($rows, static fn (array $row): bool => $row[0][0] !== 'T' && str_contains((string) end($row), $words))[0] ?? null;
        $facts = $new = [];
        foreach ($prices as $n => [$words, $names]) {
            $thing = array_find($rows, static fn (array $row): bool => $row[0][0] === 'T' && array_intersect(array_map(mb_strtolower(...), array_slice($row, 1)), array_map(mb_strtolower(...), $names)) !== [])[0] ?? null;
            if ($line($words) === null) {
                continue;
            }
            $thing === null ? $new["N{$n}"] = $names : null;
            $yes = isset($prices[$n][2]) ? $line($prices[$n][2]) : null;
            $facts[] = [$line($words), $words, 'price', $thing ?? "N{$n}", $yes, $yes === null ? null : $prices[$n][2]];
        }

        return claudeAnswer(claudeFacts($facts, $new));
    };
}

/** @return array<string, array<string, mixed>> the topics in the pack of the call that begins now, by their name */
function factsWayPack(array $way): array
{
    $now = CaptureSession::factory()->open()->create(['user_id' => $way['user']->id, 'workspace_id' => $way['file']->workspace_id]);

    return array_column(packAsk($now->id, $way['file']->id)->assertOk()->json('topics') ?? [], null, 'id');
}

it('knows the right price in the next call, with the line it was said in: a paper and a call go in at the front', function (string $language, string $offer, string $price, string $yes, string $agreed): void {
    requirePoppler();
    ['file' => $file] = $this->way;
    $website = ['en' => 'Website', 'ar' => 'الموقع', 'ur' => 'ویب سائٹ'];
    $sent = claudeSays(array_fill(0, 2, factsWayReader([
        ['The website is 5,500 riyals', $website], ['The mobile app is 3,000 riyals', ['en' => 'Mobile app', 'ar' => 'التطبيق', 'ur' => 'موبائل ایپ']], [$price, $website, $agreed],
    ])));

    // Their offer comes the day before.
    factsWayPaper($this->way);
    factsWayWorker();
    // Strict since 29 December: every price of a paper waits, and while it does the next call does not even hear that there is something. No screen
    // offers the look yet, so it is done here by hand.
    expect(factsWayPack($this->way))->toBe([])->and(ClientFact::query()->withoutGlobalScopes()->where('client_id', $file->id)->pluck('proof_state')->all())->toBe(['waiting', 'waiting']);
    ClientFact::query()->withoutGlobalScopes()->where('client_id', $file->id)->update(['proof_state' => 'ok']);
    expect($sent)->toHaveCount(1)->and(array_map(static fn (array $topic): array => array_keys($topic['last']), factsWayPack($this->way)))->toEqual(['website-price' => ['status', 'at'], 'mobile-app-price' => ['status', 'at']]);
    // The person looks at the paper's prices and says that they are right. Before that no call hears a number.
    foreach (ClientFact::query()->withoutGlobalScopes()->where('client_id', $file->id)->pluck('id') as $id) {
        factAnswer($this->way, $id, ['answer' => 'right'])->assertOk()->assertJsonPath('fact.status', 'offered');
    }
    $pack = factsWayPack($this->way);
    expect(array_map(static fn (array $topic): array => [$topic['last']['value']['value'], $topic['deal'] ?? null], $pack))->toEqual(['website-price' => [5500, null], 'mobile-app-price' => [3000, null]])
        ->and($pack['website-price']['last']['proof'][0])->toMatchArray(['quote' => 'The website is 5,500 riyals.', 'page' => 1]);

    test()->travelTo(packTime('2026-12-25 11:00'));
    $call = factsWayCall($this->way, $language, [['Client', 'Good.'], ['Me', $offer], ['Client', $yes], ['Me', 'Good.']]);
    // Between the call and its reading nothing of it is known, and nothing is said about the price that is sure.
    expect(factsWayPack($this->way)['website-price']['deal'] ?? null)->toBeNull();
    factsWayWorker();

    // They said yes; a deal is only what the person says is one. Until then a call knows that there is a newer price than the paper's,
    // and none of the two numbers, and both are asked about.
    $waits = factsWayPack($this->way)['website-price'];
    expect($sent)->toHaveCount(2)->and($waits['deal'] ?? null)->toBeNull()->and(array_keys($waits['last']))->toBe(['status', 'by', 'at'])->and($waits['last']['status'])->toBe('accepted')
        ->and(array_map(static fn (array $fact): string => "{$fact['status']} {$fact['value']['value']}", TwoValues::ask(Known::of($file->fresh()))['facts']))->toBe(['accepted 5000', 'offered 5500']);
    $fact = ClientFact::query()->withoutGlobalScopes()->where(['client_id' => $file->id, 'status' => 'accepted'])->sole();
    factAnswer($this->way, $fact->id, ['answer' => 'right'])->assertOk()->assertJsonPath('fact.status', 'agreed');

    $pack = factsWayPack($this->way);
    $deal = $pack['website-price']['deal'];
    expect($deal['value']['value'])->toBe(5000)->and($deal['fact_id'])->toBe($fact->id)->and($deal['closed_by'])->toBe('user')->and($pack['website-price'])->not->toHaveKey('last')
        // The paper's other price is what it was, and no deal.
        ->and($pack['mobile-app-price']['last']['value']['value'])->toBe(3000)->and($pack['mobile-app-price'])->not->toHaveKey('deal');

    // The proof opens: this call, this line, this second, and the words that stand there.
    [$said, $answer] = $deal['proof'];
    $lines = $call->finalTranscript->segments;
    expect($said)->toMatchArray(['quote' => $offer, 'recording_id' => $call->id, 'start_ms' => 30_000, 'said_by' => 'me'])->and($lines[1]['text'])->toBe($offer)->and($lines[1]['start_ms'])->toBe(30_000)
        ->and($answer['quote'])->toContain($agreed)->and($answer['start_ms'])->toBe(60_000)->and($answer['said_by'])->toBe('them')->and($lines[2]['text'])->toContain($agreed);

    // Each was read once, and each question stands in the books.
    factsWayWorker();
    expect($sent)->toHaveCount(2)->and(ClientFactSource::query()->withoutGlobalScopes()->where('client_id', $file->id)->pluck('state')->all())->toBe(['read', 'read'])
        ->and(UsageLedgerEntry::query()->withoutGlobalScopes()->where('client_id', $file->id)->whereIn('use_case', ['client_call_facts', 'client_paper_facts'])->orderBy('use_case')->pluck('use_case')->all())->toBe(['client_call_facts', 'client_paper_facts']);
})->with([
    'English' => ['en', 'The website is five thousand riyals.', 'The website is five thousand riyals', 'Okay, agreed.', 'Okay, agreed'],
    'Arabic' => ['ar', 'الموقع بخمسة آلاف ريال.', 'الموقع بخمسة آلاف ريال', 'تمام، اتفقنا.', 'اتفقنا'],
    'Urdu' => ['ur', 'ویب سائٹ کی قیمت پانچ ہزار ریال ہے۔', 'ویب سائٹ کی قیمت پانچ ہزار ریال', 'ٹھیک ہے، منظور ہے۔', 'منظور ہے'],
]);

it('asks nobody and knows nothing while the reading is switched off, and the paper and the call are there as always', function (): void {
    app(AiSteps::class)->set(Paying::STEP, false, 290_000, 40, 400, 0);
    $sent = claudeSays([]);
    factsWayPaper($this->way);
    $call = factsWayCall($this->way, 'en', [['Me', 'The website is five thousand riyals.'], ['Client', 'Okay, agreed.']]);
    factsWayWorker();

    expect($sent)->toHaveCount(0)->and(factsWayPack($this->way))->toBe([])->and(ClientFact::query()->withoutGlobalScopes()->count())->toBe(0)
        ->and(UsageLedgerEntry::query()->withoutGlobalScopes()->whereIn('use_case', ['client_call_facts', 'client_paper_facts'])->count())->toBe(0)
        ->and($call->status)->toBe(SessionStatus::Completed)->and($call->finalTranscript->segments)->toHaveCount(2)->and($this->way['file']->files()->where('status', 'ready')->count())->toBe(1);
});
