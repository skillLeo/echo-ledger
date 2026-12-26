<?php

declare(strict_types=1);

use App\Exceptions\ApiError;
use App\Models\CaptureSession;
use App\Models\Device;
use App\Models\MadadCall;
use App\Models\UsageLedgerEntry;
use App\Services\ClientAi\ClaudeClientAi;
use App\Services\CredentialVault;
use App\Services\InterfaceFlags;
use App\Services\Madad\AiSteps;
use App\Services\Madad\CallSwitch;
use App\Services\Madad\CallTicket;
use App\Services\Madad\Pack\NameForms;
use App\Services\Madad\Pack\Sentences;
use App\Services\Madad\Reading\FactModel;
use App\Services\Madad\Reading\NotRead;
use App\Services\Madad\Reading\Paying;
use App\Services\Madad\Reading\ReadingCredits;
use App\Services\Madad\Spending;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once dirname(__DIR__).'/Assist/Support/assist_helpers.php';
require_once __DIR__.'/Support/madad_routes.php';
require_once __DIR__.'/Support/reading_world.php';
require_once __DIR__.'/Support/spending.php';
require_once __DIR__.'/Support/call_tickets.php';

/*
| What the AI of one call may cost all together, and Madad's month of one person (App\Services\Madad\Spending): the checks while
| the call runs, its reading after it, papers and sentences. Every cost here is made up, and nobody is asked for money.
*/

beforeEach(function () {
    config(['madad.open' => true]);
    app(InterfaceFlags::class)->set(InterfaceFlags::MD_PEOPLE, true, 0, [], [], 'everyone');
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    $this->model = new ReadCallJobModel;
    app()->instance(FactModel::class, $this->model);
    Queue::fake();
    $this->freezeSecond();
    $this->w = readJobCall(readJobFile());
    spendPlan($this->w['user'], (int) $this->w['client']->workspace_id, 'pro');
});

/** The call had a ticket that gave [$cents] and ended [$minutes] ago. */
function spendTicket(array $w, int $cents, int $minutes = 2): MadadCall
{
    return MadadCall::query()->withoutGlobalScopes()->forceCreate(['capture_session_id' => $w['session']->id, 'workspace_id' => $w['client']->workspace_id, 'user_id' => $w['user']->id, 'tickets' => 1,
        'rights' => ['checks'], 'held_cents' => $cents, 'live_cents' => $cents, 'ticket_ends_at' => now()->subMinutes($minutes)]);
}

/** One question of [$purpose] that costs [$cents] at most and [$costs] in the end. */
function spendAsk(array $w, string $purpose, float $cents, ?float $costs = null, ?Closure $meanwhile = null): void
{
    [$in] = ClaudeClientAi::price(ClaudeClientAi::MODEL, 1000);
    $tokens = static fn (float $cents): int => (int) round($cents * 10_000 / $in);
    app(Paying::class)->of($w['client'], $purpose, $purpose === 'call_facts' ? $w['session']->id : null)(['input_tokens' => $tokens($cents), 'output_tokens' => 0, 'model' => ClaudeClientAi::MODEL], function () use ($meanwhile, $tokens, $cents, $costs): array {
        $meanwhile === null ?: $meanwhile();

        return ['input_tokens' => $tokens($costs ?? $cents), 'output_tokens' => 0, 'model' => ClaudeClientAi::MODEL];
    });
}

/** Why a question does not leave; null when it did. */
function spendWhyNot(Closure $ask): ?string
{
    try {
        $ask();
    } catch (NotRead $e) {
        return $e->why.($e->later ? ' later' : '').($e->asked ? ' asked' : '');
    } catch (ApiError $e) {
        return $e->apiCode();
    }

    return null;
}

function spendOfCall(array $w): float
{
    return round(100 * (float) UsageLedgerEntry::query()->withoutGlobalScopes()->where('capture_session_id', $w['session']->id)->sum('cost_usd'), 2);
}

