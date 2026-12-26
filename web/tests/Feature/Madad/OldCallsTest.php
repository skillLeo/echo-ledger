<?php

declare(strict_types=1);

use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Models\CaptureSession;
use App\Models\ClientFact;
use App\Models\ClientFactSource;
use App\Models\UsageLedgerEntry;
use App\Services\CredentialVault;
use App\Services\InterfaceFlags;
use App\Services\Madad\AiSteps;
use App\Services\Madad\OldCalls;
use App\Services\Madad\Reading\CallReader;
use App\Services\Madad\Reading\FactModel;
use App\Services\Madad\Reading\NotRead;
use App\Services\Madad\Reading\Paying;
use App\Services\Madad\Reading\ReadForFacts;
use App\Services\Madad\Spending;
use App\Services\SettingsRepository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/madad_routes.php';
require_once __DIR__.'/Support/reading_world.php';
require_once __DIR__.'/Support/spending.php';

/*
| Old calls as a source (docs/MADAD_API.md, MM-15c): the price first, the yes to that very sum, how far the reading is, and
| "Which one is you?". Who gets a 404 or a 403 at each address is in MadadRoutesTest. Invented people and words only.
*/

uses(ApiClient::class);

beforeEach(function (): void {
    config(['madad.MM-15c.a_minute' => 300]);
    madadOpen(base_path('routes/madad'));
    app(InterfaceFlags::class)->set(InterfaceFlags::MD_PEOPLE, true, 0, [], [], 'everyone');
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    $this->model = new ReadCallJobModel;
    app()->instance(FactModel::class, $this->model);
    Queue::fake();
    $this->freezeSecond();
});

/**
 * A file with [$months] many calls of half an hour, one a month ago, one two months ago and so on: nobody read them.
 *
 * @param  list<array{0: string, 1: string}>  $said
 */
function oldCallsFile(int $months = 3, array $said = READ_CALL_JOB): array
{
    $w = readJobFile();
    $w['device'] = Fx::device($w['user']);
    $w['calls'] = array_map(fn (int $month): array => oldCall($w, $month, $said), $months === 0 ? [] : range(1, $months));

    return $w;
}

/** @param  list<array{0: string, 1: string}>  $said */
function oldCall(array $w, int $months, array $said = READ_CALL_JOB, int $minutes = 30, array $call = []): array
{
    return readJobShut(fn (): array => readJobCall($w, $said, ['started_at' => now()->subMonths($months), 'ended_at' => now()->subMonths($months)->addMinutes($minutes), 'duration_ms' => $minutes * 60_000, ...$call]));
}

/** READ_CALL_JOB from a recording with one channel, where the person is "A" and nobody knows it. */
function oldCallsTwoVoices(): array
{
    return array_map(fn (array $line): array => [['Me' => 'A', 'Client' => 'B'][$line[0]], $line[1]], READ_CALL_JOB);
}

/** @param  array<string, mixed>|null  $body  null: only look */
function oldCallsAsk(array $w, string $what = '', ?array $body = null, ?object $device = null): TestResponse
{
    $api = test()->api(Fx::token($device ?? $w['device']));
    $uri = "/api/madad/projects/{$w['client']->id}/old-calls{$what}";

    return $body === null ? $api->getJson($uri) : $api->postJson($uri, $body);
}

it('says what the old calls cost, and reads none without a yes to that very sum', function () {
    $w = oldCallsFile();
    oldCallsAsk($w)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
        ->assertJson(['data' => ['price' => ['calls' => 3, 'minutes' => 90, 'usd' => 0.6], 'offer' => ['calls' => 3, 'minutes' => 90, 'usd' => 0.6], 'done' => 0, 'waiting' => 0, 'off' => null]])->assertJsonPath('data.failed', [])->assertJsonPath('data.questions', []);

    foreach ([['calls' => 3, 'usd' => 0.59], ['calls' => 4, 'usd' => 5]] as $wrong) {
        oldCallsAsk($w, '/read', $wrong)->assertConflict()->assertJson(['code' => 'price_changed', 'offer' => ['calls' => 3, 'usd' => 0.6]]);
    }
    foreach ([[], ['calls' => 3], ['usd' => 0.6], ['calls' => 0, 'usd' => 0.6], ['calls' => 3, 'usd' => -1], ['calls' => 'all', 'usd' => 0.6]] as $none) {
        oldCallsAsk($w, '/read', $none)->assertUnprocessable();
    }
    expect(ClientFactSource::query()->count())->toBe(0)->and(readJobRun())->toBe(0);

    oldCallsAsk($w, '/read', ['calls' => 3, 'usd' => 0.6])->assertStatus(202)->assertJson(['data' => ['waiting' => 3, 'offer' => null, 'price' => ['calls' => 0]]]);
    readJobRun();
    expect($this->model->asked)->toBe(3);
    oldCallsAsk($w)->assertJson(['data' => ['done' => 3, 'waiting' => 0, 'offer' => null]]);
});

