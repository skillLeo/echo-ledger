<?php

declare(strict_types=1);

use App\Enums\SttProviderKey;
use App\Enums\SttUseCase;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Filament\Admin\Pages\AccuracyLab as LabPage;
use App\Filament\Resources\CaptureSessions\Pages\ViewCaptureSession;
use App\Jobs\TranscribeFinalJob;
use App\Models\AuditEvent;
use App\Models\CaptureSession;
use App\Models\Recording;
use App\Models\Transcript;
use App\Models\UsageLedgerEntry;
use App\Services\Accuracy\AccuracyLab;
use App\Services\Accuracy\EnginePick;
use App\Services\ChunkedUploadService;
use App\Services\CredentialVault;
use App\Services\EngineComparison;
use App\Services\SettingsRepository;
use App\Services\TranscriptStore;
use App\Services\Usage\UsageLedger;
use App\Stt\Data\FinalJobRequest;
use App\Stt\Data\NormalizedTranscript;
use App\Stt\Drivers\AzureMaiDriver;
use App\Stt\Drivers\ElevenLabsDriver;
use App\Stt\Exceptions\ProviderJobFailed;
use App\Stt\LanguageRouter;
use App\Stt\SttManager;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Admin\Support\AdminTestHelpers;

uses(AdminTestHelpers::class);

/*
 * The Accuracy Lab and Arabic: Arabic and mixed Arabic and English are categories of their own; Microsoft may be compared
 * on Arabic and Urdu, but never routes a recording there; and a comparison can name the exact model of an engine (Scribe
 * v2 or v3, MAI-Transcribe 2 or 2.5), which is sent to the engine and kept with the result. A chosen model puts its engine
 * first only when it is the model set on Settings, the one a new recording runs.
 */

beforeEach(function () {
    $this->provesOnSignIn = true;
    Filament::setCurrentPanel('app');
    elevenLabsHearsCustomers();
});

function gulfSession(object $test, ?string $language): CaptureSession
{
    return $test->sessionWithTranscript($test->admin, [['channel' => 1, 'speaker' => 'Me', 'start_ms' => 0, 'end_ms' => 1000, 'text' => 'x']],
        ['status' => 'completed', 'language' => $language, 'duration_ms' => 600_000], transcript: ['language' => $language]);
}

function gulfRun(CaptureSession $session, string $provider, string $text, ?string $model = null, ?string $language = 'ar'): Transcript
{
    $run = $session->allTranscripts()->create(['kind' => TranscriptKind::Trial, 'provider' => $provider, 'status' => TranscriptStatus::Completed,
        'language' => $language, 'text' => $text, 'meta' => array_filter(['comparison' => true, 'model_choice' => $model]),
        'segments' => [['channel' => 1, 'speaker' => 'Me', 'start_ms' => 0, 'end_ms' => 1000, 'text' => $text]]]);
    $run->forceFill(['created_at' => now()->subSeconds(60), 'completed_at' => now()])->save();

    return $run;
}

function gulfRequest(string $path, string $model, ?string $language = 'ar'): FinalJobRequest
{
    $run = (new Transcript)->forceFill(['id' => '01gulfmodelrun0000000000000', 'kind' => TranscriptKind::Trial, 'meta' => array_filter(['model_choice' => $model])]);

    return new FinalJobRequest($run, new CaptureSession, new Recording(['mime' => 'audio/wav', 'channels' => 1]), $path, null, null, null, null, [], $language, null);
}

/** A multipart field of a request to an engine. */
function gulfPart(Request $request, string $name): ?string
{
    foreach ($request->data() as $part) {
        if (is_array($part) && ($part['name'] ?? null) === $name) {
            return (string) $part['contents'];
        }
    }

    return null;
}

function useAzure(): void
{
    app(CredentialVault::class)->put('azure', 'api_key', 'azure_test_key_1234567890');
    app(SettingsRepository::class)->set('azure.endpoint', 'https://speech.example.cognitiveservices.azure.com');
}

