<?php

declare(strict_types=1);

use App\Enums\DevicePlatform;
use App\Enums\SessionStatus;
use App\Models\CaptureSession;
use App\Models\Device;
use App\Models\MadadCall;
use App\Models\UsageLedgerEntry;
use App\Services\InterfaceFlags;
use App\Services\Madad\CallTicket;
use App\Services\Madad\EngineKeys;
use App\Services\Madad\Engines;
use Illuminate\Support\Str;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| The translator of a call has money of its own beside that of the call (App\Services\Madad\Spending): one sum, and a larger one
| that the relay takes when both sides speak Arabic and Urdu with each other. The person's month holds for both. Nobody has it
| without a model for every line, and then everything is as before.
*/

require_once dirname(__DIR__).'/Assist/Support/assist_helpers.php';
require_once __DIR__.'/Support/madad_routes.php';
require_once __DIR__.'/Support/call_tickets.php';
require_once __DIR__.'/Support/open_engines.php';
require_once __DIR__.'/Support/spending.php';

uses(ApiClient::class);

beforeEach(function (): void {
    $this->freezeSecond();
    assistRelaySetUp();
    madadOpen(base_path('routes/madad'));
    callTicketsSetUp();
    openEngines();
    config([
        'madad.MX-59.translates' => 'claude-sonnet-5-6,gpt-6-luna', 'madad.MX-59.models.gpt-6-luna.privacy_page' => true,
        'madad.MA-04d.engines_not_allowed' => array_values(array_diff((array) config('madad.MA-04d.engines_not_allowed'), ['openai'])),
        // Finished calls are read or not: that is a part of the 150 cents, and not of what is looked at here.
        'madad.MA-04d.after_call_cents' => 0,
    ]);
    app(EngineKeys::class)->saveKey('openai', 'pretend-key-of-openai-for-calls', null);
    app()->forgetInstance(Engines::class);
    app(Engines::class)->set('gpt-6-luna', true, 4000, 1);
    // A computer: no phone has a model for every line yet, and so no money for it.
    $this->device = Fx::device(null, ['platform' => DevicePlatform::Windows]);
    callChecksFor($this->device);
    madadFlag(['gt_captions', 'md_every_line'], true);
});

function purseCall(Device $device): CaptureSession
{
    return Fx::session($device->user, $device, ['status' => SessionStatus::Recording, 'workspace_id' => $device->workspace_id]);
}

/** What the ticket of [$call] says of its money: the call's own, and the translator's. [$langs]: what our side and the other one speak. */
function purseOf(Device $device, CaptureSession $call, array $langs = []): array
{
    callTicketsSetUp();
    $asked = $langs === [] ? [] : ['langs' => ['me' => $langs[0], 'them' => $langs[1]]];
    $claims = callClaims(test()->api(Fx::token($device))->postJson("/api/madad/calls/{$call->id}/ticket", $asked)->assertOk()->json('token'));

    return [$claims['cents'], $claims['translator'] ?? null];
}

/** The relay says what was spent in [$call]: millionths of a dollar for a second ear, and for translations. */
function purseSpent(CaptureSession $call, int $part, int $ear, int $translations, int $luna = 0): void
{
    $row = static fn (string $engine, string $job, int $cost): array => ['language' => 'ar', 'engine' => $engine, 'job' => $job, 'tries' => 1, 'cost_micro_usd' => $cost];
    callQuestion('POST', '/api/internal/madad/calls/numbers', (string) json_encode(['call' => $call->id, 'part' => $part,
        'rows' => [$row('mai-2.5', 'ear2', $ear), $row('claude-sonnet-5-6', 'translation', $translations), $row('gpt-6-luna', 'translation', $luna)]]))->assertOk();
}

/** What is booked of [$call], in cents, by what it was for. */
function purseBooked(CaptureSession $call): array
{
    return UsageLedgerEntry::query()->withoutGlobalScopes()->where('capture_session_id', $call->id)->get()->groupBy('use_case')
        ->map(fn ($rows): float => round(100 * (float) $rows->sum('cost_usd'), 4))->sortKeys()->all();
}

