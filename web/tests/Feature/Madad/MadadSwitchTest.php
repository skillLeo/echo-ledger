<?php

declare(strict_types=1);

use App\Enums\SessionStatus;
use App\Exceptions\ApiError;
use App\Filament\Admin\Pages\CallAiSteps;
use App\Models\AuditEvent;
use App\Models\CaptureSession;
use App\Models\MadadCall;
use App\Models\Setting;
use App\Models\SttGrant;
use App\Models\UsageLedgerEntry;
use App\Services\CredentialVault;
use App\Services\Madad\AiSteps;
use App\Services\Madad\CallTicket;
use App\Services\Madad\MadadSwitch;
use App\Services\SettingsRepository;
use App\Services\Usage\AiPause;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Admin\Support\AdminTestHelpers;
use Tests\Feature\Api\Support\Fixtures;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| The one switch for everything calls get beside their recording and today's captions (Admin › AI in calls, first row). Off: no
| address gives a ticket, and every running call is in the list of those that must stop. The recording never notices.
*/

require_once dirname(__DIR__).'/Assist/Support/assist_helpers.php';
require_once __DIR__.'/Support/madad_routes.php';
require_once __DIR__.'/Support/call_tickets.php';
require_once __DIR__.'/Support/open_engines.php';

uses(ApiClient::class, AdminTestHelpers::class, InteractsWithDeviceApi::class);

beforeEach(function (): void {
    $this->freezeSecond();
    assistRelaySetUp();
    madadOpen(base_path('routes/madad'));
    callTicketsSetUp();
    madadFlag(['gt_captions', 'md_window'], true);
    app(CredentialVault::class)->put('soniox', 'api_key', 'ACCOUNT-KEY');
    app(CredentialVault::class)->put('assemblyai', 'api_key', 'aai_secret');
    Http::fake([
        'api.soniox.com/v1/auth/temporary-api-key' => Http::response(['api_key' => 'STREAM-KEY'], 201),
        'streaming.assemblyai.com/v3/token*' => Http::response(['token' => 'aai_tmp'], 200),
    ]);
    $this->device = Fx::device();
    $this->device->forceFill(['app_version' => '2.3.0'])->save();
    callChecksFor($this->device);
    $this->switch = fn (bool $on) => app(MadadSwitch::class)->set($on, 1);
    $this->call = fn (): CaptureSession => Fx::session($this->device->user, $this->device, ['status' => SessionStatus::Recording, 'workspace_id' => $this->device->workspace_id]);
    /** What the app asks for a call. */
    $this->ask = fn (CaptureSession $call, string $what, array $with = []): TestResponse => $this->api(Fx::token($this->device))->postJson("/api/madad/calls/{$call->id}/{$what}", $with);
    $this->ear = fn (CaptureSession $call): TestResponse => ($this->ask)($call, 'ear1', ['sides' => ['me' => ['into' => 'ar'], 'client' => ['into' => 'ur']], 'reports_all' => true]);
    $this->ticket = fn (CaptureSession $call): TestResponse => ($this->ask)($call, 'ticket');
    /** The relay's question, for these calls. */
    $this->mustStop = fn (CaptureSession ...$calls): array => callQuestion('POST', '/api/internal/madad/calls/must-stop', (string) json_encode(['calls' => array_column($calls, 'id')]))->assertOk()->json();
    $this->openPage = function (): object {
        Filament::setCurrentPanel('admin');

        return $this->panelComponent(CallAiSteps::class)->assertOk();
    };
});

it('is on until somebody switches it off, and off when what is saved cannot be read', function (mixed $saved, bool $on): void {
    expect(app(MadadSwitch::class)->on())->toBeTrue();

    Setting::query()->create(['key' => 'madad.all', 'value' => $saved]);
    app(SettingsRepository::class)->flush();
    expect(app(MadadSwitch::class)->on())->toBe($on);
})->with([
    'on' => [['on' => true, 'by' => 1, 'at' => '2026-12-25T12:00:00+00:00'], true], 'off' => [['on' => false], false],
    'nothing in it' => [[], false], 'a word' => ['on', false], 'a one' => [['on' => 1], false],
]);

it('gives no streams while it is off, and says so with its own code', function (): void {
    $call = ($this->call)();
    ($this->switch)(false);

    ($this->ear)($call)->assertForbidden()->assertExactJson(['message' => MadadSwitch::OFF, 'code' => 'turned_off', 'feature' => 'madad']);
    Http::assertNothingSent();
    expect(SttGrant::query()->count())->toBe(0);
});

