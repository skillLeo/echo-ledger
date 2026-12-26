<?php

declare(strict_types=1);

use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Exceptions\ApiError;
use App\Filament\Admin\Pages\Dashboard;
use App\Filament\Pages\LiveAssist\AssistPrepPage;
use App\Http\Controllers\Api\Assist\AssistSessionController;
use App\Jobs\MakeAssistReportJob;
use App\Models\AssistPrep;
use App\Models\AssistSession;
use App\Models\AssistTurn;
use App\Models\AssistUsage;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\Device;
use App\Models\Recording;
use App\Models\Transcript;
use App\Models\UsageLedgerEntry;
use App\Services\Assist\AssistTransport;
use App\Services\Assist\PrepLimits;
use App\Services\ClientAi\ClientWorkspace;
use App\Services\CredentialVault;
use App\Services\Screens\ScreenDescriptions;
use App\Services\SettingsRepository;
use App\Services\Storage\RecordingFiles;
use App\Services\Titles\AutoTitles;
use App\Services\Usage\AiOff;
use App\Services\Usage\AiRest;
use App\Services\Usage\AiResting;
use App\Services\Views\TranscriptViews;
use App\Stt\Drivers\AssemblyAiDriver;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Livewire\Livewire;
use Tests\Feature\Api\Support\Fixtures;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;
use Tests\Support\PretendAi\PretendAi;

uses(ApiClient::class, InteractsWithDeviceApi::class);

require_once __DIR__.'/../Assist/Support/assist_helpers.php';
require_once __DIR__.'/../Api/Support/screen_helpers.php';

/*
 * The AI company answers nothing, because the account has no credit or reached its limit: every real client of the
 * server sends its real request to a pretend company on this computer (PretendAi). Recordings, transcripts and captions
 * go on as without it; every place says one calm sentence; one question is asked, then nobody asks for a while; it
 * works again by itself; and the admin console says it once.
 */

beforeEach(function () {
    assistRelaySetUp();
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    app(SettingsRepository::class)->set('assist.connection', AssistTransport::SHARED);
    Sleep::fake();
    $this->ai = (new PretendAi)->start();
});

afterEach(function () {
    $this->ai->stop();
});

/** A finished call of [$device]'s person, untitled, in Roman Urdu; filed under [$project] when one is given. */
function restCall(Device $device, ?Client $project = null): Transcript
{
    $session = Fx::session($device->user, $device, ['status' => 'completed', 'title' => null, 'workspace_id' => $device->workspace_id, 'client_id' => $project?->id]);

    return Transcript::query()->create([
        'capture_session_id' => $session->id, 'kind' => TranscriptKind::Final, 'provider' => 'groq', 'status' => TranscriptStatus::Completed, 'language' => 'ur',
        'text' => "Me: Invoice kal bhej dena\nClient: Theek hai, kal subah", 'completed_at' => now(), 'segments' => [
            ['channel' => 1, 'speaker' => 'Me', 'start_ms' => 0, 'end_ms' => 1000, 'text' => 'Invoice kal bhej dena'],
            ['channel' => 2, 'speaker' => 'Client', 'start_ms' => 1500, 'end_ms' => 3000, 'text' => 'Theek hai, kal subah'],
        ],
    ]);
}

/** An ended live session of [$device]'s person with two lines, and its report made. */
function restReport(Device $device): AssistSession
{
    $session = AssistSession::query()->withoutGlobalScopes()->create(['workspace_id' => $device->workspace_id, 'user_id' => $device->user_id, 'device_id' => $device->id,
        'mode' => 'fast', 'plan' => 'business', 'practice' => false, 'platform' => 'android', 'status' => 'active', 'started_at' => now()->subMinutes(5)]);
    AssistTurn::query()->create(['assist_session_id' => $session->id, 'client_ref' => 'q', 'channel' => 'other', 'start_ms' => 61000, 'end_ms' => 63000, 'text' => 'When does the invoice come?', 'is_question' => true]);
    AssistTurn::query()->create(['assist_session_id' => $session->id, 'client_ref' => 'a', 'channel' => 'me', 'start_ms' => 64000, 'end_ms' => 70000, 'text' => 'It comes tomorrow morning.']);
    AssistSessionController::close($session, now());
    (new MakeAssistReportJob($session->id))->handle();

    return $session->fresh();
}