describe('one call', function (): void {
    it('may cost 150 cents all together, whatever its steps are', function () {
        spendTicket($this->w, 75, minutes: 60 * 25); // more than a day ago: all it spent is reported
        spendBooked($this->w, CallTicket::USE_CASE, 70, $this->w['session']);

        expect(spendWhyNot(fn () => spendAsk($this->w, 'call_facts', 50, 20)))->toBeNull()
            ->and(spendWhyNot(fn () => spendAsk($this->w, 'call_facts', 60.5)))->toBe('limit', '70 and 20 are spent')
            ->and(spendWhyNot(fn () => spendAsk($this->w, 'call_facts', 59.5)))->toBeNull()
            ->and(spendWhyNot(fn () => spendAsk($this->w, 'call_facts', 1)))->toBe('limit')
            ->and(spendOfCall($this->w))->toBeLessThanOrEqual(150.0)->toBeGreaterThan(149.0);
    });

    it('does not cost more when two questions are on their way at once', function () {
        $second = $third = null;
        spendAsk($this->w, 'call_facts', 80, 10, function () use (&$second, &$third): void {
            $second = spendWhyNot(fn () => spendAsk($this->w, 'call_facts', 80));
            $third = spendWhyNot(fn () => spendAsk($this->w, 'call_facts', 60, 5));
        });

        // The first one holds its highest price until its answer is here.
        expect($second)->toBe('limit')->and($third)->toBeNull()->and(spendOfCall($this->w))->toBe(15.0)
            ->and(spendWhyNot(fn () => spendAsk($this->w, 'call_facts', 80)))->toBeNull();
    });

    it('counts what its checks may have cost for as long as nobody has reported it', function () {
        spendTicket($this->w, 75);

        // Nothing is reported yet: the 75 cents of its ticket may be gone.
        expect(spendWhyNot(fn () => spendAsk($this->w, 'call_facts', 80)))->toBe('limit later')->and(spendWhyNot(fn () => spendAsk($this->w, 'call_facts', 74, 0.1)))->toBeNull();
        $this->travel(25)->hours();
        expect(spendWhyNot(fn () => spendAsk($this->w, 'call_facts', 80)))->toBeNull('nobody reports anything after a day');
    });

    it('is read for good, or not at all: one at its limit does not stop the next call of its project', function () {
        spendBooked($this->w, CallTicket::USE_CASE, 150, $this->w['session']);
        $next = readJobCall($this->w, call: ['started_at' => now()->subMinutes(9)]);
        readJobRun();

        expect(readJobSource($this->w)->only(['state', 'reason']))->toBe(['state' => 'failed', 'reason' => 'limit'])
            ->and(readJobSource($next)->only(['state', 'reason']))->toMatchArray(['state' => 'read'])
            // It is not offered for a price again, for nobody could read it.
            ->and(readJobDoor($this->w)->unreadCalls())->toBe([]);
    });

    it('gives its ticket all of it while finished calls are not read, and keeps the part for its reading while they are', function (bool $isRead, int $spent, int $read, ?int $cents) {
        $device = Fx::device();
        assistRelaySetUp();
        callTicketsSetUp();
        callChecksFor($device);
        $isRead ?: app(AiSteps::class)->set(Paying::STEP, false, 290_000, 40, 150, 0);
        $call = CaptureSession::factory()->create(['device_id' => $device->id, 'user_id' => $device->user_id, 'workspace_id' => $device->workspace_id, 'status' => 'recording', 'ended_at' => null, 'duration_ms' => null]);
        $w = ['client' => (object) ['workspace_id' => $device->workspace_id], 'user' => $device->user, 'session' => $call];
        $spent === 0 ?: spendBooked($w, CallTicket::USE_CASE, $spent, $call);
        $read === 0 ?: spendBooked($w, 'client_call_facts', $read, $call);

        try {
            $given = callClaims(app(CallTicket::class)->for($device, $call->id)['token'])['cents'];
        } catch (ApiError $e) {
            expect($e->apiCode())->toBe('budget_exhausted')->and($e->getMessage())->toBe('This call has used up its checks. Captions keep working.');
            $given = null;
        }
        expect($given)->toBe($cents)->and(MadadCall::acrossPeople()->find($call->id)?->live_cents)->toBe($cents === null ? null : $spent + $cents);
    })->with([
        'nothing read' => [false, 0, 0, 150], 'nothing read, some spent' => [false, 149, 0, 1], 'nothing read, all spent' => [false, 150, 0, null],
        'read later' => [true, 0, 0, 75], 'read later, some spent' => [true, 70, 0, 5], 'read later, its part spent' => [true, 75, 0, null],
        'read already, and it goes on' => [true, 10, 100, 40], 'read already, nothing left' => [true, 10, 140, null],
    ]);
});

