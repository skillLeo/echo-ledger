<?php

declare(strict_types=1);

use App\Enums\SessionStatus;
use App\Exceptions\ApiError;
use App\Models\CaptureSession;
use App\Models\Device;
use App\Models\UsageLedgerEntry;
use App\Services\CredentialVault;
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
| Madad, a running call is named to the relay, and today's captions and the recording go on.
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
        'streaming.assemblyai.com/v3/token*' => Http::response(['token' => 'aai_tmp'], 200),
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

it('gives nothing new while it is off, with the very answer of a plan that has it not', function (string $what): void {
    switchAsked($what, $this->device, $this->call)->assertOk();
    $free = switchPerson('free');
    $notInPlan = switchAsked($what, $free, switchCall($free))->assertForbidden()->assertJsonPath('code', 'feature_not_in_plan')->assertJsonPath('feature', 'call_translate');
    $asked = Http::recorded()->count();

    switchMadad(false);
    $answer = switchAsked($what, $this->device, $this->call)->assertForbidden();
    expect($answer->json())->toBe($notInPlan->json())
        ->and(Http::recorded()->count())->toBe($asked, 'no company is asked for a key');
    foreach (['SECRET-TITLE', $this->device->user->name, $this->device->user->email, 'KEY', $this->call->id] as $private) {
        expect($answer->getContent())->not->toContain($private);
    }

    switchMadad(true);
    if ($what === 'ear1') {
        $this->travel(16)->minutes(); // the first streams have ended for certain
        $this->call->forceFill(['created_at' => now()])->save();
    }
    callTicketsSetUp();
    switchAsked($what, $this->device, $this->call)->assertOk();
})->with(SWITCH_ADDRESSES);

it('says the refusal in Urdu too', function (string $what): void {
    switchMadad(false);
    $sentence = switchAsked($what, $this->device, $this->call)->assertForbidden()->json('message');

    expect($sentence)->toBe('This is not in your plan')->and(__($sentence, [], 'ur'))->not->toBe($sentence)->toMatch('/\p{Arabic}/u');
})->with(SWITCH_ADDRESSES);

it('gives the web page that follows a call no ticket either', function (): void {
    $view = fn (): array => app(CallTicket::class)->view($this->device->user, (int) $this->device->workspace_id, $this->call->id);
    expect($view())->toHaveKey('token');

    switchMadad(false);
    expect($view)->toThrow(fn (ApiError $e) => expect([$e->getStatusCode(), $e->apiCode()])->toBe([403, 'feature_not_in_plan']));
});

it('writes nothing for a ticket it refuses, so no money is held back', function (): void {
    switchMadad(false);
    switchAsked('ticket', $this->device, $this->call)->assertForbidden();

    expect(DB::table('madad_calls')->count())->toBe(0)->and(app(CallTicket::class)->left($this->device->user))->toBe(300);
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
    expect(app(CallSwitch::class)->on())->toBeTrue();
    $breaks();
    app(SettingsRepository::class)->flush();

    expect(app(CallSwitch::class)->on())->toBeFalse();
    switchAsked('ticket', $this->device, $this->call)->assertForbidden()->assertJsonPath('code', 'feature_not_in_plan');
    switchAsked('ear1', $this->device, $this->call)->assertForbidden()->assertJsonPath('code', 'feature_not_in_plan');
    switchStops($this->call->id)->assertExactJson(['stop' => [$this->call->id], 'without' => []]);
})->with(function (): array {
    $saves = fn (mixed $value): Closure => fn () => app(SettingsRepository::class)->set('madad.in_calls', $value);
    $raw = fn (array $columns): Closure => fn () => DB::table('settings')->where('key', 'madad.in_calls')->update($columns);

    return [
        'no row' => [fn () => DB::table('settings')->where('key', 'madad.in_calls')->delete()],
        'nothing' => [$saves(null)], 'a yes alone' => [$saves(true)], 'a word' => [$saves('on')], 'a number' => [$saves(1)], 'a list' => [$saves([true])],
        'no switch in it' => [$saves(['by' => 1, 'at' => '2026-12-25T12:00:00+00:00'])], 'a switch that is a word' => [$saves(['on' => 'true'])],
        'a switch that is a number' => [$saves(['on' => 1])], 'a switch that is a list' => [$saves(['on' => [true]])],
        'text that is no JSON' => [$raw(['value' => '{"on": true'])],
    ];
});