/** The next question is asked again: the pause after the last refusal is over. */
function restIsOver(): void
{
    test()->travel(AiRest::PAUSE_SECONDS + 1)->seconds();
}

it('says one calm sentence in every place, and that the recording is safe', function () {
    $device = assistPerson('business');
    $api = $this->api(Fx::token($device));
    $project = Fx::client($device->user, 'Mehran Foods');
    $call = restCall($device, $project);
    $session = CaptureSession::query()->withoutGlobalScopes()->findOrFail($call->capture_session_id);
    // Each place meets the refusal itself, not only the pause after another one's.
    $first = fn () => restIsOver();

    // Views.
    app(TranscriptViews::class)->make($call);
    expect($call->fresh()->meta['views'])->toMatchArray(['status' => 'failed', 'error' => AiRest::VIEWS]);
    $api->postJson("/api/transcripts/{$call->id}/views")->assertForbidden()->assertJsonPath('code', AiOff::CODE)->assertJsonPath('reason', AiRest::REASON)->assertJsonPath('message', AiRest::VIEWS);
    $api->getJson("/api/transcripts/{$call->id}/views")->assertOk()->assertJsonPath('error', AiRest::VIEWS);

    // A title: the first words, and nothing is said.
    $first();
    app(AutoTitles::class)->make($session);
    expect($session->fresh()->title)->toBe(AutoTitles::firstWords(AutoTitles::plainText($call)));

    // A screen keeps its picture and the words the computer read on it.
    $first();
    $screen = keepScreen($session, screenPicture());
    expect(app(ScreenDescriptions::class)->describe($screen))->toBeFalse()->and($screen->fresh()->description)->toBeNull();

    // Project AI: notes, the brief, a PDF, and Ask in its three places.
    $first();
    $note = app(ClientWorkspace::class)->makeNotes($session->fresh());
    expect($note->error)->toBe(AiRest::AI)->and(app(ClientWorkspace::class)->makeNotes($session->fresh())->error)->toBe(AiRest::AI);
    $first();
    $note->forceFill(['status' => 'ready', 'error' => null, 'sections' => ['asked_for' => [['text' => 'A login page', 'lines' => [0], 'verify' => false, 'at_ms' => 0]]]])->save();
    expect(app(ClientWorkspace::class)->refreshBrief($project)->error)->toBe(AiRest::AI);
    $first();
    $pdf = app(ClientWorkspace::class)->addFile($project, UploadedFile::fake()->createWithContent('scope.pdf', "%PDF-1.4\nSCOPE\n%%EOF"), $device->user_id)->fresh();
    expect($pdf)->toMatchArray(['status' => 'failed', 'error' => AiRest::AI])->and(Storage::disk('recordings')->exists($pdf->path))->toBeTrue();
    foreach (["/api/clients/{$project->id}/ask", "/api/sessions/{$session->id}/ask", '/api/ask'] as $ask) {
        $first();
        $api->postJson($ask, ['question' => 'When is the invoice due?'])->assertForbidden()->assertJsonPath('code', AiOff::CODE)->assertJsonPath('reason', AiRest::REASON)->assertJsonPath('message', AiRest::AI);
        // And again while nobody asks.
        $api->postJson($ask, ['question' => 'When is the invoice due?'])->assertForbidden()->assertJsonPath('message', AiRest::AI);
    }

    // The report of a live session, and Ask about it.
    $first();
    $live = restReport($device);
    expect($live->report_status)->toBe('ready')->and($live->report['ai'])->toMatchArray(['status' => 'skipped', 'reason' => AiRest::REASON]);
    $first();
    $api->postJson("/api/assist/sessions/{$live->id}/ask", ['question' => 'When does it come?'])->assertForbidden()->assertJsonPath('code', AiOff::CODE)->assertJsonPath('reason', AiRest::REASON)->assertJsonPath('message', AiRest::AI);

    // Get ready: a photo that is read, the preparation itself, and a new one while nobody asks.
    $first();
    Storage::fake('recordings');
    $prep = $api->postJson('/api/assist/preps', ['meeting_type' => 'interview'])->json('id');
    $api->postJson("/api/assist/preps/{$prep}/items", ['section' => 'job', 'text' => 'Sales Executive at Mehran Foods.'])->assertCreated();
    $item = $api->post("/api/assist/preps/{$prep}/items/file", ['section' => 'cv', 'file' => UploadedFile::fake()->image('cv.jpg', 600, 800)], ['Accept' => 'application/json'])->assertCreated()->json();
    expect(data_get($item, 'item.error') ?? data_get($item, 'error'))->toBe(AiOff::CODE);
    $first();
    $api->postJson("/api/assist/preps/{$prep}/prepare", [])->assertStatus(202);
    expect(AssistPrep::query()->withoutGlobalScopes()->findOrFail($prep))->toMatchArray(['prep_status' => 'failed', 'prep_error' => AiOff::CODE]);
    expect(fn () => app(PrepLimits::class)->assertBudget($device->workspace_id, $device->user_id))
        ->toThrow(fn (ApiError $e) => expect([$e->getStatusCode(), $e->apiCode(), $e->getMessage()])->toBe([403, AiOff::CODE, AiRest::GET_READY]));
    expect(AssistPrepPage::problem(AiOff::CODE))->toBe(AiRest::GET_READY);

    // Live help and Practice over this server.
    $first();
    [$http, $id] = httpSession($this, 'business');
    assistLive($http, $id, ['type' => 'turn_final', 'turn_id' => 'o-1', 'channel' => 'other', 'text' => 'When does the invoice come?', 'start_ms' => 1000]);
    $help = assistLive($http, $id, ['type' => 'help_now']);
    expect(collect($help)->firstWhere('event', 'error')['data'])->toMatchArray(['code' => AiOff::CODE, 'message' => AiRest::SUGGESTIONS, 'retry' => false]);
    $first();
    [$http, $id] = httpSession($this, 'business', ['practice' => true, 'mode' => 'fast']);
    foreach (range(1, 4) as $try) {
        $events = assistLive($http, $id, ['type' => 'practice_next']);
        expect($events[0])->toMatchArray(['event' => 'error'])->and($events[0]['data'])->toMatchArray(['code' => AiOff::CODE, 'message' => AiRest::PRACTICE, 'retry' => false]);
        $this->travel(2)->seconds();
    }

    // Nothing of it was counted for anybody.
    expect(UsageLedgerEntry::query()->withoutGlobalScopes()->sum('cost_usd'))->toEqual(0)
        ->and(AssistUsage::query()->sum('cost_usd'))->toEqual(0);
});

