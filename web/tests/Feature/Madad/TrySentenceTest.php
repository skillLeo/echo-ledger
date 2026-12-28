<?php

declare(strict_types=1);

use App\Models\Client;
use App\Models\Device;
use App\Models\UsageLedgerEntry;
use App\Models\User;
use App\Services\Assist\RelayHealth;
use App\Services\Assist\RelaySecret;
use App\Services\InterfaceFlags;
use App\Services\Madad\CallSwitch;
use App\Services\Madad\CallTicket;
use App\Services\Madad\Spending;
use App\Services\Madad\TrySentence;
use App\Services\SettingsRepository;
use App\Services\Usage\AiPause;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as Sent;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Madad\Support\MarkerSearch;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| "Try a sentence" (docs/MADAD_API.md, MM-15): the relay decides which card would come, this server asks it for the owner of
| a project. The relay's own side is services/assist-relay/tests/try_a_sentence.rs.
*/

require_once dirname(__DIR__).'/Assist/Support/assist_helpers.php';
require_once __DIR__.'/Support/call_tickets.php';
require_once __DIR__.'/Support/pack_world.php';

uses(ApiClient::class);

const TRY_AT = 'relay.example.com/v1/madad/try';
const TRY_CARD = ['id' => 'card-them-1-1', 'check' => 1, 'level' => 'amber', 'title_key' => 'check.agreed_differently', 'vars' => ['now' => ['kind' => 'amount', 'value' => 4000, 'unit' => 'SAR']]];

afterEach(fn () => Fx::cleanupDisks());

beforeEach(function (): void {
    assistRelaySetUp();
    $this->story = packStory();
    packDoor();
    callTicketsSetUp();
    $this->device = Fx::device($this->story['user']);
    tryChecksFor($this->device);
});

/** Every flag of a call, and the page's own. */
function tryChecksFor(Device $device): void
{
    callChecksFor($device);
    app(InterfaceFlags::class)->set(InterfaceFlags::MD_PEOPLE, true, 0, [], [], 'everyone');
    app(InterfaceFlags::class)->forget();
}

function trySentence(Device $device, Client|string $file, mixed $text = 'The website is 4,000 riyals.'): TestResponse
{
    // The relay said a moment ago that it takes calls, however far the test has moved the clock.
    app(RelayHealth::class)->record(['ok' => true, 'version' => '1.0.2', 'features' => ['companion', CallTicket::RELAY_FEATURE]]);

    return test()->api(Fx::token($device))->postJson('/api/madad/projects/'.($file instanceof Client ? $file->id : $file).'/try', ['text' => $text]);
}

function formTry(Device $device, Client $file, string $text): TestResponse
{
    return test()->api(Fx::token($device))->post("/api/madad/projects/{$file->id}/try", ['text' => $text], ['Accept' => 'application/json']);
}

function tryRelayAnswers(array $answer = ['answer' => 'quiet', 'micro_usd' => 0], int $status = 200): void
{
    Http::fake([TRY_AT => Http::response($answer, $status)]);
}

/** @return list<Sent> */
function triesSent(): array
{
    return Http::recorded(fn (Sent $sent): bool => str_ends_with($sent->url(), TrySentence::PATH))->map(fn (array $pair): Sent => $pair[0])->values()->all();
}

it('gives the card that the relay decided, and nothing about the money', function (): void {
    tryRelayAnswers(['answer' => 'card', 'card' => TRY_CARD, 'micro_usd' => 412]);

    trySentence($this->device, $this->story['file'])->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertExactJson(['answer' => 'card', 'card' => TRY_CARD]);
});

it('says quiet, and says apart from it that nobody could look', function (string $answer): void {
    tryRelayAnswers(['answer' => $answer, 'micro_usd' => 0]);

    trySentence($this->device, $this->story['file'])->assertOk()->assertExactJson(['answer' => $answer, 'card' => null]);
})->with(['quiet', 'not_checked', 'off']);