it('gives nobody a second sum without the model for every line, and holds, books and says all as before', function (): void {
    madadFlag('md_every_line', false);
    $call = purseCall($this->device);
    expect(purseOf($this->device, $call))->toBe([150, null])->and(MadadCall::acrossPeople()->sole()->translator_cents)->toBeNull();

    purseSpent($call, 1, 100_000, 200_000);
    expect(purseBooked($call))->toBe([CallTicket::USE_CASE => 30.0])->and(purseOf($this->device, $call))->toBe([120, null]);
});

it('gives a phone no second sum, and the call pays for its translations as before', function (): void {
    $this->device->update(['platform' => DevicePlatform::Android]);
    $call = purseCall($this->device);
    expect(purseOf($this->device, $call))->toBe([150, null])->and(MadadCall::acrossPeople()->sole()->translator_cents)->toBeNull();

    purseSpent($call, 1, 100_000, 200_000);
    expect(purseBooked($call))->toBe([CallTicket::USE_CASE => 30.0])->and(purseOf($this->device, $call))->toBe([120, null]);
});

it('gives the translator its own money, in the two sums the relay chooses from, and the call keeps all of its own', function (): void {
    $call = purseCall($this->device);
    expect(purseOf($this->device, $call))->toBe([150, ['cents' => 60, 'ar_ur' => 120]])
        ->and(MadadCall::acrossPeople()->sole()->only(['held_cents', 'translator_cents', 'live_cents']))->toBe(['held_cents' => 150, 'translator_cents' => 120, 'live_cents' => 150]);

    // Each is booked for itself, and none takes from the other.
    purseSpent($call, 1, 100_000, 450_000, 50_000);
    expect(purseBooked($call))->toBe([CallTicket::USE_CASE => 10.0, CallTicket::TRANSLATOR => 50.0])
        ->and(purseOf($this->device, $call))->toBe([140, ['cents' => 10, 'ar_ur' => 70]]);
    purseSpent($call, 2, 0, 300_000);
    expect(purseOf($this->device, $call))->toBe([140, ['cents' => 0, 'ar_ur' => 40]]);
    purseSpent($call, 3, 0, 500_000);
    expect(purseOf($this->device, $call))->toBe([140, ['cents' => 0, 'ar_ur' => 0]]);
});

// The app asks for one more ticket whenever the languages of a running call change.
it('gives a ticket after a change of language what is left of both sums, and nothing twice', function (): void {
    $call = purseCall($this->device);
    expect(purseOf($this->device, $call, ['en', 'ar']))->toBe([150, ['cents' => 60, 'ar_ur' => 120]]);
    purseSpent($call, 1, 100_000, 280_000, 20_000);

    // Arabic with Urdu now: what was spent with English counts in the larger sum too, however often it is asked.
    foreach ([['ur', 'ar'], ['ur', 'ar'], ['en', 'ar'], ['ur', 'ar']] as $langs) {
        expect(purseOf($this->device, $call, $langs))->toBe([140, ['cents' => 30, 'ar_ur' => 90]]);
    }
    expect(MadadCall::acrossPeople()->sole()->only(['tickets', 'held_cents', 'translator_cents', 'live_cents']))
        ->toBe(['tickets' => 5, 'held_cents' => 140, 'translator_cents' => 90, 'live_cents' => 150]);

    // More than the smaller sum, and then English again: that one does not begin anew.
    purseSpent($call, 2, 0, 400_000);
    expect(purseOf($this->device, $call, ['en', 'ar']))->toBe([140, ['cents' => 0, 'ar_ur' => 50]]);
    purseSpent($call, 3, 0, 500_000);
    expect(purseOf($this->device, $call, ['ur', 'ar']))->toBe([140, ['cents' => 0, 'ar_ur' => 0]])
        ->and(purseBooked($call))->toBe([CallTicket::USE_CASE => 10.0, CallTicket::TRANSLATOR => 120.0]);
});