it('has every sentence in Urdu, without a company\'s name and without a word about money', function () {
    $urdu = json_decode((string) file_get_contents(lang_path('ur.json')), true);
    foreach (AiRest::SENTENCES as $sentence) {
        expect($urdu)->toHaveKey($sentence)->and($urdu[$sentence])->not->toBe($sentence)
            ->and($sentence)->not->toMatch('/credit|money|paid|pay\b|bill|budget|balance|limit|Claude|Anthropic/i')
            ->and($sentence)->toMatch('/recording/i')->toMatch('/safe|go on/i');
    }
});

it('asks one question, then nobody asks for the pause, whoever it is; then one asks again, and an answer ends it', function () {
    $device = assistPerson('business');
    $calls = array_map(fn (): Transcript => restCall($device), range(1, 6));
    foreach ($calls as $call) {
        app(TranscriptViews::class)->make($call);
        app(AutoTitles::class)->make(CaptureSession::query()->withoutGlobalScopes()->findOrFail($call->capture_session_id));
    }
    restReport($device);
    expect($this->ai->asked())->toHaveCount(1)->and(AiRest::on())->toBeTrue();

    // The pause is over and the account is still empty: one question again, and the pause again.
    restIsOver();
    expect(AiRest::on())->toBeFalse();
    foreach ($calls as $call) {
        app(TranscriptViews::class)->make($call);
    }
    expect($this->ai->asked())->toHaveCount(2)->and(AiRest::on())->toBeTrue();

    // The balance is back: the first question after the pause gets its answer, and so does everybody.
    $this->ai->says('ok');
    app(TranscriptViews::class)->make($calls[0]);
    expect($this->ai->asked())->toHaveCount(2);
    restIsOver();
    foreach ($calls as $call) {
        app(TranscriptViews::class)->make($call);
        expect($call->fresh()->meta['views']['status'])->toBe('ready');
    }
    expect(AiRest::on())->toBeFalse()->and(AiRest::open())->toBeNull();
});