it('sends the words, the pack of this project, the time and both places, signed as the relay checks it', function (): void {
    tryRelayAnswers();
    trySentence($this->device, $this->story['file'], '  الموقع بأربعة آلاف  ')->assertOk();

    [$sent] = triesSent();
    $body = json_decode($sent->body(), true);
    expect($sent->url())->toBe('https://'.TRY_AT)->and($sent->method())->toBe('POST')
        ->and(array_keys($body))->toBe(['text', 'pack', 'wall', 'me', 'them', 'quiet'])
        ->and($body['text'])->toBe('الموقع بأربعة آلاف')
        ->and([$body['pack']['file_id'], $body['pack']['user_id'], count($body['pack']['private']['rules'])])->toBe([$this->story['file']->id, $this->story['user']->id, 2])
        ->and($body['wall'])->toBe(now()->setTimezone('Asia/Riyadh')->toIso8601String())
        ->and($body['me'])->toBe(['lang' => 'en', 'tz' => 'Asia/Riyadh', 'country' => 'SA'])
        ->and($body['them'])->toEqual(['lang' => 'en', 'tz' => 'Europe/London', 'country' => 'GB', 'city' => 'london']);
    $time = $sent->header('X-Assist-Timestamp')[0];
    expect($time)->toBe((string) now()->getTimestamp())
        ->and($sent->header('X-Assist-Signature')[0])->toBe(hash_hmac('sha256', "{$time}\nPOST\n/v1/madad/try\n{$sent->body()}", ASSIST_SECRET));
});

it('names the checks that are off for the person and those they only try, as the ticket of a call does', function (): void {
    tryRelayAnswers();
    $named = function (): array {
        trySentence($this->device, $this->story['file'])->assertOk();
        $body = json_decode(triesSent()[count(triesSent()) - 1]->body(), true);

        return [$body['quiet'] ?? null, $body['trial'] ?? null];
    };
    expect($named())->toBe([[1, 2, 3, 4, 6], null]);

    app(InterfaceFlags::class)->set(InterfaceFlags::MADAD_TRIAL, false, 0, [], [(int) $this->device->user_id]);
    app(InterfaceFlags::class)->forget();
    expect($named())->toBe([null, [1, 2, 3, 4, 6]]);
});

it('signs with the secret the relay has while a new one is on its way', function (): void {
    app(RelaySecret::class)->rotate('another-secret-for-the-tests-0123456789-abc');
    tryRelayAnswers();
    trySentence($this->device, $this->story['file'])->assertOk();

    [$sent] = triesSent();
    $time = $sent->header('X-Assist-Timestamp')[0];
    expect($sent->header('X-Assist-Signature')[0])->toBe(hash_hmac('sha256', "{$time}\nPOST\n/v1/madad/try\n{$sent->body()}", ASSIST_SECRET));
});

it('asks for nobody else, and for no sentence that is none', function (): void {
    tryRelayAnswers();
    // Somebody elsewhere, and a teammate in the same workspace: a project is its maker's alone.
    foreach ([[], ['workspace_id' => $this->device->workspace_id]] as $where) {
        $theirs = Client::factory()->create(['user_id' => User::factory()->create()->id, ...$where]);
        trySentence($this->device, $theirs)->assertNotFound();
    }
    trySentence($this->device, 'c-unknown')->assertNotFound();
    foreach (['', '   ', null, ['a'], str_repeat('a', 301)] as $text) {
        trySentence($this->device, $this->story['file'], $text)->assertUnprocessable();
    }
    // A form can carry bytes that are no text; JSON cannot.
    formTry($this->device, $this->story['file'], "4000 \xC3\x28")->assertUnprocessable();
    expect(triesSent())->toBe([]);
    trySentence($this->device, $this->story['file'], str_repeat('ن', 300))->assertOk();
});

