<?php

declare(strict_types=1);

use App\Enums\TranscriptErrorCode;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Filament\Admin\Pages\Settings;
use App\Filament\Support\FailedUpload;
use App\Jobs\TranscribeFinalJob;
use App\Models\CaptureSession;
use App\Models\Transcript;
use App\Models\UsageLedgerEntry;
use App\Services\Accounts\WebProof;
use App\Services\CredentialVault;
use App\Services\InterfaceFlags;
use App\Services\SettingsRepository;
use App\Services\SettingsSearch;
use App\Services\Titles\AutoTitles;
use App\Services\Titles\TitleWriter;
use App\Services\Usage\AiOff;
use App\Stt\Audio\AudioPrep;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\Feature\Api\Support\Fixtures;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

uses(ApiClient::class, InteractsWithDeviceApi::class);

require_once __DIR__.'/../Assist/Support/assist_helpers.php';
require_once __DIR__.'/../Api/Support/client_workspace_helpers.php';

/*
 * Admin › Settings › Monthly limit › Turn off now (since launch, 2.3; docs/runbooks/AI_SPEND_SWITCHES.md): the admin
 * stops a paid feature at once, whatever the limits say. A new paid action is refused (`403 turned_off`, or the
 * feature's own refusal); what is already on its way finishes; own keys are not affected. Screen help follows its own
 * flag on the server too: off, the relay token gives no screen help and no looks.
 */

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-12-10 10:00:00', 'UTC'));
    assistRelaySetUp();
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    app(CredentialVault::class)->put('assemblyai', 'api_key', 'aai_test_key_1234567890');
    Http::fake([
        'streaming.eu.assemblyai.com/v3/token*' => Http::response(['token' => 'tmp_stream_token'], 200),
        'api.soniox.com/v1/auth/temporary-api-key' => Http::response(['api_key' => 'temp:lt-key']),
    ]);
    paidStreamingStarts();
});

/** [$features] turned off by the admin. */
function aiOff(string ...$features): void
{
    app(SettingsRepository::class)->set(AiOff::SETTING, $features);
}

/** A finished call of [$device]'s person, untitled. */
function aiOffCall(object $device): Transcript
{
    $session = Fx::session($device->user, $device, ['status' => 'completed', 'title' => null, 'workspace_id' => $device->workspace_id]);

    return Transcript::query()->create([
        'capture_session_id' => $session->id, 'kind' => TranscriptKind::Final, 'provider' => 'groq', 'status' => TranscriptStatus::Completed, 'language' => 'en',
        'text' => "Me: Send the invoice tomorrow\nClient: Fine, tomorrow morning", 'completed_at' => now(), 'segments' => [
            ['channel' => 1, 'speaker' => 'Me', 'start_ms' => 0, 'end_ms' => 1000, 'text' => 'Send the invoice tomorrow'],
            ['channel' => 2, 'speaker' => 'Client', 'start_ms' => 1500, 'end_ms' => 3000, 'text' => 'Fine, tomorrow morning'],
        ],
    ]);
}

it('refuses a new dictation or Live Translate key with turned_off, and keeps live captions', function () {
    $device = assistPerson('business');
    $api = $this->api(Fx::token($device));
    aiOff(AiOff::DICTATION, AiOff::LIVE_TRANSLATE);

    $api->postJson('/api/stt/token', ['use_case' => 'dictation'])->assertForbidden()
        ->assertJsonPath('code', 'turned_off')->assertJsonPath('feature', 'dictation')->assertJsonPath('message', 'Dictation is turned off for now. Try again later.');
    $api->postJson('/api/live-translate/token', ['mode' => 'game', 'target_language' => 'en'])->assertForbidden()
        ->assertJsonPath('code', 'turned_off')->assertJsonPath('feature', 'live_translate');
    $api->postJson('/api/stt/token', ['use_case' => 'live_captions', 'session_id' => Fx::session($device->user, $device, ['status' => 'recording', 'workspace_id' => $device->workspace_id])->id])->assertOk();

    // Back on, both start again.
    aiOff();
    $api->postJson('/api/stt/token', ['use_case' => 'dictation'])->assertOk();
    $api->postJson('/api/live-translate/token', ['mode' => 'game', 'target_language' => 'en'])->assertOk();
});