it('asks again when it costs more by now, and reads nothing until then', function () {
    $w = oldCallsFile();
    oldCallsAsk($w)->assertJson(['data' => ['offer' => ['calls' => 3, 'usd' => 0.6]]]);
    // Somebody moved an hour's call into this file while the page was open.
    oldCall($w, 1, minutes: 60);

    $new = oldCallsAsk($w, '/read', ['calls' => 3, 'usd' => 0.6])->assertConflict()->assertJson(['code' => 'price_changed', 'offer' => ['calls' => 4, 'minutes' => 150, 'usd' => 1.0]])->json('offer');
    readJobRun();
    expect($this->model->asked)->toBe(0);

    oldCallsAsk($w, '/read', ['calls' => $new['calls'], 'usd' => $new['usd']])->assertStatus(202)->assertJson(['data' => ['waiting' => 4]]);
});

it('offers the newest ones that the month\'s credits still pay, and none when they are used up', function () {
    app(SettingsRepository::class)->set('client_ai.monthly_usd', 0.45);
    $w = oldCallsFile();
    oldCallsAsk($w)->assertJson(['data' => ['price' => ['calls' => 3, 'usd' => 0.6], 'offer' => ['calls' => 2, 'usd' => 0.4], 'credits_left_usd' => 0.45]]);
    oldCallsAsk($w, '/read', ['calls' => 3, 'usd' => 0.6])->assertConflict()->assertJson(['code' => 'price_changed', 'offer' => ['calls' => 2]]);
    oldCallsAsk($w, '/read', ['calls' => 2, 'usd' => 0.4])->assertStatus(202);
    readJobRun();
    // The two newest.
    expect(ClientFactSource::query()->orderByDesc('happened_at')->pluck('capture_session_id')->all())->toBe([$w['calls'][0]['session']->id, $w['calls'][1]['session']->id]);

    app(SettingsRepository::class)->set('client_ai.monthly_usd', 0.0);
    $asked = $this->model->asked;
    oldCallsAsk($w)->assertJson(['data' => ['price' => ['calls' => 1], 'offer' => null, 'credits_left_usd' => 0, 'off' => ['code' => 'ai_budget_reached']]]);
    oldCallsAsk($w, '/read', ['calls' => 1, 'usd' => 0.2])->assertForbidden()->assertJson(['code' => 'ai_budget_reached']);
    readJobRun();
    expect($this->model->asked)->toBe($asked)->and(ClientFactSource::query()->count())->toBe(2);
});

it('never takes more at once than a list somebody sees the end of', function () {
    config(['madad.MM-15c.most_calls' => 2]);
    $w = oldCallsFile();
    oldCallsAsk($w)->assertJson(['data' => ['price' => ['calls' => 3], 'offer' => ['calls' => 2, 'usd' => 0.4]]]);
    oldCallsAsk($w, '/read', ['calls' => 3, 'usd' => 0.6])->assertUnprocessable();
});