it('counts Arabic and mixed Arabic and English in categories of their own', function () {
    Queue::fake();
    $this->admin = $this->signInAsAdmin();
    $routes = app(SettingsRepository::class)->get('routing.final');
    $lab = app(AccuracyLab::class);
    $arabic = gulfSession($this, 'ar');
    $mixed = gulfSession($this, 'ar');

    expect(AccuracyLab::CATEGORIES)->toMatchArray(['ar' => 'Arabic', 'ar+en' => 'Mixed (Arabic and English)'])
        ->and($lab->categoryOptions($arabic))->toHaveKeys(['ar', 'ar+en']);

    $lab->setReference($arabic, 'مرحبا كيف حالك');
    $lab->setReference($mixed, 'الميتنج بكرة الساعة عشرة okay', null, 'ar+en');
    gulfRun($arabic, 'elevenlabs', 'مرحبا كيف حالك');
    gulfRun($mixed, 'soniox', 'الميتنج بكرة الساعة عشرة okay');
    gulfRun($mixed, 'groq', 'الميتنج بكرة الساعة عشر');
    foreach ([$arabic, $mixed] as $session) {
        $lab->scoreSession($session->refresh());
    }

    expect($lab->category($mixed->refresh()))->toBe('ar+en');
    $report = $lab->report($this->admin->current_workspace_id);
    expect(collect($report['languages'])->pluck('label', 'language')->all())->toBe(['ar' => 'Arabic', 'ar+en' => 'Mixed (Arabic and English)'])
        ->and(collect($report['languages'])->pluck('winner', 'language')->all())->toBe(['ar' => 'elevenlabs', 'ar+en' => 'soniox']);

    // Mixed Arabic and English has no engine list of its own: its winner is shown, and changes no list.
    expect($lab->useWinners($this->admin->current_workspace_id))->toBe([['language' => 'Arabic', 'provider' => 'ElevenLabs Scribe']]);
    $after = app(SettingsRepository::class)->get('routing.final');
    expect($after['ar'])->toBe($routes['ar'])
        ->and($after['auto'])->toBe($routes['auto'])
        ->and($after['other'])->toBe($routes['other']);
});

it('offers Microsoft for Arabic and Urdu in Compare engines only, never on a route', function () {
    useAzure();
    $router = app(LanguageRouter::class);
    $comparison = app(EngineComparison::class);

    expect($comparison->choices('ar'))->toContain(SttProviderKey::AzureMai)
        ->and($comparison->choices('ur'))->toContain(SttProviderKey::AzureMai)
        ->and($comparison->choices('fr'))->not->toContain(SttProviderKey::AzureMai)
        ->and($comparison->choices('en'))->toContain(SttProviderKey::AzureMai)
        // Re-transcribe and the routes: as before, English only.
        ->and($router->candidates('ar'))->not->toContain(SttProviderKey::AzureMai)
        ->and($router->candidates('en'))->toContain(SttProviderKey::AzureMai);

    // Even an engine list that names Microsoft first never sends Arabic or Urdu there.
    app(SettingsRepository::class)->set('routing.final', [...LanguageRouter::DEFAULT_FINAL_ROUTES, 'ar' => ['azure_mai', 'groq'], 'ur' => ['azure_mai', 'groq']]);
    app(CredentialVault::class)->put('groq', 'api_key', 'gsk_test_key_1234567890');
    expect($router->final('ar', SttUseCase::FinalTranscript)->provider)->not->toBe(SttProviderKey::AzureMai)
        ->and($router->final('ur', SttUseCase::FinalTranscript)->provider)->not->toBe(SttProviderKey::AzureMai);
});

it('never makes Microsoft the first engine of Arabic, Urdu or mixed calls, however well it does there', function () {
    Queue::fake();
    $this->admin = $this->signInAsAdmin();
    useAzure();
    $routes = app(SettingsRepository::class)->get('routing.final');
    $lab = app(AccuracyLab::class);
    $words = 'the invoice is ready';
    $runs = [];
    foreach (['ar' => 'ar', 'ur' => 'ur', 'auto' => 'ur'] as $category => $language) {
        $session = gulfSession($this, $language);
        $lab->setReference($session, $words, null, $category);
        $runs[$category] = gulfRun($session, 'azure_mai', $words, 'MAI-Transcribe-2.5', $language);
        gulfRun($session, 'groq', 'the invoice', null, $language);
        $lab->scoreSession($session->refresh());
    }

    // The Lab says who did best; no list changes for it.
    expect(collect($lab->report($this->admin->current_workspace_id)['languages'])->pluck('winner', 'language')->unique()->values()->all())->toBe(['azure_mai:MAI-Transcribe-2.5'])
        ->and($lab->useWinners($this->admin->current_workspace_id))->toBe([])
        ->and(app(SettingsRepository::class)->get('routing.final'))->toBe($routes);
    // "Make default for Arabic" on the run says no.
    expect(fn () => app(EngineComparison::class)->pick($runs['ar']))->toThrow(RuntimeException::class, 'can only be compared in Arabic');
    expect(app(SettingsRepository::class)->get('routing.final'))->toBe($routes);

    // English, which it may write, as before.
    $english = gulfSession($this, 'en');
    app(EngineComparison::class)->pick(gulfRun($english, 'azure_mai', $words, null, 'en'));
    expect(app(SettingsRepository::class)->get('routing.final')['en'][0])->toBe('azure_mai');
});

