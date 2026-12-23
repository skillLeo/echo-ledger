<?php

declare(strict_types=1);

use App\Exceptions\ApiError;
use App\Models\AssistSession;
use App\Models\AssistTurn;
use App\Models\Client;
use App\Services\CredentialVault;
use App\Services\Usage\AskOnce;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

uses(InteractsWithDeviceApi::class);

require_once __DIR__.'/../Api/Support/client_workspace_helpers.php';
require_once __DIR__.'/../Assist/Support/assist_helpers.php';

/*
 * One answer for one question (since 2.0.0-bg): an Ask sent again by a double tap or an app's retry gets the first
 * answer, for 60 seconds with an Idempotency-Key and 10 seconds without, instead of paying for a second one.
 */

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-12-10 10:00:00', 'UTC'));
    Queue::fake();
    [$this->device, $this->token] = $this->enroll(platform: 'android');
    $this->asToken($this->token);
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    $this->project = Client::factory()->create(['user_id' => $this->device->user_id, 'name' => 'Acme']);
    $this->ai = fakeClientAi();
});

/** How many questions reached the AI. */
function askOnceAsked(object $ai): int
{
    return count(array_filter($ai->calls, fn (array $call): bool => $call[0] === 'ask'));
}

it('answers the same question sent twice once, with the same answer both times', function () {
    clientCall($this, $this->project);
    $uri = "/api/clients/{$this->project->id}/ask";

    $first = $this->postJson($uri, ['question' => 'When do we launch?'])->assertOk()->json();
    $again = $this->postJson($uri, ['question' => '  when do we  LAUNCH? '])->assertOk()->json();

    expect($again)->toBe($first)->and(askOnceAsked($this->ai))->toBe(1);
    // The kept answer is encrypted: neither the answer nor what it quotes is readable where the cache stores it.
    $about = ['project', $this->device->user_id, $this->device->workspace_id, $this->project->id, 'en'];
    $kept = Cache::get(AskOnce::id($about, 'When do we launch?', null).':answer');
    expect($kept)->toBeString()->not->toContain('November')->not->toContain('Launch');
    // One that cannot be read (a changed app key) counts as none: the question is asked again.
    Cache::put(AskOnce::id($about, 'When do we launch?', null).':answer', 'not-encrypted', 10);
    $this->postJson($uri, ['question' => 'When do we launch?'])->assertOk()->assertJsonPath('data.answer', 'Launch is on November 15.');
    expect(askOnceAsked($this->ai))->toBe(2);
    // Another question, or the answer in another language, is a new one.
    $this->postJson($uri, ['question' => 'Who pays for hosting?'])->assertOk();
    $this->postJson($uri, ['question' => 'When do we launch?', 'language' => 'roman_urdu'])->assertOk();
    expect(askOnceAsked($this->ai))->toBe(4);
});

it('keeps an answer for a minute for the same Idempotency-Key, and 10 seconds without one', function () {
    clientCall($this, $this->project);
    $uri = "/api/clients/{$this->project->id}/ask";

    $this->withHeader('Idempotency-Key', 'tap-1')->postJson($uri, ['question' => 'When do we launch?'])->assertOk();
    $this->travel(50)->seconds();
    $this->withHeader('Idempotency-Key', 'tap-1')->postJson($uri, ['question' => 'When do we launch?'])->assertOk();
    expect(askOnceAsked($this->ai))->toBe(1);

    $this->withHeader('Idempotency-Key', 'tap-2')->postJson($uri, ['question' => 'When do we launch?'])->assertOk();
    expect(askOnceAsked($this->ai))->toBe(2);

    $this->flushHeaders();
    $this->asToken($this->token)->postJson($uri, ['question' => 'Who pays for hosting?'])->assertOk();
    $this->travel(11)->seconds();
    $this->postJson($uri, ['question' => 'Who pays for hosting?'])->assertOk();
    expect(askOnceAsked($this->ai))->toBe(4);
});

it('answers an Ask about a recording, across recordings and about a call once', function () {
    $call = clientCall($this, $this->project);

    foreach (["/api/sessions/{$call->id}/ask", '/api/ask'] as $uri) {
        $this->postJson($uri, ['question' => 'When do we launch?'])->assertOk();
        $this->postJson($uri, ['question' => 'When do we launch?'])->assertOk();
    }
    expect(askOnceAsked($this->ai))->toBe(2);

    assistRelaySetUp();
    $assist = fakeAssistAskAi();
    $person = assistPerson('pro');
    $session = AssistSession::query()->withoutGlobalScopes()->create(['workspace_id' => $person->workspace_id, 'user_id' => $person->user_id, 'device_id' => $person->id,
        'mode' => 'fast', 'plan' => 'pro', 'practice' => true, 'platform' => 'android', 'status' => 'ended', 'started_at' => now()->subMinutes(5), 'ended_at' => now(), 'summary' => 'Salary talk.']);
    AssistTurn::query()->create(['assist_session_id' => $session->id, 'client_ref' => 'q', 'channel' => 'other', 'start_ms' => 61000, 'end_ms' => 63000, 'text' => 'What salary do you expect?', 'is_question' => true]);
    $this->asToken(Fx::token($person));
    $first = $this->postJson("/api/assist/sessions/{$session->id}/ask", ['question' => 'What salary did I ask for?'])->assertOk()->json();
    $again = $this->postJson("/api/assist/sessions/{$session->id}/ask", ['question' => 'What salary did I ask for?'])->assertOk()->json();

    expect($again)->toBe($first)->and($assist->inputs)->toHaveCount(1);
});

it('says the question is still being answered while the first one is, and asks again after a failure', function () {
    $about = ['project', 1, 1, 'p1', 'en'];

    $inner = null;
    AskOnce::answer($about, 'When?', null, function () use ($about, &$inner): array {
        try {
            AskOnce::answer($about, 'When?', null, fn (): array => ['answer' => 'second']);
        } catch (ApiError $e) {
            $inner = [$e->getStatusCode(), $e->apiCode(), $e->getMessage()];
        }

        return ['answer' => 'first'];
    });
    expect($inner)->toBe([409, 'ask_in_progress', AskOnce::IN_PROGRESS]);

    $tries = 0;
    try {
        AskOnce::answer($about, 'Who?', null, function () use (&$tries): array {
            $tries++;

            throw new ApiError(502, 'provider_error', 'The AI could not answer right now.');
        });
    } catch (ApiError $e) {
        expect($e->apiCode())->toBe('provider_error');
    }
    expect(AskOnce::answer($about, 'Who?', null, function () use (&$tries): array {
        $tries++;

        return ['answer' => 'now'];
    }))->toBe(['answer' => 'now'])->and($tries)->toBe(2);
});

it('never gives one person\'s answer to another', function () {
    $mine = AskOnce::answer(['project', 1, 1, 'p1', 'en'], 'When?', null, fn (): array => ['answer' => 'mine']);
    $theirs = AskOnce::answer(['project', 2, 1, 'p1', 'en'], 'When?', null, fn (): array => ['answer' => 'theirs']);

    expect([$mine, $theirs])->toBe([['answer' => 'mine'], ['answer' => 'theirs']]);
});