describe('a month', function (): void {
    it('of Pro counts calls, finished calls, papers and sentences together', function (string $useCase) {
        spendBooked($this->w, $useCase, 600);
        spendBooked($this->w, 'client_ask', 5_000); // the rest of the AI has its own limit
        $left = fn (): int => app(Spending::class)->ofMonth($this->w['user'], (int) $this->w['client']->workspace_id);
        expect($left())->toBe(400);
        spendBooked($this->w, $useCase, 380);

        expect($left())->toBe(20)->and(spendWhyNot(fn () => spendAsk($this->w, 'call_facts', 21)))->toBe('ai_budget_reached')
            ->and(spendWhyNot(fn () => spendAsk($this->w, 'paper_facts', 21)))->toBe('ai_budget_reached')->and(spendWhyNot(fn () => spendAsk($this->w, 'paper_facts', 19)))->toBeNull();
        // Another month begins at nothing.
        $this->travel(32)->days();
        expect($left())->toBe(1000);
    })->with([CallTicket::USE_CASE, 'client_call_facts', 'client_paper_facts', 'client_paper_pages', Sentences::USE_CASE, NameForms::USE_CASE, 'sentence_tries']);

    it('of Pro stops the checks of a call too, with a plain sentence', function () {
        $device = Fx::device();
        assistRelaySetUp();
        callTicketsSetUp();
        callChecksFor($device);
        $call = CaptureSession::factory()->create(['device_id' => $device->id, 'user_id' => $device->user_id, 'workspace_id' => $device->workspace_id, 'status' => 'recording', 'ended_at' => null, 'duration_ms' => null]);
        spendBooked(['client' => (object) ['workspace_id' => $device->workspace_id], 'user' => $device->user], 'client_paper_facts', 1_000);

        expect(fn () => app(CallTicket::class)->for($device, $call->id))->toThrow(ApiError::class, "This month's checks during calls are used up. Captions keep working.")
            ->and($call->refresh()->status->value)->toBe('recording');
    });

    it('of another plan stays as it was: 300 cents, and only calls count', function (string $plan) {
        spendPlan($this->w['user'], (int) $this->w['client']->workspace_id, $plan);
        spendBooked($this->w, 'client_paper_facts', 5_000);
        spendBooked($this->w, CallTicket::USE_CASE, 100);

        expect(app(Spending::class)->ofMonth($this->w['user'], (int) $this->w['client']->workspace_id))->toBe(200)
            ->and(spendWhyNot(fn () => spendAsk($this->w, 'paper_facts', 21, 1)))->toBeNull();
        spendBooked($this->w, CallTicket::USE_CASE, 200);
        expect(spendWhyNot(fn () => spendAsk($this->w, 'paper_facts', 21, 1)))->toBeNull('papers are paid from the credits of the plan alone');
    })->with(['free', 'business']);

    it('counts the money that a call holds which goes on', function () {
        spendBooked($this->w, 'client_paper_facts', 900);
        $device = Device::query()->withoutGlobalScopes()->where('user_id', $this->w['user']->id)->first() ?? Fx::device($this->w['user'], ['workspace_id' => $this->w['client']->workspace_id]);
        $this->w['session']->forceFill(['device_id' => $device->id, 'status' => 'recording', 'ended_at' => null])->saveQuietly();
        spendTicket($this->w, 90);

        expect(spendWhyNot(fn () => spendAsk($this->w, 'paper_facts', 11)))->toBe('ai_budget_reached')->and(spendWhyNot(fn () => spendAsk($this->w, 'paper_facts', 9)))->toBeNull();
    });

    it('lets papers wait for the next one, and says so before a yes', function () {
        $file = $this->w['client'];
        expect(app(ReadingCredits::class)->whyNot($file, 'x')?->getMessage())->toBeNull();
        spendBooked($this->w, 'client_paper_facts', 1_000);
        $why = app(ReadingCredits::class)->whyNot($file, 'x');

        expect($why?->apiCode())->toBe('ai_budget_reached')->and($why?->getMessage())->toBe(Spending::USED_UP)->and(Spending::USED_UP)->not->toMatch('/[0-9$]/');
    });

    it('has no limit for the super admin, and one call has', function () {
        $this->w['user']->forceFill(['is_super_admin' => true])->save();
        spendBooked($this->w, 'client_paper_facts', 5_000);

        expect(spendWhyNot(fn () => spendAsk($this->w, 'paper_facts', 21, 1)))->toBeNull()->and(spendWhyNot(fn () => spendAsk($this->w, 'call_facts', 149, 100)))->toBeNull()
            ->and(spendWhyNot(fn () => spendAsk($this->w, 'call_facts', 60)))->toBe('limit');
    });
});