it('knows each engine\'s models and refuses one it does not know', function () {
    expect(EnginePick::parse('elevenlabs:scribe_v3'))->toEqual(new EnginePick(SttProviderKey::ElevenLabs, 'scribe_v3'))
        ->and(EnginePick::parse('azure_mai:MAI-Transcribe-2')?->model)->toBe('MAI-Transcribe-2')
        // Soniox's models follow with its driver: until then it runs as set on Settings.
        ->and(EnginePick::parse('soniox:stt-async-v6'))->toBeNull()
        ->and(EnginePick::optionsFor(SttProviderKey::ElevenLabs))->toBe(['elevenlabs' => 'ElevenLabs Scribe', 'elevenlabs:scribe_v2' => 'ElevenLabs Scribe · Scribe v2', 'elevenlabs:scribe_v3' => 'ElevenLabs Scribe · Scribe v3'])
        ->and(EnginePick::optionsFor(SttProviderKey::Groq))->toBe(['groq' => 'Groq Whisper large-v3'])
        // A preview says so where it is chosen, and not in a result.
        ->and(EnginePick::optionsFor(SttProviderKey::AzureMai)['azure_mai:MAI-Transcribe-2.5'])->toBe('Azure Speech (MAI-Transcribe) · MAI-Transcribe-2.5 (preview: only with test recordings)')
        ->and(EnginePick::optionsFor(SttProviderKey::AzureMai)['azure_mai:MAI-Transcribe-2'])->toBe('Azure Speech (MAI-Transcribe) · MAI-Transcribe-2')
        ->and(EnginePick::parse('azure_mai:MAI-Transcribe-2.5')?->label())->toBe('Azure Speech (MAI-Transcribe) · MAI-Transcribe-2.5')
        ->and(EnginePick::parse('groq'))->toEqual(new EnginePick(SttProviderKey::Groq, null))
        ->and(EnginePick::parse('elevenlabs:scribe_v9'))->toBeNull()
        ->and(EnginePick::parse('groq:whisper-9'))->toBeNull()
        ->and(EnginePick::parse('nope'))->toBeNull()
        ->and(EnginePick::chosenModel(SttProviderKey::ElevenLabs, 'scribe_v3'))->toBe('scribe_v3')
        ->and(EnginePick::chosenModel(SttProviderKey::AzureMai, 'scribe_v3'))->toBeNull()
        ->and(EnginePick::chosenModel(SttProviderKey::ElevenLabs, ''))->toBeNull()
        ->and(EnginePick::chosenModel(SttProviderKey::ElevenLabs, null))->toBeNull();
});