it('needs what the checks of a call need, and says why there is none', function (Closure $without, int $status, string $code, ?string $feature = null): void {
    tryRelayAnswers();
    $without($this->device);
    $answer = trySentence($this->device, $this->story['file'])->assertStatus($status)->assertJsonPath('code', $code);
    if ($feature !== null) {
        $answer->assertJsonPath('feature', $feature);
    }
    expect(triesSent())->toBe([]);
})->with([
    'the checks are switched off' => [function (Device $d): void {
        callChecksFor($d, ['md_ear2']);
        app(InterfaceFlags::class)->set(InterfaceFlags::MD_CHECK, false, 0, [], [], 'off');
        app(InterfaceFlags::class)->forget();
    }, 403, 'turned_off', 'call_checks'],
    'Madad in calls is switched off' => [fn (Device $d) => app(CallSwitch::class)->set(false, 1), 403, 'turned_off', 'madad'],
    'the plan has none' => [fn (Device $d) => callChecksFor($d, CALL_FLAGS, 'free'), 403, 'feature_not_in_plan'],
    'no engine is open' => [fn () => config(['madad.MA-04d.rights.checks.engines' => ['openai']]), 503, 'relay_unavailable'],
    'the relay is on a private address' => [fn () => RelayHealth::$resolveUsing = fn (string $host): array => ['93.184.215.14', '10.0.0.5'], 503, 'relay_unavailable'],
    'the relay is not found' => [fn () => RelayHealth::$resolveUsing = fn (string $host): array => [], 503, 'relay_unavailable'],
]);

it('waits for a relay that takes calls', function (): void {
    tryRelayAnswers();
    $uri = '/api/madad/projects/'.$this->story['file']->id.'/try';
    foreach ([['ok' => false], ['ok' => true, 'features' => ['companion']], ['ok' => true, 'features' => ['companion', CallTicket::RELAY_FEATURE, CallTicket::RELAY_OF_THE_TRIAL]]] as $report) {
        app(RelayHealth::class)->record($report);
        $this->api(Fx::token($this->device))->postJson($uri, ['text' => 'Fifty.'])->assertStatus(503)->assertJsonPath('code', 'relay_unavailable');
    }
    expect(triesSent())->toBe([]);
});

it('takes no answer that is not one of the relay\'s', function (mixed $answer, int $status = 200): void {
    Http::fake([TRY_AT => $answer === null ? fn () => throw new ConnectionException('refused') : Http::response($answer, $status)]);
    trySentence($this->device, $this->story['file'])->assertStatus(503)->assertJsonPath('code', 'relay_unavailable');
    expect(UsageLedgerEntry::query()->withoutGlobalScopes()->where('use_case', TrySentence::USE_CASE)->count())->toBe(0);
})->with([
    'nothing' => [''],
    'a page' => ['<html>'],
    'a list' => [['card']],
    'a card without a card' => [['answer' => 'card', 'micro_usd' => 3]],
    'a card that is none' => [['answer' => 'card', 'card' => ['id' => 'x'], 'micro_usd' => 3]],
    'quiet with a card' => [['answer' => 'quiet', 'card' => TRY_CARD, 'micro_usd' => 3]],
    'a new word' => [['answer' => 'maybe', 'micro_usd' => 3]],
    'no cost' => [['answer' => 'quiet']],
    'a cost below nothing' => [['answer' => 'quiet', 'micro_usd' => -1]],
    'a cost nobody can have' => [['answer' => 'quiet', 'micro_usd' => 5_000_000]],
    'an older relay' => [['message' => 'Not found.', 'code' => 'not_found'], 404],
    'a full relay' => [['message' => 'The relay is full.', 'code' => 'relay_busy'], 503],
    'another way' => ['', 302],
    'no connection' => [null],
]);

it('is in the month of the person, and not in the money of their calls', function (): void {
    tryRelayAnswers(['answer' => 'quiet', 'micro_usd' => 412]);
    config(['madad.MA-04d.month_cents_all' => []]); // A plan whose month counts calls alone.
    $left = app(CallTicket::class)->left($this->story['user']);
    trySentence($this->device, $this->story['file'])->assertOk();

    $row = UsageLedgerEntry::query()->withoutGlobalScopes()->where('use_case', 'sentence_tries')->sole();
    expect([(int) $row->user_id, (int) $row->workspace_id, round((float) $row->cost_usd, 6), (int) $row->billed_ms, $row->billable, $row->capture_session_id])
        ->toBe([$this->story['user']->id, (int) $this->device->workspace_id, 0.000412, 0, true, null])
        ->and($row->report_id)->toStartWith('tries/')
        ->and(app(CallTicket::class)->left($this->story['user']))->toBe($left);

    // The month of Pro counts all that Madad asks; what one call may cost is the same as before.
    config(['madad.MA-04d.month_cents_all' => ['pro' => 1000]]);
    expect(app(CallTicket::class)->left($this->story['user']))->toBe(999)
        ->and(app(Spending::class)->ofCall($this->story['user'], (string) Str::ulid()))->toBe(150);
});

