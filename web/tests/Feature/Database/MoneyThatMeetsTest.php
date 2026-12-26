<?php

declare(strict_types=1);

use App\Exceptions\ApiError;
use App\Models\CaptureSession;
use App\Models\MadadCall;
use App\Models\UsageLedgerEntry;
use App\Services\ClientAi\ClaudeClientAi;
use App\Services\CredentialVault;
use App\Services\InterfaceFlags;
use App\Services\Madad\CallTicket;
use App\Services\Madad\Reading\FactModel;
use App\Services\Madad\Reading\NotRead;
use App\Services\Madad\Reading\Paying;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/meeting_saves.php';
require_once dirname(__DIR__).'/Assist/Support/assist_helpers.php';
require_once dirname(__DIR__).'/Madad/Support/madad_routes.php';
require_once dirname(__DIR__).'/Madad/Support/reading_world.php';
require_once dirname(__DIR__).'/Madad/Support/sentence_world.php';
require_once dirname(__DIR__).'/Madad/Support/spending.php';
require_once dirname(__DIR__).'/Madad/Support/call_tickets.php';

/*
| The reading of a call and a ticket for it, or two readings, want the same cents at the same moment: the second one waits until
| the first one is booked, and then sees it. On MariaDB the second one has a connection of its own.
*/

beforeEach(function (): void {
    nobodyIsReached();
    saveForEverybody($this);
    config(['madad.open' => true]);
    app(InterfaceFlags::class)->set(InterfaceFlags::MD_PEOPLE, true, 0, [], [], 'everyone');
    app(CredentialVault::class)->put('anthropic', 'api_key', 'pretend-key-for-the-server');
    app()->instance(FactModel::class, $this->model = new ReadCallJobModel);
    Queue::fake();
    $this->freezeSecond();
    $this->w = readJobCall(readJobFile());
    $this->device = Fx::device($this->w['user'], ['workspace_id' => $this->w['client']->workspace_id]);
    assistRelaySetUp();
    callTicketsSetUp();
    callChecksFor($this->device);
    spendPlan($this->w['user'], (int) $this->w['client']->workspace_id, 'pro');
    // The call goes on: its other device came back, while a part of it is read.
    $this->w['session']->forceFill(['device_id' => $this->device->id, 'status' => 'recording', 'ended_at' => null])->saveQuietly();
});

afterEach(function (): void {
    everybodyIsReached();
    putBackWhatWasThere($this);
});

/** The call's money is counted, and nothing is booked yet. Before the lock the reading counts its own questions too: that is another query. */
const COUNTED_UNDER_THE_LOCK = '/^select sum\(cost_usd\) as aggregate from usage_ledger\w* where .*capture_session_id/';

/** A question about the call that costs [$cents]; false when it does not leave. */
function meetAsk(array $w, int $cents): bool
{
    [$in] = ClaudeClientAi::price(ClaudeClientAi::MODEL, 1000);
    $tokens = ['input_tokens' => (int) round($cents * 10_000 / $in), 'output_tokens' => 0, 'model' => ClaudeClientAi::MODEL];
    try {
        app(Paying::class)->of($w['client'], 'call_facts', $w['session']->id)($tokens, static fn (): array => $tokens);
    } catch (NotRead) {
        return false;
    }

    return true;
}

/**
 * The query at which [$do] has to wait for us; null when it goes through. Waiting is not enough: who waits only when it writes
 * has counted already, without what we book.
 */
function meetWaitsAt(Closure $do): ?string
{
    try {
        $do();
    } catch (QueryException $e) {
        return ($e->errorInfo[1] ?? null) === 1205 ? plainSql($e->getSql()) : throw $e;
    }

    return null;
}

/** All that the call cost and what its ticket may still spend, in cents. */
function meetAll(CaptureSession $call): int
{
    return (int) round(100 * (float) UsageLedgerEntry::query()->withoutGlobalScopes()->where('capture_session_id', $call->id)->sum('cost_usd')) + (int) MadadCall::acrossPeople()->find($call->id)?->held_cents;
}

it('lets a ticket wait while a reading of the same call is booked, so that both together never cost more than one call may', function (): void {
    $waited = null;
    $met = meanwhile(COUNTED_UNDER_THE_LOCK, function () use (&$waited): void {
        $waited = meetWaitsAt(fn () => app(CallTicket::class)->for($this->device, $this->w['session']->id));
    });
    expect(meetAsk($this->w, 100))->toBeTrue()->and($met())->toBe(1)->and($waited)->toMatch('/^select .* from users .* for update$/');

    $cents = callClaims(app(CallTicket::class)->for($this->device, $this->w['session']->id)['token'])['cents'];
    expect($cents)->toBe(50)->and(meetAll($this->w['session']))->toBe(150);
})->skip(fn () => ! locksRows(), 'Only MariaDB and MySQL lock rows.');

it('lets the second of two readings wait, and then says no to it', function (): void {
    $waited = null;
    $met = meanwhile(COUNTED_UNDER_THE_LOCK, function () use (&$waited): void {
        $waited = meetWaitsAt(fn () => meetAsk($this->w, 100));
    });
    expect(meetAsk($this->w, 100))->toBeTrue()->and($met())->toBe(1)->and($waited)->toMatch('/^select .* from (workspaces|users) .* for update$/')
        ->and(meetAsk($this->w, 100))->toBeFalse()->and(meetAll($this->w['session']))->toBe(100);
})->skip(fn () => ! locksRows(), 'Only MariaDB and MySQL lock rows.');

it('gives a reading only what the ticket of the same call left', function (): void {
    $given = callClaims(app(CallTicket::class)->for($this->device, $this->w['session']->id)['token'])['cents'];

    expect($given)->toBe(65)->and(meetAsk($this->w, 86))->toBeFalse()->and(meetAsk($this->w, 85))->toBeTrue()->and(meetAll($this->w['session']))->toBe(150);
    expect(fn () => app(CallTicket::class)->for($this->device, $this->w['session']->id))->not->toThrow(ApiError::class);
});