it('gives no ticket while it is off, neither for the call nor for the page that follows it', function (): void {
    $call = ($this->call)();
    ($this->switch)(false);

    ($this->ticket)($call)->assertForbidden()->assertExactJson(['message' => MadadSwitch::OFF, 'code' => 'turned_off', 'feature' => 'madad']);
    expect(MadadCall::acrossPeople()->count())->toBe(0)
        ->and(fn () => app(CallTicket::class)->view($this->device->user, $this->device->workspace_id, $call->id))->toThrow(ApiError::class, MadadSwitch::OFF);

    // Somebody without any flag hears that it is everybody's switch and not theirs: their streams have to end too.
    callChecksFor($this->device, []);
    ($this->ticket)($call)->assertForbidden()->assertJsonPath('feature', 'madad');
    ($this->switch)(true);
    ($this->ticket)($call)->assertForbidden()->assertJsonPath('feature', 'call_checks');
});

it('says nothing about a call that is not the person\'s, or is over', function (): void {
    ($this->switch)(false);
    $others = Fx::session(Fx::user(), null, ['status' => SessionStatus::Recording]);
    $over = Fx::session($this->device->user, $this->device, ['status' => SessionStatus::Uploading, 'workspace_id' => $this->device->workspace_id]);

    foreach ([$this->ear, $this->ticket] as $ask) {
        $ask($others)->assertNotFound()->assertJsonPath('code', 'session_not_found');
        $ask($over)->assertConflict()->assertJsonPath('code', 'session_not_recording');
    }
});

it('names every running call for the relay to stop, once each, and none any more when it is on again', function (): void {
    [$one, $two] = [($this->call)(), ($this->call)()];
    foreach ([$one, $two] as $call) {
        ($this->ticket)($call)->assertOk();
    }
    expect(($this->mustStop)($one, $two))->toBe(['stop' => [], 'without' => []]);

    ($this->switch)(false);
    expect(($this->mustStop)($one, $two, $one))->toBe(['stop' => [$one->id, $two->id], 'without' => []])->and(($this->mustStop)())->toBe(['stop' => [], 'without' => []]);

    ($this->switch)(true);
    expect(($this->mustStop)($one, $two))->toBe(['stop' => [], 'without' => []]);
});

it('books what a call spent before it was stopped', function (): void {
    $call = ($this->call)();
    ($this->ticket)($call)->assertOk();
    ($this->switch)(false);

    callQuestion('POST', '/api/internal/madad/calls/numbers', (string) json_encode(['call' => $call->id, 'part' => 1,
        'rows' => [['language' => 'ur', 'engine' => 'claude-opus-5-5', 'job' => 'answers', 'tries' => 1, 'cost_micro_usd' => 40_000]]]))->assertOk()->assertExactJson(['counted' => true]);
    expect((float) UsageLedgerEntry::query()->where(['user_id' => $this->device->user_id, 'use_case' => CallTicket::USE_CASE])->sole()->cost_usd)->toBe(0.04);
});

it('gives everything again at once when it is on again, also for the call that was stopped', function (): void {
    $call = ($this->call)();
    ($this->switch)(false);
    ($this->ear)($call)->assertForbidden();
    ($this->ticket)($call)->assertForbidden();

    ($this->switch)(true);
    ($this->ear)($call)->assertOk()->assertJsonPath('translate', 'on');
    ($this->ticket)($call)->assertOk()->assertJsonPath('rights', ['ear2', 'again', 'checks', 'sentences', 'web', 'agreed']);
    expect(($this->mustStop)($call))->toBe(['stop' => [], 'without' => []]);
});

it('leaves the recording, its upload and today\'s captions alone', function (): void {
    ($this->switch)(false);
    $this->api(Fx::token($this->device));
    $id = $this->openSession(['transcribe' => false]);
    $this->postJson("/api/madad/calls/{$id}/ticket")->assertForbidden()->assertJsonPath('feature', 'madad');
    $this->postJson('/api/stt/token', ['use_case' => 'live_captions', 'session_id' => $id, 'channels' => ['me', 'client'], 'reports_all' => true])->assertOk()->assertJsonPath('mode', 'cloud');
    expect(CaptureSession::acrossPeople()->findOrFail($id)->status)->toBe(SessionStatus::Recording);

    $finish = $this->postJson("/api/sessions/{$id}/finish", Fixtures::finishBody($bytes = Fixtures::audio(1500)))->assertOk();
    $recording = (string) $finish->json('recordings.0.id');
    $this->uploadAll($recording, $bytes, (int) $finish->json('recordings.0.upload.chunk_size_bytes'))->assertSuccessful();
    $this->postJson("/api/recordings/{$recording}/complete")->assertSuccessful();
    expect(CaptureSession::acrossPeople()->findOrFail($id)->status)->toBe(SessionStatus::AudioOnly);
});