it('starts one run per engine and model, keeps the model with the run, and replaces the earlier run of the same model only', function () {
    Queue::fake();
    $this->admin = $this->signInAsAdmin();
    app(CredentialVault::class)->put('elevenlabs', 'api_key', 'el_test_key_1234567890');
    app(CredentialVault::class)->put('soniox', 'api_key', 'soniox_test_key_1234567890');
    app(SettingsRepository::class)->set('plans.premium_engines_for_all', true);
    $session = gulfSession($this, 'ar');
    $this->isolatedStorage();
    $this->readyRecording($session);
    $comparison = app(EngineComparison::class);

    $runs = $comparison->start($session, [EnginePick::parse('elevenlabs:scribe_v3'), SttProviderKey::Soniox, null], 'ar');
    expect(collect($runs)->map(fn (Transcript $r): array => [$r->provider, $r->meta['model_choice'] ?? null])->all())
        ->toBe([['elevenlabs', 'scribe_v3'], ['soniox', null]]);
    Queue::assertPushed(TranscribeFinalJob::class, 2);
    expect(collect($comparison->results($session))->pluck('model', 'label')->all())->toBe(['ElevenLabs Scribe' => 'Scribe v3', 'Soniox' => null]);
    // The page knows the words' language, so Arabic stands in Arabic letters and not in Urdu's.
    $session->trials()->update(['status' => TranscriptStatus::Completed, 'text' => 'السلام عليكم']);
    expect(view('filament.pages.engine-results', ['runs' => $comparison->results($session), 'canSetDefault' => true])->render())
        ->toContain('<div class="el-text" dir="auto" lang="ar">السلام عليكم</div>');

    // Two models of one engine are both taken: v3 again in place of its own earlier run, v2 after it. Soniox stays as it is.
    $shown = fn (): array => array_map(fn (array $r): string => $r['label'].' '.$r['model'].': '.$r['status'].($r['waits'] ? ', waits' : ''), $comparison->results($session));
    $two = $comparison->start($session, [EnginePick::parse('elevenlabs:scribe_v3'), EnginePick::parse('elevenlabs:scribe_v2')], 'ar');
    expect(array_map(fn (Transcript $r): array => [$r->provider, $r->meta['model_choice']], $two))->toBe([['elevenlabs', 'scribe_v3'], ['elevenlabs', 'scribe_v2']])
        ->and($session->trials()->pluck('id')->sort()->values()->all())->toBe(collect([$runs[1]->id, $two[0]->id])->sort()->values()->all())
        ->and($shown())->toBe(['Soniox : completed', 'ElevenLabs Scribe Scribe v3: pending', 'ElevenLabs Scribe Scribe v2: pending, waits']);
    Queue::assertPushed(TranscribeFinalJob::class, 3);

    // Asked for once more while v3 runs: v2 still waits, once.
    $comparison->start($session, [EnginePick::parse('elevenlabs:scribe_v2')], 'ar');
    expect($shown())->toBe(['Soniox : completed', 'ElevenLabs Scribe Scribe v3: pending', 'ElevenLabs Scribe Scribe v2: pending, waits']);
    Queue::assertPushed(TranscribeFinalJob::class, 3);

    // v3 has ended: v2 starts, and v3's result stays.
    $two[0]->update(['status' => TranscriptStatus::Completed, 'text' => 'السلام عليكم']);
    $comparison->start($session, [EnginePick::parse('elevenlabs:scribe_v2')], 'ar');
    expect($shown())->toBe(['Soniox : completed', 'ElevenLabs Scribe Scribe v3: completed', 'ElevenLabs Scribe Scribe v2: pending'])
        ->and($session->trials()->get()->map(fn (Transcript $r): string => $r->provider.':'.($r->meta['model_choice'] ?? ''))->sort()->values()->all())
        ->toBe(['elevenlabs:scribe_v2', 'soniox:']);
    Queue::assertPushed(TranscribeFinalJob::class, 4);
});

it('sends the chosen model to the engine', function (string $driver, string $model, Closure $sent, ?string $ran) {
    $audio = tempnam(sys_get_temp_dir(), 'gulf-model');
    file_put_contents($audio, str_repeat("\0", 64));
    app(CredentialVault::class)->put('elevenlabs', 'api_key', 'el_test_key_1234567890');
    app(CredentialVault::class)->put('soniox', 'api_key', 'soniox_test_key_1234567890');
    useAzure();
    Http::fake([
        'api.elevenlabs.io/*' => Http::response(['transcription_id' => 't1', 'text' => 'مرحبا', 'language_code' => 'ar', 'words' => [['text' => 'مرحبا', 'start' => 0.0, 'end' => 0.9, 'type' => 'word']]]),
        'speech.example.cognitiveservices.azure.com/*' => Http::response(['phrases' => [['offsetMilliseconds' => 0, 'durationMilliseconds' => 900, 'text' => 'مرحبا', 'words' => []]]]),
        '*' => Http::response([]),
    ]);
    try {
        $result = app($driver)->submitFinal(gulfRequest($audio, $model));
    } finally {
        @unlink($audio);
    }

    Http::assertSent($sent);
    if ($ran !== null) {
        expect($result->result?->meta['model'] ?? null)->toBe($ran);
    }
})->with([
    'Scribe v3' => [ElevenLabsDriver::class, 'scribe_v3', fn (Request $r): bool => gulfPart($r, 'model_id') === 'scribe_v3', null],
    'Scribe as set when none is chosen' => [ElevenLabsDriver::class, '', fn (Request $r): bool => gulfPart($r, 'model_id') === 'scribe_v2', null],
    'a model of another engine is not sent' => [ElevenLabsDriver::class, 'MAI-Transcribe-2.5', fn (Request $r): bool => gulfPart($r, 'model_id') === 'scribe_v2', null],
    'MAI-Transcribe-2.5' => [AzureMaiDriver::class, 'MAI-Transcribe-2.5',
        fn (Request $r): bool => str_contains((string) gulfPart($r, 'definition'), '"model":"MAI-Transcribe-2.5"') && str_contains((string) gulfPart($r, 'definition'), '"locales":["ar"]'), 'MAI-Transcribe-2.5'],
    'MAI-Transcribe-2 as set when none is chosen' => [AzureMaiDriver::class, '',
        fn (Request $r): bool => str_contains((string) gulfPart($r, 'definition'), '"model":"MAI-Transcribe-2"'), 'MAI-Transcribe-2'],
]);

