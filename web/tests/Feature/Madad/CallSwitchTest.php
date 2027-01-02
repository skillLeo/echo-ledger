<?php

declare(strict_types=1);

use App\Enums\SessionStatus;
use App\Exceptions\ApiError;
use App\Models\CaptureSession;
use App\Models\Device;
use App\Models\UsageLedgerEntry;
use App\Services\CredentialVault;
use App\Services\Madad\AiSteps;
use App\Services\Madad\CallSwitch;
use App\Services\Madad\CallTicket;
use App\Services\SettingsRepository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Api\Support\Fixtures;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| The one switch for all of Madad in calls (docs/MADAD_API.md, MM-14d): while it is off no address gives a call anything of
| Madad, a running call is named to the relay, no model is asked, and today's captions and the recording go on.
*/

require_once dirname(__DIR__).'/Assist/Support/assist_helpers.php';
require_once __DIR__.'/Support/madad_routes.php';
require_once __DIR__.'/Support/call_tickets.php';

uses(ApiClient::class, InteractsWithDeviceApi::class);

beforeEach(function (): void {
    $this->freezeSecond();
    assistRelaySetUp();
    madadOpen(base_path('routes/madad'));
    madadFlag(['gt_captions', 'md_window'], true);
    app(CredentialVault::class)->put('soniox', 'api_key', 'ACCOUNT-KEY');
    app(CredentialVault::class)->put('assemblyai', 'api_key', 'aai_secret');
    Http::fake([
        'api.soniox.com/v1/auth/temporary-api-key' => Http::response(['api_key' => 'STREAM-KEY'], 201),
        'streaming.eu.assemblyai.com/v3/token*' => Http::response(['token' => 'aai_tmp'], 200),
    ]);
    callTicketsSetUp();
    $this->device = switchPerson();
    $this->call = switchCall($this->device);
});

/** Somebody with every flag on and [$plan], who is signed in. */
function switchPerson(string $plan = 'pro'): Device
{
    $device = Fx::device();
    $device->forceFill(['app_version' => '2.3.0'])->save();
    callChecksFor($device, CALL_FLAGS, $plan);
    Fx::token($device);

    return $device->refresh();
}

function switchCall(Device $device): CaptureSession
{
    return Fx::session($device->user, $device, ['status' => SessionStatus::Recording, 'workspace_id' => $device->workspace_id, 'title' => 'SECRET-TITLE']);
}

function switchMadad(bool $on): void
{
    app(CallSwitch::class)->set($on, 1);
}

/** The app of [$device] asks for something of the call [$call]: `ticket` for the relay, or `ear1` for the translated streams. */
function switchAsked(string $what, Device $device, CaptureSession|string $call): TestResponse
{
    $body = $what === 'ear1' ? ['sides' => ['me' => ['language' => 'ur', 'into' => 'ar'], 'client' => ['into' => 'ur']], 'reports_all' => true] : [];

    return test()->api(Fx::token($device))->postJson('/api/madad/calls/'.($call instanceof CaptureSession ? $call->id : $call)."/{$what}", $body);
}

/** The relay asks which of [$calls] must stop. */
function switchStops(string ...$calls): TestResponse
{
    return callQuestion('POST', '/api/internal/madad/calls/must-stop', (string) json_encode(['calls' => $calls]))->assertOk();
}

/** The kinds the relay may ask a model for now. */
function switchAsks(): array
{
    return array_keys(callQuestion('GET', '/api/internal/madad/engines')->assertOk()->json('asks'));
}

/** The whole answer while it is off: everybody's switch, no plan in it, and what goes on. */
const SWITCH_REFUSAL = ['message' => 'The translation and the checks are turned off for now, but everything else in your call goes on.', 'code' => 'turned_off', 'feature' => 'madad'];

const SWITCH_ADDRESSES = ['the relay\'s ticket' => ['ticket'], 'the translated streams' => ['ear1']];