it('gives a closed language no ticket and forgets nothing: what was spent counts when the call goes on in an open one', function (): void {
    openForCustomers('en', 'ar', 'ar-en');
    $call = purseCall($this->device);
    purseOf($this->device, $call, ['en', 'ar']);
    purseSpent($call, 1, 0, 300_000);
    $row = static fn (): array => MadadCall::acrossPeople()->sole()->only(['tickets', 'held_cents', 'translator_cents']);
    $before = $row();
    callTicketsSetUp();
    $this->api(Fx::token($this->device))->postJson("/api/madad/calls/{$call->id}/ticket", ['langs' => ['me' => 'ur', 'them' => 'ar']])
        ->assertForbidden()->assertJsonPath('reason', 'language');
    expect($row())->toBe($before);
    // The relay books what was on its way when the language changed.
    purseSpent($call, 2, 0, 50_000);

    expect(purseOf($this->device, $call, ['en', 'ar']))->toBe([150, ['cents' => 25, 'ar_ur' => 85]]);
    openForCustomers('en', 'ar', 'ur', 'ar-en', 'ur-en');
    expect(purseOf($this->device, $call, ['ur', 'ar']))->toBe([150, ['cents' => 25, 'ar_ur' => 85]]);
});

it('counts what was spent before when the translation was switched off in the middle and comes back', function (): void {
    $call = purseCall($this->device);
    purseOf($this->device, $call);
    purseSpent($call, 1, 0, 300_000);
    madadFlag('gt_captions', false);
    expect(purseOf($this->device, $call))->toBe([150, null])->and(MadadCall::acrossPeople()->sole()->translator_cents)->toBe(0);
    madadFlag('gt_captions', true);
    expect(purseOf($this->device, $call))->toBe([150, ['cents' => 30, 'ar_ur' => 90]]);
});

it('gives no ticket after a change of language more than the month has left', function (): void {
    spendPlan($this->device->user, (int) $this->device->workspace_id, 'pro');
    config(['madad.MA-04d.month_cents_all' => ['pro' => 200]]);
    $call = purseCall($this->device);
    expect(purseOf($this->device, $call, ['en', 'ar']))->toBe([150, ['cents' => 50, 'ar_ur' => 50]]);
    purseSpent($call, 1, 0, 200_000);
    expect(purseOf($this->device, $call, ['ur', 'ar']))->toBe([150, ['cents' => 30, 'ar_ur' => 30]]);
    purseSpent($call, 2, 1_000_000, 100_000);
    expect(purseOf($this->device, $call, ['en', 'ar']))->toBe([50, ['cents' => 20, 'ar_ur' => 20]])
        ->and(app(CallTicket::class)->left($this->device->user))->toBe(0);
});

it('counts a part that comes twice once, also for the translator', function (): void {
    $call = purseCall($this->device);
    purseOf($this->device, $call);
    purseSpent($call, 1, 10_000, 20_000);
    purseSpent($call, 1, 10_000, 20_000);

    expect(purseBooked($call))->toBe([CallTicket::USE_CASE => 1.0, CallTicket::TRANSLATOR => 2.0]);
});

it('goes on translating when the checks of the call are used up, and says no only when both are', function (): void {
    $call = purseCall($this->device);
    purseOf($this->device, $call);
    purseSpent($call, 1, 1_500_000, 0);
    expect(purseOf($this->device, $call))->toBe([0, ['cents' => 60, 'ar_ur' => 120]]);

    purseSpent($call, 2, 0, 1_200_000);
    callTicketsSetUp();
    $this->api(Fx::token($this->device))->postJson("/api/madad/calls/{$call->id}/ticket")->assertStatus(402)->assertJsonPath('reason', 'call');
});