it('lets only one of several questions at the same moment try again', function () {
    try {
        AiRest::ask(fn () => throw new AiResting);
    } catch (AiResting) {
    }
    AiRest::refused('no_credit');
    restIsOver();
    $inside = 0;
    AiRest::ask(function () use (&$inside): string {
        // While the first one waits for its answer, a second one comes.
        expect(fn () => AiRest::ask(function () use (&$inside): void {
            $inside++;
        }))->toThrow(AiResting::class);

        return 'answer';
    });
    expect($inside)->toBe(0)->and(AiRest::ask(fn (): string => 'next'))->toBe('next');
});

it('does not take a late answer to an earlier question for the end of it', function () {
    AiRest::ask(function (): string {
        $this->travel(5)->seconds();
        AiRest::refused('no_credit');

        return 'asked before the account was empty';
    });
    expect(AiRest::on())->toBeTrue()->and(AiRest::open())->not->toBeNull();
});

it('knows every way the account says it gives no answers, and does not mistake a wrong request for it', function (string $says, ?string $kind) {
    $this->ai->says($says);
    app(AutoTitles::class)->make(CaptureSession::query()->withoutGlobalScopes()->findOrFail(restCall(assistPerson())->capture_session_id));
    expect($this->ai->asked())->toHaveCount(1)->and(AiRest::open()['kind'] ?? null)->toBe($kind)->and(AiRest::on())->toBe($kind !== null);
})->with([
    'no credit' => ['no_credit', 'no_credit'],
    'the payment' => ['billing', 'no_credit'],
    'the limit we set' => ['own_limit', 'limit'],
    'the limit of the account' => ['tier_limit', 'limit'],
    'a wrong request' => ['bad_request', null],
]);

it('answers live help on the second company while the first gives nothing', function () {
    app(CredentialVault::class)->put('groq', 'api_key', 'gsk_test_1234567890');
    $word = fn (array $data): string => 'data: '.json_encode($data)."\n\n";
    Http::fake(['api.groq.com/*' => fn () => Http::response($word(['choices' => [['index' => 0, 'delta' => ['content' => 'Say that it comes tomorrow.'], 'finish_reason' => null]]])
        .$word(['choices' => [['index' => 0, 'delta' => [], 'finish_reason' => 'stop']], 'usage' => ['prompt_tokens' => 50, 'completion_tokens' => 6]])."data: [DONE]\n\n", 200, ['Content-Type' => 'text/event-stream'])]);
    [$http, $id] = httpSession($this, 'business');
    assistLive($http, $id, ['type' => 'turn_final', 'turn_id' => 'o-1', 'channel' => 'other', 'text' => 'When does the invoice come?', 'start_ms' => 1000]);
    foreach (range(1, 2) as $time) {
        $events = assistLive($http, $id, ['type' => 'help_now']);
        expect(assistNames($events))->toContain('token')->not->toContain('error');
        $this->travel(3)->seconds();
    }
    expect($this->ai->asked())->toHaveCount(1);
});

it('writes the report by itself once the answers are back', function () {
    Queue::fake();
    $device = assistPerson('business');
    $live = restReport($device);
    expect($live->refresh()->report['ai']['reason'])->toBe(AiRest::REASON);
    Queue::assertPushed(MakeAssistReportJob::class, fn (MakeAssistReportJob $job): bool => $job->sessionId === $live->id && $job->delay !== null && now()->addMinutes(50)->lessThan($job->delay));

    // An hour later the account is still empty: the report stays as it is and waits again.
    $this->travel(61)->minutes();
    (new MakeAssistReportJob($live->id))->handle();
    expect($live->refresh()->report['ai']['reason'])->toBe(AiRest::REASON)->and($live->report_status)->toBe('ready');

    $this->ai->says('ok');
    $this->travel(61)->minutes();
    (new MakeAssistReportJob($live->id))->handle();
    expect($live->refresh()->report['ai'])->toMatchArray(['status' => 'ready', 'reason' => null])->and($live->report['summary'])->toBe('Pretend words');

    // Made: a job that still comes asks nothing.
    $this->ai->forget();
    (new MakeAssistReportJob($live->id))->handle();
    expect($this->ai->asked())->toBe([]);
});