it('is off until somebody switches it on, and knows who did it and when', function (): void {
    app(SettingsRepository::class)->set('madad.in_calls', null);
    DB::table('settings')->where('key', 'madad.in_calls')->delete();
    app(SettingsRepository::class)->flush();
    expect(app(CallSwitch::class)->row())->toBe(['on' => false, 'by' => null, 'at' => null])->and(app(CallSwitch::class)->on())->toBeFalse();

    app(CallSwitch::class)->set(true, 7);
    expect(app(CallSwitch::class)->row())->toBe(['on' => true, 'by' => 7, 'at' => now()->toIso8601String()]);
    app(CallSwitch::class)->set(false, 8);
    expect(app(CallSwitch::class)->row())->toBe(['on' => false, 'by' => 8, 'at' => now()->toIso8601String()]);
});

it('gives nothing new while it is off, and says so without a word about the plan, whatever the plan is', function (string $what): void {
    switchAsked($what, $this->device, $this->call)->assertOk();
    $free = switchPerson('free');
    $theirs = switchCall($free);
    switchAsked($what, $free, $theirs)->assertForbidden()->assertJsonPath('code', 'feature_not_in_plan');
    $asked = Http::recorded()->count();

    switchMadad(false);
    // Who pays for it does not read "This is not in your plan", and nobody is offered a plan for what is off.
    switchAsked($what, $this->device, $this->call)->assertForbidden()->assertExactJson(SWITCH_REFUSAL);
    switchAsked($what, $free, $theirs)->assertForbidden()->assertExactJson(SWITCH_REFUSAL);
    expect(Http::recorded()->count())->toBe($asked, 'no company is asked for a key');

    switchMadad(true);
    if ($what === 'ear1') {
        $this->travel(16)->minutes(); // the first streams have ended for certain
        $this->call->forceFill(['created_at' => now()])->save();
    }
    callTicketsSetUp();
    switchAsked($what, $this->device, $this->call)->assertOk();
    switchAsked($what, $free, $theirs)->assertForbidden()->assertJsonPath('code', 'feature_not_in_plan');
})->with(SWITCH_ADDRESSES);

it('says the refusal in Urdu too', function (): void {
    app()->setLocale('ur');
    $said = CallSwitch::refusal()->said();

    expect($said)->not->toBe(SWITCH_REFUSAL['message'])->and(preg_match('/^[\p{Arabic}\s،۔]+$/u', $said))->toBe(1);
});

it('gives the web page that follows a call no ticket either', function (): void {
    $view = fn (): array => app(CallTicket::class)->view($this->device->user, (int) $this->device->workspace_id, $this->call->id);
    expect($view())->toHaveKey('token');

    switchMadad(false);
    expect($view)->toThrow(fn (ApiError $e) => expect([$e->getStatusCode(), $e->apiCode(), $e->getMessage()])->toBe([403, 'turned_off', SWITCH_REFUSAL['message']]));
});

it('writes nothing for a ticket it refuses, so no money is held back', function (): void {
    switchMadad(false);
    switchAsked('ticket', $this->device, $this->call)->assertForbidden();

    expect(DB::table('madad_calls')->count())->toBe(0)->and(app(CallTicket::class)->left($this->device->user))->toBe(1000);
});

it('changes nothing for those who have no flag, and tells nobody about a call of somebody else', function (string $what, int $noFlag): void {
    $stranger = switchPerson();
    $plain = switchPerson();
    callChecksFor($plain, []);
    madadFlag(['gt_captions', 'md_window'], false);
    $own = switchCall($plain);
    $says = fn (): array => [switchAsked($what, $plain, $own)->status(), switchAsked($what, $stranger, $this->call)->status()];
    $before = $says();
    switchMadad(false);

    expect($says())->toBe($before)->and($before)->toBe([$noFlag, 404]);
})->with(['the relay\'s ticket' => ['ticket', 403], 'the translated streams' => ['ear1', 404]]);