it('tells how far it is, stops when they say so, and keeps what was read', function () {
    $w = oldCallsFile();
    oldCallsAsk($w, '/read', ['calls' => 3, 'usd' => 0.6])->assertStatus(202);
    readJobRun(1);
    oldCallsAsk($w)->assertJson(['data' => ['done' => 1, 'waiting' => 2, 'offer' => null]]);
    $facts = ClientFact::query()->count();
    expect($facts)->toBeGreaterThan(0);

    oldCallsAsk($w, '/stop', [])->assertOk()->assertJson(['data' => ['done' => 1, 'waiting' => 0, 'price' => ['calls' => 2, 'usd' => 0.4], 'offer' => ['calls' => 2]]])->assertJsonPath('data.failed', []);
    readJobRun();
    expect($this->model->asked)->toBe(1)->and(ClientFact::query()->count())->toBe($facts);

    // And on again, for the price of those that are left.
    oldCallsAsk($w, '/read', ['calls' => 2, 'usd' => 0.4])->assertStatus(202);
    readJobRun();
    expect($this->model->asked)->toBe(3);
});

it('stops an old call too that was written down anew while it waited', function () {
    $w = oldCallsFile(1);
    oldCallsAsk($w, '/read', ['calls' => 1, 'usd' => 0.2])->assertStatus(202);
    $w['calls'][0]['transcript']->update(['kind' => TranscriptKind::Alternate]);
    $w['calls'][0]['session']->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'groq', 'status' => TranscriptStatus::Completed, 'language' => 'en', 'text' => 'x', 'segments' => readJobLines(READ_CALL_JOB), 'completed_at' => now()->subHour()]);
    expect(readJobSource($w['calls'][0])->only(['state', 'reason']))->toBe(['state' => 'waiting', 'reason' => 'asked']);
    oldCallsAsk($w, '/stop', [])->assertJson(['data' => ['waiting' => 0, 'price' => ['calls' => 1]]]);
    readJobRun();
    expect($this->model->asked)->toBe(0);
});

it('finishes the call that is being read when they stop, and does not stop a call that ended just now', function () {
    $w = oldCallsFile(2);
    oldCallsAsk($w, '/read', ['calls' => 2, 'usd' => 0.4])->assertStatus(202);
    $this->model->during = function (int $asked) use ($w): void {
        if ($asked === 1) {
            readJobCall($w);
            oldCallsAsk($w, '/stop', [])->assertOk();
        }
    };
    readJobRun();
    // The first of the two old ones and the new one.
    expect($this->model->asked)->toBe(2)->and(ClientFactSource::query()->where('state', 'read')->count())->toBe(2)
        ->and(ClientFactSource::query()->where('state', 'failed')->sole()->capture_session_id)->toBe($w['calls'][1]['session']->id);
});

it('says in plain words how many could not be read and why, and offers those again', function () {
    $w = oldCallsFile();
    oldCallsAsk($w, '/read', ['calls' => 3, 'usd' => 0.6])->assertStatus(202);
    $this->model->during = fn (int $asked) => throw match ($asked) {
        1 => new NotRead('refused'), 2 => new NotRead('shape'), default => new RuntimeException('five thousand riyals'),
    };
    readJobRun();
    oldCallsAsk($w)->assertJson(['data' => ['done' => 0, 'waiting' => 0, 'price' => ['calls' => 3, 'usd' => 0.6], 'offer' => ['calls' => 3]]])
        ->assertJsonPath('data.failed', fn (array $failed): bool => collect($failed)->pluck('calls', 'why')->all() == ['refused' => 1, 'try_again' => 2]);
});

it('says what a call waits for when the credits end in the middle', function () {
    $w = oldCallsFile();
    oldCallsAsk($w, '/read', ['calls' => 3, 'usd' => 0.6])->assertStatus(202);
    $this->model->during = fn () => app(SettingsRepository::class)->set('client_ai.monthly_usd', 0.0);
    readJobRun();
    expect($this->model->asked)->toBeLessThanOrEqual(2);
    oldCallsAsk($w)->assertJson(['data' => ['done' => 1, 'waiting' => 2, 'waits_for' => 'credits', 'off' => ['code' => 'ai_budget_reached']]]);
});

it('reads once and pays once when two devices say yes', function () {
    $w = oldCallsFile();
    $other = Fx::device($w['user']);
    foreach ([$w['device'], $other, $w['device']] as $device) {
        oldCallsAsk($w, '/read', ['calls' => 3, 'usd' => 0.6], $device)->assertStatus(202)->assertJson(['data' => ['waiting' => 3]]);
    }
    readJobRun();
    expect($this->model->asked)->toBe(3)->and(UsageLedgerEntry::query()->withoutGlobalScopes()->where('use_case', 'client_call_facts')->count())->toBe(3);
});