it('takes in, keeps and transcribes a recording byte for byte as with a full account', function () {
    // One moment for both, so that every time in the answers is the same too.
    $this->freezeTime();
    $bytes = Fixtures::audio(200_000);
    $run = function (string $says) use ($bytes): array {
        $this->ai->says($says);
        [$device, $token] = $this->enroll(platform: 'android');
        $this->asToken($token);
        $this->configureAssemblyAi();
        $this->resetHttpFakes();
        $this->fakeAssemblyAi('job_'.$says);
        paidStreamingStarts();
        // Captions during the recording, then the upload and the transcript.
        $open = $this->openSession(['client_ref' => 'live-'.$says]);
        $captions = $this->postJson('/api/stt/token', ['use_case' => 'live_captions', 'session_id' => $open])->assertOk()->json();
        $flow = $this->uploadRecording($bytes, ['client_ref' => 'up-'.$says]);
        $flow['complete']->assertSuccessful();
        $recording = Recording::query()->withoutGlobalScopes()->findOrFail($flow['recording']);
        $plain = (string) tempnam(sys_get_temp_dir(), 'el-rest');
        app(RecordingFiles::class)->decryptToFile((string) $recording->stored_path, $plain, $recording->fileRecordingId());
        $kept = hash_file('sha256', $plain);
        unlink($plain);
        $transcript = Transcript::query()->where('capture_session_id', $flow['session'])->where('kind', TranscriptKind::Final->value)->sole();
        $this->flushHeaders()->postJson("/api/webhooks/stt/assemblyai?rid={$transcript->id}", ['transcript_id' => 'job_'.$says, 'status' => 'completed'],
            [AssemblyAiDriver::WEBHOOK_HEADER => AssemblyAiDriver::webhookToken('whsec_test_secret', $transcript->id)])->assertOk();
        $transcript->refresh();
        // The title that follows the transcript is asked for, and does not hold it up.
        expect($transcript->status)->toBe(TranscriptStatus::Completed);

        return ['captions' => array_diff_key($captions, ['grant_id' => true]), 'complete' => array_keys((array) $flow['complete']->json()),
            'status' => $recording->upload_status, 'bytes' => $kept,
            'sent' => hash('sha256', $bytes), 'transcript' => [$transcript->text, $transcript->segments]];
    };
    $empty = $run('no_credit');
    $full = $run('ok');
    expect($empty['bytes'])->toBe($empty['sent'])->and($empty['transcript'][0])->not->toBeEmpty()->and($empty)->toEqual($full);
});

it('tells us once in the admin console, whatever the number of refusals, and stops by itself', function () {
    Filament::setCurrentPanel('admin');
    $this->actingAs(Fx::superAdmin(), 'web');
    Livewire::test(Dashboard::class)->assertDontSee('data-ai-rest', false);

    $device = assistPerson('business');
    foreach (range(1, 3) as $round) {
        app(TranscriptViews::class)->make(restCall($device));
        restReport($device);
        restIsOver();
    }
    $page = Livewire::test(Dashboard::class)->assertSee('data-ai-rest', false)->assertSee('no Anthropic credit');
    expect(substr_count($page->html(), 'The AI is paused: no Anthropic credit'))->toBe(1);

    $this->ai->says('ok');
    app(TranscriptViews::class)->make(restCall($device));
    Livewire::test(Dashboard::class)->assertDontSee('data-ai-rest', false);
});

it('hears it from the relay too, and only from the relay', function () {
    $body = (string) json_encode(['kind' => 'no_credit', 'at' => now()->toAtomString()]);
    $path = '/api/internal/assist/refused';
    $this->postJson($path, ['kind' => 'no_credit'])->assertUnauthorized();
    expect(AiRest::open())->toBeNull();
    $this->call('POST', $path, [], [], [], $this->transformHeadersToServerVars(relayHeaders('POST', $path, $body)), $body)->assertOk();
    expect(AiRest::on())->toBeTrue()->and(AiRest::open()['kind'])->toBe('no_credit');
});