it('refuses a call that is only read in the same words, and never speaks of a recording there', function (): void {
    madadFlag('gt_read_only', true);
    $read = (string) $this->api(Fx::token($this->device))->postJson('/api/sessions', ['client_ref' => 'read-only-1', 'keep' => 'nothing'])->assertCreated()->json('session.id');
    switchMadad(false);
    expect(switchAsked('ear1', $this->device, $read)->assertForbidden()->assertJsonPath('feature', 'madad')->json('message'))->not->toContain('record');

    switchMadad(true);
    switchAsked('ear1', $this->device, $read)->assertOk()->assertJsonPath('translate', 'on');
});

it('says of a call that is over what it said before', function (string $what): void {
    $over = Fx::session($this->device->user, $this->device, ['status' => SessionStatus::Uploading, 'workspace_id' => $this->device->workspace_id]);
    switchMadad(false);

    switchAsked($what, $this->device, $over)->assertConflict()->assertJsonPath('code', 'session_not_recording');
})->with(SWITCH_ADDRESSES);

it('asks no model anything while it is off, neither the relay nor this server, and keeps the switch of each kind as it was', function (): void {
    $steps = app(AiSteps::class);
    $steps->set('first_look', true, 1200, 1000, 15, 1);
    $steps->set('before_call', true, 30_000, 10, 20, 1);
    $steps->set('after_call', true, 60_000, 10, 20, 1);
    $ours = fn (): array => array_map(fn (string $id): bool => $steps->ask($id, 0, 0.0, 1.0) !== null, AiSteps::OURS);
    expect(switchAsks())->toBe(['first_look'])->and($ours())->toBe([true, true]);

    switchMadad(false);
    expect(switchAsks())->toBe([])->and($ours())->toBe([false, false])
        ->and(array_map(fn (string $id): bool => $steps->row($id)['on'], ['first_look', ...AiSteps::OURS]))->toBe([true, true, true]);

    switchMadad(true);
    expect(switchAsks())->toBe(['first_look'])->and($ours())->toBe([true, true]);
});

it('stops a job of this server between two questions, also when the switch was changed elsewhere', function (): void {
    app(AiSteps::class)->set('after_call', true, 60_000, 10, 20, 1);
    $steps = app(AiSteps::class);
    expect($steps->ask('after_call', 0, 0.0, 1.0))->not->toBeNull();

    // Another process writes it: this one still has the old value in its hands.
    DB::table('settings')->where('key', 'madad.in_calls')->update(['value' => json_encode(['on' => false, 'by' => 1, 'at' => now()->toIso8601String()])]);
    expect($steps->ask('after_call', 1, 1.0, 1.0))->toBeNull();
});

it('names every running call to the relay as soon as it is off, and none once it is on again', function (): void {
    $other = switchPerson();
    $calls = [$this->call->id, switchCall($other)->id];
    app(CallTicket::class)->for($this->device, $calls[0]);
    app(CallTicket::class)->for($other, $calls[1]);
    switchStops(...$calls)->assertExactJson(['stop' => [], 'without' => []]);

    switchMadad(false);
    $answer = switchStops($calls[1], $calls[0], $calls[1])->assertHeader('Cache-Control', 'no-store, private')->assertExactJson(['stop' => [$calls[1], $calls[0]], 'without' => []]);
    foreach (['SECRET-TITLE', $this->device->user->name, $this->device->user->email] as $private) {
        expect($answer->getContent())->not->toContain($private);
    }
    switchStops()->assertExactJson(['stop' => [], 'without' => []]);

    switchMadad(true);
    switchStops(...$calls)->assertExactJson(['stop' => [], 'without' => []]);
});