it('runs a comparison\'s model only on the comparison run: as the transcript, it runs as set on Settings', function () {
    $audio = tempnam(sys_get_temp_dir(), 'gulf-model');
    file_put_contents($audio, str_repeat("\0", 64));
    app(CredentialVault::class)->put('elevenlabs', 'api_key', 'el_test_key_1234567890');
    Http::fake(['*' => Http::response(['transcription_id' => 't1', 'text' => 'x', 'language_code' => 'ar', 'words' => [['text' => 'x', 'start' => 0.0, 'end' => 0.9, 'type' => 'word']]])]);
    $final = (new Transcript)->forceFill(['id' => '01gulfmodelrun0000000000002', 'kind' => TranscriptKind::Final, 'meta' => ['model_choice' => 'scribe_v3']]);

    try {
        app(ElevenLabsDriver::class)->submitFinal(new FinalJobRequest($final, new CaptureSession, new Recording(['mime' => 'audio/wav', 'channels' => 1]),
            $audio, null, null, null, null, [], 'ar', null));
    } finally {
        @unlink($audio);
    }
    Http::assertSent(fn (Request $r): bool => gulfPart($r, 'model_id') === 'scribe_v2');
});

it('never runs the standard Azure model under the name of a chosen MAI model', function () {
    $audio = tempnam(sys_get_temp_dir(), 'gulf-model');
    file_put_contents($audio, str_repeat("\0", 64));
    useAzure();
    Http::fake(['*' => Http::response(['phrases' => []])]);
    $request = new FinalJobRequest((new Transcript)->forceFill(['id' => '01gulfmodelrun0000000000001', 'kind' => TranscriptKind::Trial, 'meta' => ['model_choice' => 'MAI-Transcribe-2.5']]), new CaptureSession,
        new Recording(['mime' => 'audio/ogg', 'channels' => 2]), $audio, null, null, null, null, [], 'ar', null);

    try {
        expect(fn () => app(AzureMaiDriver::class)->submitFinal($request))->toThrow(ProviderJobFailed::class, 'MAI-Transcribe needs this stereo recording');
    } finally {
        @unlink($audio);
    }
    Http::assertNothingSent();
});

/** Two Arabic references scored for Groq and for Scribe v2 and v3; v3 makes no mistake, Groq the most. */
function gulfScribeScores(object $test): AccuracyLab
{
    $lab = app(AccuracyLab::class);
    $first = gulfSession($test, 'ar');
    $second = gulfSession($test, 'ar');
    foreach ([$first, $second] as $session) {
        $lab->setReference($session, 'مرحبا كيف حالك اليوم');
        gulfRun($session, 'groq', 'مرحبا كيف', null);
    }
    gulfRun($first, 'elevenlabs', 'مرحبا كيف حالك', 'scribe_v2');
    gulfRun($second, 'elevenlabs', 'مرحبا كيف حالك اليوم', 'scribe_v3');
    foreach ([$first, $second] as $session) {
        $lab->scoreSession($session->refresh());
    }

    return $lab;
}

