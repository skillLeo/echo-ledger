<?php

declare(strict_types=1);

use App\Models\UsageLedgerEntry;
use App\Services\Assist\Http\Ai\AnthropicModels;
use App\Services\Assist\Http\Ai\ModelFailure;
use App\Services\Assist\Http\Ai\ModelRequest;
use App\Services\Assist\Http\Prompt\Prompt;
use App\Services\CredentialVault;
use App\Services\Madad\Facts\Line;
use App\Services\Madad\Reading\ClaudeFactModel;
use App\Services\Madad\Reading\NotRead;
use App\Services\Madad\Reading\Paying;
use App\Services\Madad\Voice\ClaudeVoiceModel;
use App\Services\Usage\Deadline;
use App\Services\Usage\PaidCall;
use Illuminate\Support\Sleep;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;
use Tests\Support\PretendAi\PretendAi;

uses(InteractsWithDeviceApi::class);

require_once dirname(__DIR__).'/Madad/Support/reading_on.php';
require_once dirname(__DIR__).'/Madad/Support/page_world.php';

/*
 * A question to Claude whose answer is read while it is written ends at its limit, also when no answer begins or when it stops
 * in the middle. Each class that asks so sends its real question to a company on this computer that hangs (PretendAi).
 */

beforeEach(function () {
    [$this->device] = $this->enroll(platform: 'android');
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    readingOn();
    Sleep::fake();
    $this->ai = null;
});

afterEach(function () {
    $this->ai?->stop();
});

/**
 * Every question of every class that asks Claude: the class, how many seconds of a Deadline it gets here (null: the question
 * brings its own limit of one second), what a lost one is booked as by the class itself (null: whoever asks books it), and the question.
 *
 * @return array<string, array{class-string, float|null, string|null, Closure}>
 */
function questionsToClaude(): array
{
    $second = static fn (array $worst, Closure $call): array => $call(1000);

    return [
        'the facts of a call' => [ClaudeFactModel::class, null, Paying::STEP, fn (ClaudeFactModel $ai) => $ai->read('call', [new Line('L1', 'The website is five thousand riyals.', 'me')], [], $second)],
        'what somebody says to a page' => [ClaudeVoiceModel::class, null, Paying::STEP, function (ClaudeVoiceModel $ai) use ($second): array {
            $w = pageWorld();

            return $ai->point($w['door']->page($w['page']), 'james', 'The price should be 4,500.', 'en', $second);
        }],
        'an answer in a live call' => [AnthropicModels::class, null, null, fn (AnthropicModels $ai) => iterator_to_array($ai->stream(
            new ModelRequest('claude-haiku-5-5', 'anthropic', new Prompt([['role' => 'user', 'kind' => 'now', 'text' => 'Hi', 'tokens' => 1, 'cache' => false]]), 10, [], 1.0, 1.0)), false)],
    ];
}

/**
 * Asks [$question] of [$place], which [$test]'s person pays for.
 *
 * @return array{float, Throwable|null} how many seconds it took, and how it ended
 */
function askedOfClaude(object $test, string $place, ?float $within, Closure $question): array
{
    $ask = fn (): mixed => PaidCall::forPayer($test->device->user_id, $test->device->workspace_id, null, null, fn (): mixed => $question(app($place)));
    $error = null;
    $began = microtime(true);
    try {
        $within === null ? $ask() : Deadline::within($within, $ask);
    } catch (Throwable $e) {
        $error = $e;
    }

    return [microtime(true) - $began, $error];
}

/** Whether [$e] tells whoever asked that nobody answered, and that it may have been paid for. */
function saysLost(?Throwable $e): bool
{
    return match (true) {
        $e instanceof NotRead => $e->asked && $e->later && $e->why === 'busy',
        $e instanceof ModelFailure => in_array($e->reason, [ModelFailure::UNAVAILABLE, ModelFailure::TIMEOUT], true),
        default => false,
    };
}

dataset('questions to Claude', questionsToClaude(...));

it('ends at its limit when the company never answers, asks once, and is counted as lost', function (string $place, ?float $within, ?string $booked, Closure $question) {
    $this->ai = (new PretendAi)->start('hangs');

    [$took, $error] = askedOfClaude($this, $place, $within, $question);

    expect($took)->toBeGreaterThan(0.5)->toBeLessThan(4.0)
        ->and(saysLost($error))->toBeTrue($error === null ? 'no error' : $error::class.': '.$error->getMessage())
        ->and($this->ai->asked())->toHaveCount(1)
        ->and(UsageLedgerEntry::query()->withoutGlobalScopes()->where('report_id', 'like', 'lost/%')->pluck('use_case')->all())->toBe($booked === null ? [] : [$booked]);
})->with('questions to Claude');

it('ends at its limit when the answer stops in the middle', function (string $question, string $error, string $why) {
    $this->ai = (new PretendAi)->start('stops');
    [$place, $within, , $asks] = questionsToClaude()[$question];

    [$took, $ended] = askedOfClaude($this, $place, $within, $asks);

    expect($took)->toBeGreaterThan(0.5)->toBeLessThan(4.0)->and($ended)->toBeInstanceOf($error)->and($ended->why ?? $ended->reason)->toBe($why);
})->with([
    'the facts of a call' => ['the facts of a call', NotRead::class, 'time'],
    'what somebody says to a page' => ['what somebody says to a page', NotRead::class, 'time'],
    'an answer in a live call' => ['an answer in a live call', ModelFailure::class, ModelFailure::TIMEOUT],
]);