it('does not lose a yes because a call ended just now', function () {
    $w = oldCallsFile();
    readJobCall($w);
    oldCallsAsk($w)->assertJson(['data' => ['waiting' => 1, 'asked' => false, 'offer' => ['calls' => 3, 'usd' => 0.6]]]);
    oldCallsAsk($w, '/read', ['calls' => 3, 'usd' => 0.6])->assertStatus(202)->assertJson(['data' => ['waiting' => 4, 'asked' => true, 'offer' => null]]);
    readJobRun();
    expect($this->model->asked)->toBe(4);
});

it('never says that a new call was asked for, and does not stop it, also when nothing can be offered', function () {
    $w = oldCallsFile(2);
    $new = readJobCall($w);
    app(SettingsRepository::class)->set('client_ai.monthly_usd', 0.0);
    readJobRun();
    // The new one waits for money by now, as the old ones would.
    expect(readJobSource($new)->only(['state', 'reason']))->toBe(['state' => 'waiting', 'reason' => 'money']);
    app(SettingsRepository::class)->set('client_ai.monthly_usd', 0.01);
    oldCallsAsk($w)->assertJson(['data' => ['waiting' => 1, 'asked' => false, 'offer' => null, 'price' => ['calls' => 2]]]);
    oldCallsAsk($w, '/stop', [])->assertJson(['data' => ['waiting' => 1]]);
    expect(readJobSource($new)->state)->toBe('waiting');

    app(SettingsRepository::class)->set('client_ai.monthly_usd', 5);
    oldCallsAsk($w, '/read', ['calls' => 2, 'usd' => 0.4])->assertStatus(202);
    app(SettingsRepository::class)->set('client_ai.monthly_usd', 0.01);
    ClientFactSource::query()->where('reason', 'asked')->update(['reason' => 'money']);
    // The old ones wait for money too: they were asked for, and stop.
    oldCallsAsk($w)->assertJson(['data' => ['waiting' => 3, 'asked' => true]]);
    oldCallsAsk($w, '/stop', [])->assertJson(['data' => ['waiting' => 1, 'asked' => false]]);
    expect(readJobSource($new)->state)->toBe('waiting');
});

it('takes no second yes while the first one is still being written down', function () {
    config(['madad.MM-15c.wait_seconds' => 0]);
    $w = oldCallsFile();
    $first = Cache::lock('madad-old-calls:'.$w['client']->id, 30);
    $first->get();
    oldCallsAsk($w, '/read', ['calls' => 3, 'usd' => 0.6])->assertConflict()->assertJson(['code' => 'busy']);
    expect(ClientFactSource::query()->count())->toBe(0);
    $first->release();
    oldCallsAsk($w, '/read', ['calls' => 3, 'usd' => 0.6])->assertStatus(202);
});

it('reads nothing while the notes are off, without a key, before anything can read, or while the reading is switched off', function (Closure $off, int $status, string $code) {
    $w = oldCallsFile();
    $off($w);
    oldCallsAsk($w)->assertOk()->assertJson(['data' => ['offer' => null, 'off' => ['code' => $code]]]);
    oldCallsAsk($w, '/read', ['calls' => 3, 'usd' => 0.6])->assertStatus($status)->assertJson(['code' => $code]);
    readJobRun();
    expect($this->model->asked)->toBe(0)->and(ClientFactSource::query()->count())->toBe(0);
})->with([
    'the file' => [fn (array $w) => $w['client']->update(['ai_notes' => false]), 409, 'ai_notes_off'],
    'no key' => [fn (array $w) => app(CredentialVault::class)->put('anthropic', 'api_key', ''), 409, 'ai_unavailable'],
    'no model' => [fn (array $w) => app()->offsetUnset(FactModel::class), 409, 'ai_unavailable'],
    // Admin > AI in calls. The page showed a price here, and its button did nothing and said nothing.
    'the switch of the reading' => [fn (array $w) => app(AiSteps::class)->set(Paying::STEP, false, 60_000, 5, 50, (int) $w['user']->id), 409, 'ai_unavailable'],
]);