it('never holds or gives more than the month has left, for two calls at once, and the call comes before its translator', function (): void {
    spendPlan($this->device->user, (int) $this->device->workspace_id, 'pro');
    config(['madad.MA-04d.month_cents_all' => ['pro' => 500]]);
    [$one, $two, $three] = [purseCall($this->device), purseCall($this->device), purseCall($this->device)];

    expect(purseOf($this->device, $one))->toBe([150, ['cents' => 60, 'ar_ur' => 120]])
        // 230 are left: 150 for the call, and what is left then for its translator.
        ->and(purseOf($this->device, $two))->toBe([150, ['cents' => 60, 'ar_ur' => 80]])
        ->and(app(CallTicket::class)->left($this->device->user))->toBe(0);
    callTicketsSetUp();
    $this->api(Fx::token($this->device))->postJson("/api/madad/calls/{$three->id}/ticket")->assertStatus(402)->assertJsonPath('reason', 'held');
    // What a call holds itself does not count against its own next ticket.
    expect(purseOf($this->device, $one))->toBe([150, ['cents' => 60, 'ar_ur' => 120]])->and(purseOf($this->device, $two))->toBe([150, ['cents' => 60, 'ar_ur' => 80]]);

    // All of both is spent: the month is over, and nobody spent more than it had.
    purseSpent($one, 1, 1_500_000, 1_200_000);
    purseSpent($two, 1, 1_500_000, 800_000);
    $all = 100 * (float) UsageLedgerEntry::query()->withoutGlobalScopes()->where('user_id', $this->device->user_id)->sum('cost_usd');
    expect(round($all, 2))->toBe(500.0);
    foreach ([$one, $two, $three] as $call) {
        callTicketsSetUp();
        $this->api(Fx::token($this->device))->postJson("/api/madad/calls/{$call->id}/ticket")->assertStatus(402);
    }
});

it('counts in the month of every plan', function (string $plan): void {
    spendPlan($this->device->user, (int) $this->device->workspace_id, $plan);
    $before = app(CallTicket::class)->left($this->device->user);
    UsageLedgerEntry::query()->create(['workspace_id' => $this->device->workspace_id, 'user_id' => $this->device->user_id, 'source' => 'server', 'report_id' => 'checks/'.Str::ulid(), 'use_case' => CallTicket::TRANSLATOR,
        'provider' => 'anthropic', 'duration_ms' => 0, 'channels' => 1, 'billed_ms' => 0, 'unit_price_usd' => 0, 'cost_usd' => 0.7, 'billable' => true, 'occurred_at' => now()]);

    expect($before - app(CallTicket::class)->left($this->device->user))->toBe(70);
})->with(['pro', 'business', 'free']);

it('keeps the purse of a call that began with one when the model for every line is taken away in the middle', function (): void {
    $call = purseCall($this->device);
    purseOf($this->device, $call);
    app(InterfaceFlags::class)->set('md_every_line', false, 0, [], [], 'off');
    purseSpent($call, 1, 0, 100_000);

    // So what was booked beside the call's money never comes back to it, and the relay pays on from the same purse.
    expect(purseOf($this->device, $call))->toBe([150, ['cents' => 50, 'ar_ur' => 110]])->and(purseBooked($call))->toBe([CallTicket::TRANSLATOR => 10.0]);
});

it('takes both sums from the settings: the one for Arabic and Urdu is never the smaller one, and without the first there is none', function (mixed $cents, mixed $between, ?array $given): void {
    config(['madad.MX-59.purse_cents' => $cents, 'madad.MX-59.purse_cents_ar_ur' => $between]);
    expect(purseOf($this->device, purseCall($this->device))[1])->toBe($given);
})->with([
    'both' => [80, 200, ['cents' => 80, 'ar_ur' => 200]],
    'turned round' => [200, 80, ['cents' => 200, 'ar_ur' => 200]],
    'only the first' => [80, null, ['cents' => 80, 'ar_ur' => 80]],
    // Then no model is asked for every line either.
    'a slip' => [0, 120, null],
]);