it('stops the call and not its recording: the captions of today and the upload go on to the end', function (): void {
    $token = Fx::token($this->device);
    $call = $this->asToken($token)->openSession();
    $streams = switchAsked('ear1', $this->device, $call)->assertOk();
    switchAsked('ticket', $this->device, $call)->assertOk();

    switchMadad(false);
    switchStops($call)->assertExactJson(['stop' => [$call], 'without' => []]);
    switchAsked('ticket', $this->device, $call)->assertForbidden();
    switchAsked('ear1', $this->device, $call)->assertForbidden();
    expect(CaptureSession::acrossPeople()->findOrFail($call)->status)->toBe(SessionStatus::Recording);

    // What the call spent until then is still booked, and so is what the ended streams used.
    callQuestion('POST', '/api/internal/madad/calls/numbers', (string) json_encode(['call' => $call, 'part' => 1,
        'rows' => [['language' => 'ur', 'engine' => 'mai-2.5', 'job' => 'ear2', 'asked' => 1, 'right' => 1, 'tries' => 1, 'cost_micro_usd' => 20_000]]]))->assertOk();
    expect((float) UsageLedgerEntry::query()->withoutGlobalScopes()->where('use_case', CallTicket::USE_CASE)->sum('cost_usd'))->toBe(0.02);
    $this->asToken($token)->postJson('/api/usage', ['report_id' => 'switch-1', 'use_case' => 'live_captions', 'provider' => 'soniox', 'streamed_ms' => 60_000, 'channels' => 2,
        'grant_id' => $streams->json('grant_id')])->assertCreated();

    // The captions come from today's address, and the recording gets to its end.
    $this->asToken($token)->postJson('/api/stt/token', ['use_case' => 'live_captions', 'session_id' => $call, 'channels' => ['me', 'client'], 'reports_all' => true])->assertOk()
        ->assertJsonPath('provider', 'assemblyai');

    $bytes = Fixtures::audio(2000);
    $finished = $this->asToken($token)->postJson("/api/sessions/{$call}/finish", Fixtures::finishBody($bytes))->assertOk();
    $recording = (string) $finished->json('recordings.0.id');
    $this->asToken($token)->uploadAll($recording, $bytes, (int) $finished->json('recordings.0.upload.chunk_size_bytes'))->assertOk();
    $this->asToken($token)->postJson("/api/recordings/{$recording}/complete")->assertSuccessful();
});

it('is off at every address when what is saved is missing, broken or cannot be read', function (Closure $breaks): void {
    app(CallTicket::class)->for($this->device, $this->call->id);
    app(AiSteps::class)->set('first_look', true, 1200, 1000, 15, 1);
    app(AiSteps::class)->set('after_call', true, 60_000, 10, 20, 1);
    expect(app(CallSwitch::class)->on())->toBeTrue();
    $breaks();
    app(SettingsRepository::class)->flush();

    expect(app(CallSwitch::class)->on())->toBeFalse();
    switchAsked('ticket', $this->device, $this->call)->assertForbidden()->assertExactJson(SWITCH_REFUSAL);
    switchAsked('ear1', $this->device, $this->call)->assertForbidden()->assertExactJson(SWITCH_REFUSAL);
    switchStops($this->call->id)->assertExactJson(['stop' => [$this->call->id], 'without' => []]);
    expect(switchAsks())->toBe([])->and(app(AiSteps::class)->ask('after_call', 0, 0.0, 1.0))->toBeNull();
})->with(function (): array {
    $saves = fn (mixed $value): Closure => fn () => app(SettingsRepository::class)->set('madad.in_calls', $value);
    $raw = fn (array $columns): Closure => fn () => DB::table('settings')->where('key', 'madad.in_calls')->update($columns);

    return [
        'no row' => [fn () => DB::table('settings')->where('key', 'madad.in_calls')->delete()],
        'nothing' => [$saves(null)], 'a yes alone' => [$saves(true)], 'a word' => [$saves('on')], 'a number' => [$saves(1)], 'a list' => [$saves([true])],
        'no switch in it' => [$saves(['by' => 1, 'at' => '2026-12-25T12:00:00+00:00'])], 'a switch that is a word' => [$saves(['on' => 'true'])],
        'a switch that is a number' => [$saves(['on' => 1])], 'a switch that is a list' => [$saves(['on' => [true]])],
        // MariaDB takes no such text into the column by itself: a copy that broke on its way can still hold it.
        'text that is no JSON' => [function () use ($raw): void {
            $isMaria = in_array(DB::connection()->getDriverName(), ['mariadb', 'mysql'], true);
            $isMaria && DB::statement('set check_constraint_checks = 0');
            $raw(['value' => '{"on": true'])();
            $isMaria && DB::statement('set check_constraint_checks = 1');
        }],
    ];
});