it('asks no model anything while it is off, and keeps the switch of each kind as it was', function (): void {
    $steps = app(AiSteps::class);
    $steps->set('first_look', true, 1200, 1000, 15, 1);
    $steps->set('after_call', true, 60_000, 10, 20, 1);
    $asks = fn (): array => array_keys(callQuestion('GET', '/api/internal/madad/engines')->assertOk()->json('asks'));
    expect($asks())->toBe(['first_look'])->and($steps->ask('after_call', 0, 0.0, 1.0))->not->toBeNull();

    ($this->switch)(false);
    expect($asks())->toBe([])->and($steps->ask('after_call', 0, 0.0, 1.0))->toBeNull()->and($steps->row('first_look')['on'])->toBeTrue();

    ($this->switch)(true);
    expect($asks())->toBe(['first_look'])->and($steps->ask('after_call', 0, 0.0, 1.0))->not->toBeNull();
});

it('is not the pause of AI, which stops no running call and has its own answer', function (): void {
    $call = ($this->call)();
    ($this->ticket)($call)->assertOk();
    app(SettingsRepository::class)->set('budget.monthly_usd', 10.0);
    UsageLedgerEntry::query()->create(['workspace_id' => ($other = Fx::user())->current_workspace_id, 'user_id' => $other->id, 'source' => 'server', 'report_id' => 'checks/1', 'use_case' => CallTicket::USE_CASE,
        'provider' => 'azure_mai', 'duration_ms' => 0, 'channels' => 1, 'billed_ms' => 0, 'unit_price_usd' => 0, 'cost_usd' => 9.5, 'billable' => true, 'occurred_at' => now()]);
    expect(AiPause::on())->toBeTrue()->and(app(MadadSwitch::class)->on())->toBeTrue()->and(($this->mustStop)($call))->toBe(['stop' => [], 'without' => []]);

    ($this->ticket)($call)->assertStatus(402)->assertJsonPath('reason', 'ai_paused');
    ($this->ear)($call)->assertOk();
});

it('says it in Urdu too', function (): void {
    app()->setLocale('ur');
    $said = MadadSwitch::refusal()->said();

    expect($said)->not->toBe(MadadSwitch::OFF)->and(preg_match('/^[\p{Arabic}\s،۔]+$/u', $said))->toBe(1);
});

describe('its row on the page', function (): void {
    beforeEach(function (): void {
        $this->provesOnSignIn = true;
    });

    it('stands first, is on, and switches off and on again with a line in the audit log for each', function (): void {
        $admin = $this->signInAsAdmin(['name' => 'Ada Admin']);
        $page = ($this->openPage)()->assertFormFieldEnabled('all')->assertSetStrict('data.all', true);
        $html = $page->html();
        expect(strpos($html, 'data.all'))->toBeLessThan(strpos($html, 'data.asks.'))->and($html)->toContain('Recording and today’s captions go on.')->not->toContain('Ada Admin on ');

        $page->fillForm(['all' => false])->call('save')->assertHasNoFormErrors()->assertNotified('Saved');
        expect(app(MadadSwitch::class)->row())->toBe(['on' => false, 'by' => $admin->id, 'at' => now()->toIso8601String()])->and($page->html())->toContain('Changed by Ada Admin on ');

        ($this->openPage)()->assertSetStrict('data.all', false)->fillForm(['all' => true])->call('save')->assertHasNoFormErrors();
        expect(app(MadadSwitch::class)->on())->toBeTrue()
            ->and(AuditEvent::query()->where(['event' => 'settings_changed', 'user_id' => $admin->id])->orderBy('id')->pluck('summary')->all())->toBe(['AI in calls: All of Madad off', 'AI in calls: All of Madad on']);
    });

    it('writes nothing when it was not changed, and an old page never switches it on again', function (): void {
        openEngines();
        $this->signInAsAdmin();
        $old = ($this->openPage)();
        ($this->switch)(false);

        $old->fillForm(['asks' => ['first_look' => ['on' => true]]])->call('save')->assertHasNoFormErrors()->assertSetStrict('data.all', false);
        expect(app(MadadSwitch::class)->on())->toBeFalse()->and(AuditEvent::query()->where('event', 'settings_changed')->sole()->summary)->not->toContain('Madad');

        // Two switch it off: the first one's name stays.
        ($this->switch)(true);
        $second = ($this->openPage)();
        ($this->switch)(false);
        $second->fillForm(['all' => false])->call('save')->assertHasNoFormErrors()->assertNotified('Nothing to save');
        expect(app(MadadSwitch::class)->row())->toMatchArray(['on' => false, 'by' => 1]);
    });

    it('asks for the proof before it changes, and only a super admin gets here', function (): void {
        $this->provesOnSignIn = false;
        $this->signInAsAdmin();
        ($this->openPage)()->assertFormFieldEnabled('all')->fillForm(['all' => false])->call('save')->assertHasErrors();
        expect(app(MadadSwitch::class)->on())->toBeTrue()->and(AuditEvent::query()->where('event', 'settings_changed')->count())->toBe(0);

        $this->actingAs($this->makeRegularUser(), 'web');
        $this->panelComponent(CallAiSteps::class)->assertForbidden();
    });
});