it('is not sent when Madad\'s month of the person is used up', function (): void {
    tryRelayAnswers();
    UsageLedgerEntry::query()->create(['workspace_id' => $this->device->workspace_id, 'user_id' => $this->story['user']->id, 'source' => 'server', 'report_id' => 'made-up/1', 'use_case' => 'client_paper_facts',
        'provider' => 'claude', 'duration_ms' => 0, 'channels' => 1, 'billed_ms' => 0, 'unit_price_usd' => 0, 'cost_usd' => 10, 'billable' => true, 'occurred_at' => now()]);

    trySentence($this->device, $this->story['file'])->assertStatus(402)->assertJsonPath('code', 'budget_exhausted')->assertJsonPath('reason', 'month')->assertJsonPath('message', Spending::USED_UP);
    expect(UsageLedgerEntry::query()->withoutGlobalScopes()->where('use_case', 'sentence_tries')->count())->toBe(0);
});

it('stops when the month\'s AI money is used up', function (): void {
    tryRelayAnswers();
    app(SettingsRepository::class)->set('budget.monthly_usd', 10.0);
    UsageLedgerEntry::query()->create(['workspace_id' => $this->device->workspace_id, 'user_id' => $this->device->user_id, 'source' => 'server', 'report_id' => 'checks/x', 'use_case' => 'client_ask',
        'provider' => 'anthropic', 'duration_ms' => 0, 'channels' => 1, 'billed_ms' => 0, 'unit_price_usd' => 0, 'cost_usd' => 9.5, 'billable' => true, 'occurred_at' => now()]);
    expect(AiPause::on())->toBeTrue();
    trySentence($this->device, $this->story['file'])->assertStatus(402)->assertJsonPath('code', 'budget_exhausted')->assertJsonPath('reason', AiPause::REASON);
    expect(triesSent())->toBe([]);
});

it('allows twenty an hour and a hundred a day, on all devices of the person together', function (): void {
    tryRelayAnswers();
    $other = Fx::device($this->story['user']);
    $someone = Fx::device();
    tryChecksFor($someone);
    $theirs = Client::factory()->create(['user_id' => $someone->user_id, 'workspace_id' => $someone->workspace_id]);

    for ($hour = 0; $hour < 5; $hour++) {
        for ($n = 0; $n < 20; $n++) {
            trySentence($n % 2 ? $other : $this->device, $this->story['file'])->assertOk();
        }
        $refused = trySentence($this->device, $this->story['file'])->assertStatus(429)->assertJsonPath('code', 'rate_limited')->assertJsonPath('in', 'an_hour');
        expect((int) $refused->headers->get('Retry-After'))->toBeGreaterThan(0)->toBeLessThanOrEqual(3600);
        $this->travel(61)->minutes();
    }
    trySentence($this->device, $this->story['file'])->assertStatus(429)->assertJsonPath('in', 'a_day');
    expect(count(triesSent()))->toBe(100);
    trySentence($someone, $theirs)->assertOk();

    $this->travel(20)->hours();
    trySentence($this->device, $this->story['file'])->assertOk();
});

it('keeps no word of it: not in a table, a file, the cache or the log, also when the relay fails', function (Closure $relay): void {
    // Disks of its own: other tests that run beside it keep their files in the same folders.
    foreach (['recordings', 'local', 'public', 'downloads'] as $disk) {
        Fx::fakeDisk($disk);
    }
    $search = MarkerSearch::listen();
    $heard = '';
    Http::fake([TRY_AT => function (Sent $sent) use ($relay, &$heard): mixed {
        $heard .= $sent->body();

        return $relay($sent);
    }]);
    trySentence($this->device, $this->story['file'], 'MARKFACTA1X pays 4,000 riyals.');
    expect($heard)->toContain('MARKFACTA1X')->and($search->find(['MARKFACTA1X']))->toBe([]);
})->with([
    'it answers' => [fn () => Http::response(['answer' => 'card', 'card' => TRY_CARD, 'micro_usd' => 9])],
    'it says the words back' => [fn (Sent $sent) => Http::response($sent->body(), 500)],
    'no connection' => [fn (Sent $sent) => throw new ConnectionException('refused: '.$sent->body())],
]);