it('is checked and booked under one lock on the person, after the one on the workspace', function () {
    $asked = [];
    DB::listen(function ($query) use (&$asked): void {
        $asked[] = str_replace(['"', '`'], '', $query->sql);
    });
    spendAsk($this->w, 'call_facts', 10);
    $after = static fn (int $from, string $what): int => array_find_key($asked, static fn (string $sql, int $n): bool => $n > $from && preg_match($what, $sql) === 1) ?? 0;
    $workspace = $after(-1, '/from workspaces where .*id = \?/');
    $person = $after($workspace, '/from users where users\.id = \? .*limit 1/');
    $spent = $after($person, '/sum\(cost_usd\).* from usage_ledger/');
    $booked = $after($spent, '/^insert into usage_ledger/');

    expect($person)->toBeGreaterThan(0)->and($spent)->toBeGreaterThan(0)->and($booked)->toBeGreaterThan(0);
    // SQLite has no such lock: there one writes at a time anyway.
    if (DB::connection()->getDriverName() !== 'sqlite') {
        expect($asked[$person])->toContain('for update');
    }
});

it('has a limit for each step that is no higher than what one call may cost', function () {
    $call = (int) config('madad.MA-04d.ticket_cents');
    expect($call)->toBe(150)->and(config('madad.MA-04d.month_cents'))->toBe(300)->and(config('madad.MA-04d.month_cents_all'))->toBe(['pro' => 1000]);
    foreach (config('madad.MM-14b.asks') as $id => $row) {
        expect($row['most_cents'])->toBeLessThanOrEqual($call, $id);
    }
    // While finished calls are read, the part that is kept for it is enough for its dearest question.
    expect(config('madad.MA-04d.after_call_cents'))->toBeGreaterThanOrEqual(60)->toBeLessThan($call);
});

it('is off with Madad: nothing is asked, and nobody counts', function () {
    app(CallSwitch::class)->set(false, 0);
    expect(spendWhyNot(fn () => spendAsk($this->w, 'call_facts', 1)))->toBe('key later')->and(spendOfCall($this->w))->toBe(0.0);
});