it('stops project AI and views, and makes a title from the first words with nothing billed', function () {
    $device = assistPerson('business');
    $api = $this->api(Fx::token($device));
    $call = aiOffCall($device);
    $writer = new class implements TitleWriter
    {
        public int $calls = 0;

        public function title(string $transcript, string $language, bool $roman = false): array
        {
            $this->calls++;

            return ['title' => 'Invoice tomorrow', 'input_tokens' => 300, 'output_tokens' => 10, 'model' => 'claude-haiku-5-5'];
        }
    };
    app()->instance(TitleWriter::class, $writer);
    fakeClientAi();
    aiOff(AiOff::PROJECT_AI, AiOff::VIEWS, AiOff::TITLES);

    $api->postJson("/api/sessions/{$call->capture_session_id}/ask", ['question' => 'When is the invoice due?'])
        ->assertForbidden()->assertJsonPath('code', 'turned_off')->assertJsonPath('feature', 'project_ai')->assertJsonPath('message', 'AI is turned off for now. Try again later.');
    $api->postJson("/api/transcripts/{$call->id}/views")->assertStatus(409)->assertJsonPath('code', 'views_unavailable')
        ->assertJsonPath('message', 'Views are turned off for now. Try again later.');

    $session = CaptureSession::query()->withoutGlobalScopes()->findOrFail($call->capture_session_id);
    app(AutoTitles::class)->make($session);
    expect($writer->calls)->toBe(0)->and($session->fresh()->title)->toBe(AutoTitles::firstWords(AutoTitles::plainText($call)))
        ->and(UsageLedgerEntry::query()->count())->toBe(0);
});

it('fails a new final transcript with turned_off before any engine is asked, and lets an own key through', function () {
    [$device, $token] = $this->enroll(platform: 'windows');
    $this->asToken($token);
    $this->configureAssemblyAi();
    $this->fakeAssemblyAi();
    $session = $this->makeReadySession($device, Fixtures::audio(4000), ['final_provider' => 'assemblyai', 'language' => 'en', 'duration_ms' => 60_000], ['channels' => 1, 'duration_ms' => 60_000]);
    $transcript = $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'assemblyai', 'status' => TranscriptStatus::Pending, 'language' => 'en']);
    aiOff(AiOff::TRANSCRIPTION);

    dispatch_sync(new TranscribeFinalJob($transcript->id));

    expect($transcript->fresh()->status)->toBe(TranscriptStatus::Failed)->and($transcript->fresh()->error_code)->toBe('turned_off')
        ->and(TranscriptErrorCode::TurnedOff->retryable())->toBeFalse()
        ->and($transcript->fresh()->failureText())->toBe('Transcription is turned off for now. Your audio is safe: try again later.')
        ->and(FailedUpload::for($session->fresh()))->toMatchArray(['title' => 'Transcription is turned off for now', 'retry' => FailedUpload::RETRY_TRANSCRIBE]);
    Http::assertNotSent(fn ($request) => str_contains($request->url(), 'assemblyai.com/v2/transcript'));

    // Back on, Retry sends it.
    aiOff();
    $transcript->refresh()->forceFill(['status' => TranscriptStatus::Pending, 'error_code' => null, 'error' => null])->save();
    dispatch_sync(new TranscribeFinalJob($transcript->id));
    expect($transcript->fresh()->status)->toBe(TranscriptStatus::Submitted);

    // The person's own Groq key costs the server nothing: it is still asked while transcription is off.
    aiOff(AiOff::TRANSCRIPTION);
    $device->user->forceFill(['transcription_key' => 'gsk_own_key_0123456789abcdef', 'transcription_key_provider' => 'groq', 'transcription_key_last4' => 'cdef'])->save();
    Http::fake(['api.groq.com/*' => Http::response(['error' => ['message' => 'busy']], 503)]);
    // No ffmpeg, wherever the tests run (a runner with /usr/bin/ffmpeg would cut this fake audio into pieces and fail):
    // Groq gets the whole file.
    app()->instance(AudioPrep::class, new class(app(SettingsRepository::class)) extends AudioPrep
    {
        public function available(): bool
        {
            return false;
        }
    });
    $own = $this->makeReadySession($device, Fixtures::audio(4000), ['final_provider' => 'groq', 'language' => 'en', 'duration_ms' => 60_000], ['channels' => 1, 'duration_ms' => 60_000])
        ->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'groq', 'status' => TranscriptStatus::Pending, 'language' => 'en', 'meta' => ['own_key' => true]]);
    dispatch_sync(new TranscribeFinalJob($own->id));
    expect($own->fresh()->error_code)->not->toBe('turned_off');
    Http::assertSent(fn ($request) => str_contains($request->url(), 'api.groq.com'));
});