it('scores each model of an engine apart, and a winner that new recordings would not run changes no list and says why', function () {
    Queue::fake();
    $this->admin = $this->signInAsAdmin();
    $routes = app(SettingsRepository::class)->get('routing.final');
    $lab = gulfScribeScores($this);

    $arabic = collect($lab->report($this->admin->current_workspace_id)['languages'])->firstWhere('language', 'ar');
    expect($arabic['winner'])->toBe('elevenlabs:scribe_v3')
        ->and(collect($arabic['engines'])->pluck('label', 'provider')->all())->toBe([
            'elevenlabs:scribe_v3' => 'ElevenLabs Scribe · Scribe v3',
            'elevenlabs:scribe_v2' => 'ElevenLabs Scribe · Scribe v2',
            'groq' => 'Groq Whisper large-v3',
        ])
        ->and(collect($arabic['engines'])->pluck('model', 'provider')->all())->toBe(['elevenlabs:scribe_v3' => 'scribe_v3', 'elevenlabs:scribe_v2' => 'scribe_v2', 'groq' => null]);

    // Settings runs Scribe v2, so an ElevenLabs put first for v3's sake would give new recordings v2.
    $why = 'New recordings run Scribe v2, the ElevenLabs Scribe model on Settings, not Scribe v3.';
    expect($arabic['winner_note'])->toBe($why)
        ->and($lab->useWinners($this->admin->current_workspace_id))->toBe([])
        ->and(app(SettingsRepository::class)->get('routing.final'))->toBe($routes);

    // The page shows the winner with the reason, and pressing the button says it too.
    Filament::setCurrentPanel('admin');
    $this->panelComponent(LabPage::class)->assertSee('ElevenLabs Scribe · Scribe v3')->assertSee($why)
        ->callAction('apply_winners')
        ->assertNotified(Notification::make()->title('No list was changed.')->body('Arabic: '.$why)->warning());
    expect(app(SettingsRepository::class)->get('routing.final'))->toBe($routes)
        ->and(AuditEvent::query()->where('event', 'settings_changed')->exists())->toBeFalse();
});

it('puts an engine first for a chosen model that is the one on Settings', function () {
    Queue::fake();
    $this->admin = $this->signInAsAdmin();
    $settings = app(SettingsRepository::class);
    $lab = app(AccuracyLab::class);
    $session = gulfSession($this, 'en');
    $lab->setReference($session, 'the invoice is ready');
    gulfRun($session, 'groq', 'the invoice', null, 'en');
    gulfRun($session, 'azure_mai', 'the invoice is ready', 'MAI-Transcribe-2', 'en');
    $lab->scoreSession($session->refresh());
    $note = fn (): ?string => $lab->report($this->admin->current_workspace_id)['languages'][0]['winner_note'];

    // Azure runs its standard model: MAI's score is not that model's.
    $settings->set('azure.model', 'standard');
    $routes = $settings->get('routing.final');
    expect($note())->toBe('New recordings run the standard model, the Azure Speech (MAI-Transcribe) model on Settings, not MAI-Transcribe-2.')
        ->and($lab->useWinners($this->admin->current_workspace_id))->toBe([])
        ->and($settings->get('routing.final'))->toBe($routes);

    $settings->set('azure.model', 'MAI-Transcribe-2');
    expect($note())->toBeNull()
        ->and($lab->useWinners($this->admin->current_workspace_id))->toBe([['language' => 'English', 'provider' => 'Azure Speech (MAI-Transcribe) · MAI-Transcribe-2']])
        ->and($settings->get('routing.final')['en'][0])->toBe('azure_mai');
});

it('makes a run the default only when new recordings would run its model', function () {
    $this->admin = $this->signInAsAdmin();
    $settings = app(SettingsRepository::class);
    $settings->set('routing.final', [...LanguageRouter::DEFAULT_FINAL_ROUTES, 'ar' => ['soniox', 'elevenlabs', 'groq']]);
    $comparison = app(EngineComparison::class);
    $session = gulfSession($this, 'ar');
    $this->readyRecording($session);
    $run = gulfRun($session, 'elevenlabs', 'مرحبا', 'scribe_v3');
    $why = 'New recordings run Scribe v2, the ElevenLabs Scribe model on Settings, not Scribe v3.';

    // The results say why in place of the button, and the server refuses it whatever the page sends.
    expect($comparison->results($session)[0]['not_default'])->toBe($why);
    $page = $this->panelComponent(ViewCaptureSession::class, ['record' => $session->id])->mountAction('engine_results');
    expect($this->modalHtml($page))->toContain($why)->not->toContain('Make default for');
    $page->call('pickEngine', $run->id)->assertNotified($why);
    expect($settings->get('routing.final')['ar'][0])->toBe('soniox');

    $run->forceFill(['meta' => ['comparison' => true, 'model_choice' => 'scribe_v2']])->save();
    expect($comparison->results($session)[0]['not_default'])->toBeNull();
    $comparison->pick($run->refresh());
    expect($settings->get('routing.final')['ar'][0])->toBe('elevenlabs');
});