it('reads nothing more of a file that went, or once Madad is shut', function (Closure $gone) {
    $w = oldCallsFile();
    oldCallsAsk($w, '/read', ['calls' => 3, 'usd' => 0.6])->assertStatus(202);
    $gone($w);
    readJobRun();
    expect($this->model->asked)->toBe(0);
    oldCallsAsk($w)->assertNotFound();
})->with([
    'the file' => [fn (array $w) => $w['client']->delete()],
    'the door' => [fn (array $w) => config(['madad.open' => false])],
    'the switch' => [fn (array $w) => app(InterfaceFlags::class)->set(InterfaceFlags::MD_PEOPLE, false, 0, [], [], 'off')],
]);

it('leaves out what was uploaded, and says how many', function () {
    $w = oldCallsFile(1);
    oldCall($w, 2, call: ['origin' => CaptureSession::ORIGIN_IMPORTED]);
    oldCallsAsk($w)->assertJson(['data' => ['price' => ['calls' => 1], 'left_out' => 1]]);
});

it('asks which voice is the person while the call still waits, so it is read and paid once', function () {
    $w = oldCallsFile(1, oldCallsTwoVoices());
    $question = oldCallsAsk($w, '/read', ['calls' => 1, 'usd' => 0.2])->assertStatus(202)->json('data.questions.0');
    expect($question)->toMatchArray(['recording_id' => $w['calls'][0]['session']->id, 'usd' => 0])
        ->and(array_column($question['voices'], 'voice'))->toBe(['A', 'B'])
        ->and(array_column($question['voices'][0]['lines'], 'text'))->toBe(['The website is five thousand riyals.', 'The app is three thousand riyals.'])
        ->and($question['voices'][1]['lines'][0])->toMatchArray(['text' => 'Okay, agreed.', 'at_ms' => 10_000]);

    oldCallsAsk($w, '/voice', ['recording_id' => $question['recording_id'], 'voice' => 'A'])->assertOk()->assertJson(['data' => ['waiting' => 1]])->assertJsonPath('data.questions', []);
    readJobRun();
    expect($this->model->asked)->toBe(1)->and(ClientFact::query()->where('status', 'accepted')->sole()->said_by)->toBe('me');
});

it('takes nothing for agreed before the answer, and says what reading it once more costs', function () {
    // A promise is kept without knowing who made it; an offer and a yes to it are not.
    $w = oldCallsFile(1, [...oldCallsTwoVoices(), ['A', 'I will send the contract.']]);
    $id = $w['calls'][0]['session']->id;
    oldCallsAsk($w, '/read', ['calls' => 1, 'usd' => 0.2])->assertStatus(202);
    readJobRun();
    expect(ClientFact::query()->where('status', 'accepted')->count())->toBe(0)->and(ClientFact::query()->pluck('kind')->all())->toBe(['promise']);
    oldCallsAsk($w)->assertJson(['data' => ['done' => 1, 'questions' => [['recording_id' => $id, 'usd' => 0.2]]]]);

    foreach ([[], ['usd' => 0.19]] as $less) {
        oldCallsAsk($w, '/voice', ['recording_id' => $id, 'voice' => 'A', ...$less])->assertConflict()->assertJson(['code' => 'price_changed']);
    }
    readJobRun();
    expect($this->model->asked)->toBe(1);

    oldCallsAsk($w, '/voice', ['recording_id' => $id, 'voice' => 'A', 'usd' => 0.2])->assertOk()->assertJson(['data' => ['waiting' => 1]])->assertJsonPath('data.questions', []);
    // The same answer from another device changes nothing and costs nothing.
    oldCallsAsk($w, '/voice', ['recording_id' => $id, 'voice' => 'A', 'usd' => 0.2], Fx::device($w['user']))->assertOk();
    readJobRun();
    expect($this->model->asked)->toBe(2)->and(ClientFact::query()->where('status', 'accepted')->sole()->said_by)->toBe('me');
});

