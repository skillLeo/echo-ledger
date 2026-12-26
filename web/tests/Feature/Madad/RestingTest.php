<?php

declare(strict_types=1);

use App\Models\Client;
use App\Models\ClientFactSource;
use App\Models\UsageLedgerEntry;
use App\Services\ClientAi\ClientWorkspace;
use App\Services\CredentialVault;
use App\Services\InterfaceFlags;
use App\Services\Madad\AiSteps;
use App\Services\Madad\Reading\NotRead;
use App\Services\Madad\Reading\Paying;
use App\Services\Madad\Reading\ReadForFacts;
use App\Services\Usage\AiRest;
use App\Services\Usage\AiResting;
use App\Services\Usage\PaidCall;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Psr\Http\Message\ResponseInterface;

require_once __DIR__.'/Support/reading_world.php';
require_once __DIR__.'/Support/claude_says.php';
require_once __DIR__.'/Support/page_answers.php';

/*
| The AI company takes no request of our account: its credit is used up (App\Services\Usage\AiRest). What Madad asks on the
| server waits then: a finished call or a paper is not "failed", nobody pays, one question of all goes out, and it is read later
| by itself. What happens in a running call is in services/assist-relay/tests/resting.rs; sentences,
| names and a tried sentence are in their own tests. All people and prices are invented.
*/

beforeEach(function (): void {
    config(['madad.open' => true]);
    app(InterfaceFlags::class)->set(InterfaceFlags::MD_PEOPLE, true, 0, [], [], 'everyone');
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    $this->model = (object) ['ran' => new WeakMap];
    readingOn();
    Queue::fake();
    Sleep::fake();
    $this->freezeSecond();
});

/** The company's own words for it. */
function unansweredNoCredit(): ResponseInterface
{
    return new Response(400, ['Content-Type' => 'application/json'], (string) json_encode(['type' => 'error', 'error' => ['type' => 'invalid_request_error',
        'message' => 'Your credit balance is too low to access the Anthropic API. Please go to Plans & Billing to upgrade or purchase credits.']]));
}

/** Good for the call of READ_CALL_JOB and for a paper that says the same. */
function unansweredReads(): ResponseInterface
{
    return claudeAnswer(claudeFacts([['L1', 'The website is five thousand riyals', 'price', 'N1']], ['N1' => 'website']));
}

/** @return array<string, mixed>|null */
function unansweredSource(Client $file, ?string $paper = null): ?array
{
    return ClientFactSource::query()->withoutGlobalScopes()->where('client_id', $file->id)->where('client_file_id', $paper)->first()?->only(['state', 'reason', 'tries']);
}

function unansweredPaid(): int
{
    return UsageLedgerEntry::query()->withoutGlobalScopes()->count();
}

/** The next question may try again. */
function unansweredIsOver(): void
{
    test()->travel(ReadForFacts::BUSY_MINUTES + 1)->minutes();
}

it('lets a finished call wait for as long as it takes, and reads it by itself afterwards, paid once', function (Closure $refusal): void {
    $sent = claudeSays([...array_fill(0, 5, $refusal()), unansweredReads()]);
    $w = readJobCall(readJobFile());
    readJobRun();
    // More often than a call that was really tried is asked again.
    foreach (range(1, 5) as $refused) {
        expect($sent)->toHaveCount($refused)->and(readJobSource($w)->only(['state', 'reason']))->toBe(['state' => 'waiting', 'reason' => 'busy'])->and(readJobSource($w)->tries)->toBe(0)->and(unansweredPaid())->toBe(0);
        // Whoever looks meanwhile sends nothing.
        readJobNext($w);
        expect($sent)->toHaveCount($refused);
        unansweredIsOver();
        readJobRun();
    }
    expect($sent)->toHaveCount(6)->and(readJobSource($w)->only(['state', 'reason']))->toBe(['state' => 'read', 'reason' => null])->and(readJobFacts($w))->toBe(['website-price 5000 offered'])
        ->and(unansweredPaid())->toBe(1)->and(AiRest::open())->toBeNull();
})->with([
    'as it says it today' => [unansweredNoCredit(...)],
    'with the number for it' => [static fn (): ResponseInterface => claudeRefuses(402, 'billing_error')],
]);

it('asks once for the calls of everybody, and says it to us once', function (): void {
    $sent = claudeSays([unansweredNoCredit()]);
    $calls = array_map(static fn (): array => readJobCall(readJobFile()), range(1, 3));
    readJobRun();
    expect($sent)->toHaveCount(1)->and(array_map(static fn (array $w): string => readJobSource($w)->state, $calls))->toBe(['waiting', 'waiting', 'waiting'])->and(unansweredPaid())->toBe(0)
        ->and(AiRest::open()['kind'])->toBe(AiRest::NO_CREDIT);
});

it('lets a paper wait too', function (): void {
    $sent = claudeSays([unansweredNoCredit(), unansweredReads()]);
    $w = readJobFile();
    $paper = app(ClientWorkspace::class)->addInstructions($w['client'], 'The website is five thousand riyals', 'Offer', $w['user']->id);
    readJobRun();
    expect($sent)->toHaveCount(1)->and(array_slice((array) unansweredSource($w['client'], $paper->id), 0, 2))->toBe(['state' => 'waiting', 'reason' => 'busy'])->and(unansweredPaid())->toBe(0);
    unansweredIsOver();
    readJobRun();
    expect($sent)->toHaveCount(2)->and(unansweredSource($w['client'], $paper->id)['state'])->toBe('read')->and(unansweredPaid())->toBe(1);
});

it('does not take the pages of a paper for unreadable', function (): void {
    everyPageHasAPicture();
    AiRest::refused(AiRest::NO_CREDIT);
    $reader = wordReader([]);
    $booked = [];
    try {
        $reader->of(pagePdf(['']), [1], payInto($booked));
        $this->fail('It was read.');
    } catch (NotRead $e) {
        expect([$e->why, $e->later])->toBe(['busy', true]);
    }
    expect($reader->sent)->toBe([]);
});

it('sends nothing of its own while it is known, and goes on by itself', function (): void {
    $ask = static fn (): ?array => app(AiSteps::class)->ask(Paying::STEP, 0, 0.0, 1.0);
    expect($ask())->not->toBeNull();
    AiRest::refused(AiRest::NO_CREDIT);
    expect($ask())->toBeNull();
    $this->travel(AiRest::PAUSE_SECONDS + 1)->seconds();
    expect($ask())->not->toBeNull('one question tries again');
});

it('is asked again by nobody within one question, and is no request that may have been billed', function (): void {
    $asked = 0;
    $send = function () use (&$asked): mixed {
        return PaidCall::send(function () use (&$asked): never {
            $asked++;
            throw new AiResting;
        }, 'client_call_facts', 'claude', 'claude-opus-5-5', [4.0, 20.0], 100, 100);
    };
    expect($send)->toThrow(AiResting::class)->and($asked)->toBe(1)->and(PaidCall::unworked(new AiResting))->toBeTrue()->and(PaidCall::lostOnTheWay(new AiResting))->toBeFalse()->and(unansweredPaid())->toBe(0);
    Sleep::assertNeverSlept();
    // Its words can end on a page or in a log.
    expect(new AiResting()->getMessage())->toBe(AiRest::AI);
});