/** A stereo call as Ogg, with a file per side when [$sides], each stored as its own upload would be. */
function gulfStereo(object $test, CaptureSession $session, bool $sides): void
{
    $test->readyRecording($session, str_repeat('o', 4096), 'audio/ogg');
    $uploads = app(ChunkedUploadService::class);
    foreach ($sides ? ['channel_1', 'channel_2'] : [] as $role) {
        $sound = str_repeat($role, 512);
        $side = $uploads->createRecording($session, ['role' => $role, 'mime' => 'audio/flac', 'channels' => 1, 'size_bytes' => strlen($sound), 'sha256' => hash('sha256', $sound)], 1024 * 1024);
        $source = $uploads->tempPath('side');
        file_put_contents($source, $sound);
        $uploads->storeEncrypted($side, $source);
        @unlink($source);
    }
}

it('sends MAI the file of each side when it was chosen by name, also while Settings runs the standard model', function (?string $model, int $requests, int $billedSides) {
    $this->admin = $this->signInAsAdmin();
    useAzure();
    app(SettingsRepository::class)->set('azure.model', 'standard');
    $phrases = ['phrases' => [['offsetMilliseconds' => 0, 'durationMilliseconds' => 900, 'text' => 'the invoice is ready', 'words' => []]]];
    Http::fake(['speech.example.cognitiveservices.azure.com/*' => Http::response($phrases)]);
    $session = gulfSession($this, 'en');
    gulfStereo($this, $session, sides: true);
    $run = $session->allTranscripts()->create(['kind' => TranscriptKind::Trial, 'provider' => 'azure_mai', 'status' => TranscriptStatus::Pending,
        'language' => 'en', 'meta' => array_filter(['comparison' => true, 'model_choice' => $model])]);

    (new TranscribeFinalJob($run->id))->handle(app(SttManager::class), app(ChunkedUploadService::class), app(TranscriptStore::class));

    expect($run->refresh()->status)->toBe(TranscriptStatus::Completed)
        ->and($run->meta['model'] ?? null)->toBe($model ?? 'standard');
    Http::assertSentCount($requests);
    Http::assertSent(fn (Request $r): bool => $model === null
        ? str_contains((string) gulfPart($r, 'definition'), '"channels":[0,1]')
        : str_contains((string) gulfPart($r, 'definition'), '"model":"'.$model.'"'));
    // Billed for what was sent: each side of its own, or the one file.
    expect(UsageLedgerEntry::query()->withoutGlobalScopes()->where('transcript_id', $run->id)->value('billed_ms'))->toEqual(600_000 * $billedSides);
})->with([
    'MAI-Transcribe-2.5 by name' => ['MAI-Transcribe-2.5', 2, 2],
    'MAI-Transcribe-2 by name' => ['MAI-Transcribe-2', 2, 2],
    'as set on Settings' => [null, 1, 1],
]);

it('offers MAI by name for a stereo recording only with a file per side', function () {
    Queue::fake();
    $this->admin = $this->signInAsAdmin();
    useAzure();
    app(SettingsRepository::class)->set('azure.model', 'standard');
    $comparison = app(EngineComparison::class);
    $mai = ['azure_mai:MAI-Transcribe-2', 'azure_mai:MAI-Transcribe-2.5'];

    $without = gulfSession($this, 'en');
    gulfStereo($this, $without, sides: false);
    expect(array_keys($comparison->options('en', $without)))->toContain('azure_mai')->not->toContain(...$mai);
    // Nor when the page sends it all the same: no run that can only fail.
    expect(fn () => $comparison->start($without, [EnginePick::parse($mai[1])], 'en'))->toThrow(RuntimeException::class, 'one file per side');
    expect($without->trials()->exists())->toBeFalse();

    $with = gulfSession($this, 'en');
    gulfStereo($this, $with, sides: true);
    expect(array_keys($comparison->options('en', $with)))->toContain('azure_mai', ...$mai);
    // One channel, or a WAV this server splits itself, needs no side files.
    $without->recordings()->update(['channels' => 1]);
    expect(array_keys($comparison->options('en', $without->refresh())))->toContain(...$mai);
    $without->recordings()->update(['channels' => 2, 'mime' => 'audio/wav']);
    expect(array_keys($comparison->options('en', $without->refresh())))->toContain(...$mai);
});