it('lets a long call that is read in part go on after a stop, and begins it anew only for its price', function () {
    $w = oldCallsFile(1, [...oldCallsTwoVoices(), ...array_fill(0, CallReader::PART, ['B', 'Good.'])]);
    $id = $w['calls'][0]['session']->id;
    oldCallsAsk($w, '/read', ['calls' => 1, 'usd' => 0.2])->assertStatus(202);
    $this->model->during = fn () => app(SettingsRepository::class)->set('client_ai.monthly_usd', 0.0);
    readJobRun();
    expect(readJobSource($w['calls'][0])->only(['state', 'reason', 'parts']))->toBe(['state' => 'waiting', 'reason' => 'money', 'parts' => 1]);

    // Its first part is paid: the rest of it is read too, or that money would be lost.
    oldCallsAsk($w, '/stop', [])->assertJson(['data' => ['waiting' => 1, 'asked' => false]]);
    app(SettingsRepository::class)->set('client_ai.monthly_usd', 5);
    oldCallsAsk($w, '/voice', ['recording_id' => $id, 'voice' => 'A'])->assertConflict()->assertJson(['code' => 'price_changed']);
    $this->model->during = null;
    $this->travel(1)->hours();
    app(ReadForFacts::class)->nightly();
    readJobRun();
    expect($this->model->lines)->toBe([CallReader::PART, CallReader::COMMON + 4])->and(readJobSource($w['calls'][0])->only(['state', 'reason']))->toBe(['state' => 'read', 'reason' => 'who']);
});

it('takes "Not sure" for an answer: nobody said yes, nothing is paid, and it is not asked again', function () {
    $w = oldCallsFile(1, oldCallsTwoVoices());
    oldCallsAsk($w, '/read', ['calls' => 1, 'usd' => 0.2])->assertStatus(202);
    readJobRun();
    oldCallsAsk($w, '/voice', ['recording_id' => $w['calls'][0]['session']->id, 'voice' => null])->assertOk()->assertJson(['data' => ['waiting' => 0, 'done' => 1]])->assertJsonPath('data.questions', []);
    readJobRun();
    expect($this->model->asked)->toBe(1)->and(ClientFact::query()->where('status', 'accepted')->count())->toBe(0);
});

it('keeps "Not sure" for a call that still waits, also after its words were corrected, and lets them change their mind for a price', function () {
    $w = oldCallsFile(1, oldCallsTwoVoices());
    $id = $w['calls'][0]['session']->id;
    oldCallsAsk($w, '/read', ['calls' => 1, 'usd' => 0.2])->assertStatus(202);
    oldCallsAsk($w, '/voice', ['recording_id' => $id, 'voice' => null])->assertOk()->assertJson(['data' => ['waiting' => 1]])->assertJsonPath('data.questions', []);
    readJobRun();
    oldCallsAsk($w)->assertJson(['data' => ['done' => 1]])->assertJsonPath('data.questions', []);
    $w['calls'][0]['transcript']->update(['segments' => readJobLines([...oldCallsTwoVoices(), ['A', 'Goodbye then.']])]);
    readJobRun();
    oldCallsAsk($w)->assertJson(['data' => ['done' => 1]])->assertJsonPath('data.questions', []);
    expect($this->model->asked)->toBe(1)->and(ClientFact::query()->where('status', 'accepted')->count())->toBe(0);

    // Reading it once more costs, also for somebody who said "Not sure" or the other voice before.
    foreach (['A', 'B'] as $n => $voice) {
        oldCallsAsk($w, '/voice', ['recording_id' => $id, 'voice' => $voice])->assertConflict()->assertJson(['code' => 'price_changed']);
        oldCallsAsk($w, '/voice', ['recording_id' => $id, 'voice' => $voice, 'usd' => 0.2])->assertOk();
        readJobRun();
        expect($this->model->asked)->toBe($n + 2);
    }
});

it('takes no answer about another recording, another voice, or a call that is being read', function () {
    $w = oldCallsFile(1, oldCallsTwoVoices());
    $id = $w['calls'][0]['session']->id;
    $strange = oldCallsFile(1, oldCallsTwoVoices());
    // Nobody asked for it yet.
    oldCallsAsk($w, '/voice', ['recording_id' => $id, 'voice' => 'A', 'usd' => 5])->assertUnprocessable();
    oldCallsAsk($w, '/read', ['calls' => 1, 'usd' => 0.2])->assertStatus(202);
    oldCallsAsk($w, '/voice', ['recording_id' => $strange['calls'][0]['session']->id, 'voice' => 'A'])->assertNotFound();
    oldCallsAsk($w, '/voice', ['recording_id' => $id, 'voice' => 'C'])->assertUnprocessable()->assertJson(['code' => 'no_such_voice']);
    oldCallsAsk($w, '/voice', ['recording_id' => $id])->assertUnprocessable();
    $this->model->during = fn () => oldCallsAsk($w, '/voice', ['recording_id' => $id, 'voice' => 'A'])->assertConflict()->assertJson(['code' => 'being_read']);
    readJobRun();
    expect($this->model->asked)->toBe(1)->and(readJobSource($w['calls'][0])->my_speaker)->toBeNull();
});