it('gives the relay no screen help and no looks while screen help is off for the person', function () {
    $flags = app(InterfaceFlags::class);
    $flags->set(InterfaceFlags::CA_SCREEN_HELP, false, 0, [], [], 'off');
    $start = fn (): array => relayClaims($this->api(Fx::token(assistPerson('business')))
        ->postJson('/api/assist/sessions', ['platform' => 'desktop', 'mode' => 'fast'])->assertCreated()->json('relay.token'));

    // The project memory does not depend on it.
    $claims = $start();
    expect($claims['features'])->toBe(['project_folder'])->and($claims['screen_looks_left'])->toBe(0);

    $flags->set(InterfaceFlags::CA_SCREEN_HELP, true, 0, [], []);
    $claims = $start();
    expect($claims['features'])->toBe(['screen_help', 'project_folder'])->and($claims['screen_looks_left'])->toBe(200);
});

it('lets the admin turn features off and on in Settings, known ones only', function () {
    $this->actingAs(Fx::superAdmin(), 'web');
    WebProof::remember();
    Filament::setCurrentPanel('app');

    Livewire::test(Settings::class)->assertFormSet(['ai_off' => []]);
    Livewire::test(Settings::class)->fillForm(['ai_off' => [AiOff::TRANSCRIPTION, AiOff::VIEWS]])->call('save')->assertHasNoFormErrors();
    expect(AiOff::off())->toBe([AiOff::TRANSCRIPTION, AiOff::VIEWS])->and(AiOff::is(AiOff::DICTATION))->toBeFalse();
    Livewire::test(Settings::class)->assertFormSet(['ai_off' => [AiOff::TRANSCRIPTION, AiOff::VIEWS]]);

    // A stored value the page does not know is ignored.
    aiOff('views', 'everything');
    expect(AiOff::off())->toBe([AiOff::VIEWS]);

    Livewire::test(Settings::class)->fillForm(['ai_off' => []])->call('save')->assertHasNoFormErrors();
    expect(AiOff::off())->toBe([])
        ->and(SettingsSearch::matches('turn off', 'limit'))->toBeTrue();
});

it('turns a feature off at once, and back on only after Confirm it\'s you', function () {
    $this->actingAs(Fx::superAdmin(), 'web');
    Filament::setCurrentPanel('app');

    // Off needs no proof: an emergency stop is quick.
    Livewire::test(Settings::class)->fillForm(['ai_off' => [AiOff::TRANSCRIPTION]])->call('save')->assertHasNoFormErrors();
    expect(AiOff::off())->toBe([AiOff::TRANSCRIPTION]);

    // Back on asks for the proof first, as a higher spend limit does: nothing changes until then.
    Livewire::test(Settings::class)->fillForm(['ai_off' => []])->call('save')->assertActionMounted('confirmItsYou');
    expect(AiOff::off())->toBe([AiOff::TRANSCRIPTION]);

    WebProof::remember();
    Livewire::test(Settings::class)->fillForm(['ai_off' => []])->call('save')->assertHasNoFormErrors();
    expect(AiOff::off())->toBe([]);
});