it('pays for a run once: one that is at its engine is kept, and a version thrown away there is counted', function () {
    Queue::fake();
    $this->admin = $this->signInAsAdmin();
    app(CredentialVault::class)->put('elevenlabs', 'api_key', 'el_test_key_1234567890');
    $session = gulfSession($this, 'ar');
    $this->readyRecording($session);
    $comparison = app(EngineComparison::class);
    $ledger = fn () => UsageLedgerEntry::query()->withoutGlobalScopes()->where('capture_session_id', $session->id);
    $start = fn (string $model): ?Transcript => $comparison->start($session, [EnginePick::parse('elevenlabs:'.$model)], 'ar')[0] ?? null;

    // Never sent to the engine: nothing to pay.
    $start('scribe_v2');
    $working = $start('scribe_v2');
    expect($ledger()->count())->toBe(0);

    // At the engine, its answer comes by webhook. Asked for again, it was replaced here, counted, and run a second time: two
    // payments for one result, which nobody asks for. Now it stays, and the second click starts nothing.
    $working->forceFill(['status' => TranscriptStatus::Submitted, 'provider_job_id' => 'job-1', 'attempts' => 1])->save();
    expect($start('scribe_v2'))->toBeNull()
        ->and($session->trials()->sole()->id)->toBe($working->id)
        ->and($ledger()->count())->toBe(0);

    // A finished run has its row already: replacing it adds none, nor does another model that waits for it.
    $working->forceFill(['status' => TranscriptStatus::Completed])->save();
    app(UsageLedger::class)->recordFinal($working, new NormalizedTranscript('x', []));
    $done = $start('scribe_v2');
    $start('scribe_v3');
    expect($ledger()->sole()->transcript_id)->toBe($working->id);

    // The second version of the recording gives way to a run while its engine works on it: both sides of its ten minutes are
    // its cost, and none of the plan's minutes are taken for words nobody got.
    $second = $session->allTranscripts()->create(['kind' => TranscriptKind::Alternate, 'provider' => 'elevenlabs', 'status' => TranscriptStatus::Submitted,
        'language' => 'ar', 'provider_job_id' => 'job-2', 'meta' => []]);
    $done->forceFill(['status' => TranscriptStatus::Completed, 'text' => 'x', 'segments' => []])->save();
    $comparison->useAsTranscript($done);
    expect($ledger()->count())->toBe(2)
        ->and($ledger()->where('transcript_id', $second->id)->sole()->only(['channels', 'duration_ms', 'billed_ms']))->toEqual(['channels' => 2, 'duration_ms' => 600_000, 'billed_ms' => 0])
        ->and((float) $ledger()->where('transcript_id', $second->id)->sole()->cost_usd)->toBeGreaterThan(0.0);
});

it('lists every model of an engine in the Compare engines dialog and queues the picked ones', function () {
    Queue::fake();
    $this->admin = $this->signInAsAdmin();
    app(CredentialVault::class)->put('elevenlabs', 'api_key', 'el_test_key_1234567890');
    app(CredentialVault::class)->put('soniox', 'api_key', 'soniox_test_key_1234567890');
    useAzure();
    $session = gulfSession($this, 'ar');
    $recording = $this->readyRecording($session);
    // MAI reads one side at a time: a stereo recording without a file per side is not offered to it, in any language.
    expect(app(EngineComparison::class)->choices('ar', $session))->not->toContain(SttProviderKey::AzureMai);
    $recording->update(['channels' => 1]);
    expect(app(EngineComparison::class)->choices('ar', $session->refresh()))->toContain(SttProviderKey::AzureMai);

    $page = $this->panelComponent(ViewCaptureSession::class, ['record' => $session->id])->mountAction('compare_engines');
    expect($this->modalHtml($page))->toContain('ElevenLabs Scribe · Scribe v3')->toContain('Azure Speech (MAI-Transcribe) · MAI-Transcribe-2.5')
        // What a new run takes away is said before the click, not found out after it.
        ->toContain('Two versions of one engine run one after the other, and both results stay. A new run of the same version replaces its earlier run on this recording, with its text and score.');
    $this->panelComponent(ViewCaptureSession::class, ['record' => $session->id])
        ->callAction('compare_engines', data: ['language' => 'ar', 'engines' => ['elevenlabs:scribe_v3', 'azure_mai:MAI-Transcribe-2.5', 'soniox']])
        ->assertHasNoActionErrors();

    expect($session->trials()->get()->map(fn (Transcript $r): string => $r->provider.':'.($r->meta['model_choice'] ?? ''))->sort()->values()->all())
        ->toBe(['azure_mai:MAI-Transcribe-2.5', 'elevenlabs:scribe_v3', 'soniox:']);
});