it('asks about a few recordings at once, with lines a person knows a voice by', function () {
    config(['madad.MM-15c.questions' => 2]);
    $long = str_repeat('We talked about the new office and the garden. ', 8);
    $w = oldCallsFile(3, [['A', 'Hello.'], ['B', 'Yes.'], ['A', 'Good morning, how are you today?'], ['B', 'Fine.'], ['A', $long], ['A', 'I will call you again tomorrow then.']]);
    $questions = oldCallsAsk($w, '/read', ['calls' => 3, 'usd' => 0.6])->assertStatus(202)->json('data.questions');
    expect($questions)->toHaveCount(2)->and(array_column($questions[0]['voices'][0]['lines'], 'text'))->toBe(['Good morning, how are you today?', mb_substr($long, 0, 140).'…'])
        // Without a longer line, what there is.
        ->and(array_column($questions[0]['voices'][1]['lines'], 'text'))->toBe(['Yes.', 'Fine.']);
});

it('writes no word of a call into a log, a job or an error', function () {
    $log = Log::spy();
    $w = oldCallsFile(2, oldCallsTwoVoices());
    $answers = [
        oldCallsAsk($w, '/read', ['calls' => 2, 'usd' => 0.1]), oldCallsAsk($w, '/read', ['calls' => 'thousand']),
        oldCallsAsk($w, '/voice', ['recording_id' => $w['calls'][0]['session']->id, 'voice' => 'C']),
    ];
    foreach ($answers as $answer) {
        expect($answer->status())->toBeGreaterThanOrEqual(400)->and((string) $answer->getContent())->not->toContain('thousand');
    }
    oldCallsAsk($w, '/read', ['calls' => 2, 'usd' => 0.4])->assertStatus(202);
    $this->model->during = fn () => throw new RuntimeException('The website is five thousand riyals.');
    $jobs = serialize(collect(Queue::pushedJobs())->flatten(1)->pluck('job')->all());
    readJobRun();
    expect($jobs)->toContain($w['client']->id)->not->toContain('thousand')->not->toContain($w['client']->name);
    foreach (['debug', 'info', 'notice', 'warning', 'error', 'critical'] as $level) {
        $log->shouldNotHaveReceived($level, fn (...$said): bool => str_contains((string) json_encode($said), 'thousand'));
    }
});

it('opens for the one who made the file and nobody else', function () {
    $w = oldCallsFile(1);
    expect(fn () => OldCalls::of($w['client'], Fx::user())->read(1, 0.2))->not->toThrow(Throwable::class);
    // Asked for by somebody else, nothing waits.
    expect(ClientFactSource::query()->count())->toBe(0);
});

it('offers only what Madad\'s own month holds too, and never says that credits are missing when they are not', function () {
    $w = oldCallsFile();
    spendPlan($w['user'], (int) $w['client']->workspace_id, 'pro');
    $two = ReadForFacts::priceFor(array_slice(array_column(readJobDoor($w)->unreadCalls(), 'ms'), 0, 2))['usd'];
    expect(oldCallsAsk($w)->json('data.offer.calls'))->toBe(3);

    spendBooked($w, 'client_paper_facts', 1000 - (int) round(100 * $two));
    expect(oldCallsAsk($w)->assertJsonPath('data.off', null)->json('data.offer'))->toMatchArray(['calls' => 2, 'usd' => $two]);
    spendBooked($w, 'client_paper_facts', (int) round(100 * $two) - 1);
    oldCallsAsk($w)->assertJsonPath('data.offer', null)->assertJsonPath('data.off', ['code' => 'ai_budget_reached', 'message' => Spending::USED_UP]);
    oldCallsAsk($w, '/read', ['calls' => 1, 'usd' => 0.5])->assertForbidden()->assertJsonPath('code', 'ai_budget_reached');
    expect($this->model->asked)->toBe(0);
});

it('offers no call that is too long for what one call may cost, and says how many there are', function () {
    $w = oldCallsFile(2);
    foreach ([150, 180, 240] as $n => $minutes) {
        $w['calls'][] = oldCall($w, 3 + $n, minutes: $minutes);
    }
    $shown = oldCallsAsk($w)->assertOk()->json('data');
    expect($shown['too_long'])->toBe(2)->and($shown['price'])->toMatchArray(['calls' => 3, 'minutes' => 210])->and($shown['offer'])->toMatchArray(['calls' => 3]);

    // What the calls cost while they ran counts too: the one of 150 minutes had checks for 40 cents.
    spendBooked($w, 'call_checks', 40, $w['calls'][2]['session']);
    $shown = oldCallsAsk($w)->json('data');
    expect($shown['too_long'])->toBe(3)->and($shown['price']['calls'])->toBe(2);
    oldCallsAsk($w, '/read', ['calls' => 2, 'usd' => $shown['offer']['usd']])->assertSuccessful();
    readJobRun();
    expect($this->model->asked)->toBe(2)->and(oldCallsAsk($w)->json('data'))->toMatchArray(['done' => 2, 'too_long' => 3]);
});

it('asks for no answer that would be paid and not reach the end: what was read stays', function (int $minutes, int $cost, bool $asks) {
    $w = oldCallsFile(0);
    // Only a promise is kept without knowing who made it.
    $w['calls'][] = oldCall($w, 2, [...oldCallsTwoVoices(), ['A', 'I will send the contract.']], minutes: $minutes);
    $kept = fn (): array => ClientFact::query()->orderBy('kind')->pluck('kind')->all();
    oldCallsAsk($w, '/read', ['calls' => 1, 'usd' => 1.0])->assertSuccessful();
    readJobRun();
    $call = $w['calls'][0];
    expect($kept())->toBe(['promise'])->and($this->model->asked)->toBe(1);
    spendBooked($w, 'client_call_facts', $cost, $call['session']);

    $answer = ['recording_id' => $call['session']->id, 'voice' => 'A', 'usd' => 1.0];
    expect(oldCallsAsk($w)->json('data.questions'))->toHaveCount($asks ? 1 : 0);
    // A page that still shows the question from before.
    $asks ? oldCallsAsk($w, '/voice', $answer)->assertSuccessful() : oldCallsAsk($w, '/voice', $answer)->assertConflict()->assertJson(['code' => 'too_long']);
    readJobRun();
    expect($this->model->asked)->toBe($asks ? 2 : 1)->and(count($kept()))->toBe($asks ? 3 : 1);
})->with(['75 minutes, read for 49 cents' => [75, 49, true], '90 minutes, read for 58 cents' => [90, 58, false], 'a short one that was dear' => [10, 75, false]]);

it('counts the lines of a call too: one of 150 minutes in which much was said cannot be read to its end', function (int $lines, int $tooLong) {
    $w = oldCallsFile(0);
    oldCall($w, 2, [...READ_CALL_JOB, ...array_fill(0, $lines - count(READ_CALL_JOB), ['Client', 'I see.'])], minutes: 150);

    expect(oldCallsAsk($w)->json('data'))->toMatchArray(['too_long' => $tooLong])->toHaveKey('price.calls', 1 - $tooLong);
})->with([[1800, 0], [2700, 1]]);

it('says of a call that stopped at the limit only that it is too long, also when a word of it was corrected', function () {
    $w = oldCallsFile(1);
    $call = $w['calls'][0];
    spendBooked($w, 'client_call_facts', 149, $call['session']);
    ClientFactSource::query()->create(['client_id' => $w['client']->id, 'source_type' => 'call', 'capture_session_id' => $call['session']->id, 'transcript_id' => $call['transcript']->id, 'state' => 'failed', 'reason' => 'changed']);

    expect(oldCallsAsk($w)->json('data'))->toMatchArray(['failed' => [], 'too_long' => 1, 'offer' => null]);
});
