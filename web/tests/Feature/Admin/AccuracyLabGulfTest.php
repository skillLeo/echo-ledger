<?php

declare(strict_types=1);

use App\Enums\SttProviderKey;
use App\Enums\SttUseCase;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Filament\Resources\CaptureSessions\Pages\ViewCaptureSession;
use App\Jobs\TranscribeFinalJob;
use App\Models\CaptureSession;
use App\Models\Recording;
use App\Models\Transcript;
use App\Services\Accuracy\AccuracyLab;
use App\Services\Accuracy\EnginePick;
use App\Services\CredentialVault;
use App\Services\EngineComparison;
use App\Services\Entitlements\PlanLimits;
use App\Services\SettingsRepository;
use App\Stt\Data\FinalJobRequest;
use App\Stt\Drivers\AzureMaiDriver;
use App\Stt\Drivers\ElevenLabsDriver;
use App\Stt\Exceptions\ProviderJobFailed;
use App\Stt\LanguageRouter;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Admin\Support\AdminTestHelpers;

uses(AdminTestHelpers::class);

/*
 * The Accuracy Lab for the Gulf work: Arabic and mixed Arabic and English are categories of their own; Microsoft may be
 * compared on Arabic and Urdu, but never routes a recording there; and a comparison can name the exact model of an engine
 * (Scribe v2 or v3, MAI-Transcribe 2 or 2.5), which is sent to the engine and kept with the result.
 */

beforeEach(function () {
    $this->provesOnSignIn = true;
    Filament::setCurrentPanel('app');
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
        ->and(EnginePick::parse('azure_mai:MAI-Transcribe-2.5')?->label())->toBe('Azure Speech (MAI-Transcribe) · MAI-Transcribe-2.5')
        ->and(EnginePick::parse('groq'))->toEqual(new EnginePick(SttProviderKey::Groq, null))
        ->and(EnginePick::parse('elevenlabs:scribe_v9'))->toBeNull()
        ->and(EnginePick::parse('groq:whisper-1'))->toBeNull()
        ->and(EnginePick::parse('nope'))->toBeNull()
        ->and(EnginePick::chosenModel(SttProviderKey::ElevenLabs, 'scribe_v3'))->toBe('scribe_v3')
        ->and(EnginePick::chosenModel(SttProviderKey::AzureMai, 'scribe_v3'))->toBeNull()
        ->and(EnginePick::chosenModel(SttProviderKey::ElevenLabs, ''))->toBeNull()
        ->and(EnginePick::chosenModel(SttProviderKey::ElevenLabs, null))->toBeNull();
});

it('starts one run per engine, keeps the model with the run, and replaces the engine\'s earlier run', function () {
    Queue::fake();
    $this->admin = $this->signInAsAdmin();
    app(CredentialVault::class)->put('elevenlabs', 'api_key', 'el_test_key_1234567890');
    app(CredentialVault::class)->put('soniox', 'api_key', 'soniox_test_key_1234567890');
    app(SettingsRepository::class)->set('plans.premium_engines_for_all', true);
    $session = gulfSession($this, 'ar');
    $this->isolatedStorage();
    $this->readyRecording($session);
    $comparison = app(EngineComparison::class);
    $this->mock(PlanLimits::class)->shouldReceive('allows')->andReturnTrue();

    $runs = $comparison->start($session, [EnginePick::parse('elevenlabs:scribe_v3'), SttProviderKey::Soniox, null], 'ar');
    expect(collect($runs)->map(fn (Transcript $r): array => [$r->provider, $r->meta['model_choice'] ?? null])->all())
        ->toBe([['elevenlabs', 'scribe_v3'], ['soniox', null]]);
    Queue::assertPushed(TranscribeFinalJob::class, 2);
    expect(collect($comparison->results($session))->pluck('model', 'label')->all())->toBe(['ElevenLabs Scribe' => 'Scribe v3', 'Soniox' => null]);

    // A recording keeps one run per engine, so two models of one engine are refused, not cut down to one unsaid.
    expect(fn () => $comparison->start($session, [EnginePick::parse('elevenlabs:scribe_v3'), EnginePick::parse('elevenlabs:scribe_v2')], 'ar'))
        ->toThrow(RuntimeException::class, 'Pick one model of ElevenLabs Scribe');
    expect($session->trials()->pluck('id')->sort()->values()->all())->toBe(collect($runs)->pluck('id')->sort()->values()->all());
    Queue::assertPushed(TranscribeFinalJob::class, 2);

    $comparison->start($session, [EnginePick::parse('elevenlabs:scribe_v2')], 'ar');
    expect($session->trials()->get()->map(fn (Transcript $r): string => $r->provider.':'.($r->meta['model_choice'] ?? ''))->sort()->values()->all())
        ->toBe(['elevenlabs:scribe_v2', 'soniox:']);
});

it('sends the chosen model to the engine', function (string $driver, string $model, Closure $sent, ?string $ran) {
    $audio = tempnam(sys_get_temp_dir(), 'gulf-model');
    file_put_contents($audio, str_repeat("\0", 64));
    app(CredentialVault::class)->put('elevenlabs', 'api_key', 'el_test_key_1234567890');
    app(CredentialVault::class)->put('soniox', 'api_key', 'soniox_test_key_1234567890');
    useAzure();
    Http::fake([
        'api.elevenlabs.io/*' => Http::response(['transcription_id' => 't1', 'text' => 'مرحبا', 'language_code' => 'ar', 'words' => []]),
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
    Http::fake(['*' => Http::response(['transcription_id' => 't1', 'text' => 'x', 'language_code' => 'ar', 'words' => []])]);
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

it('scores each model of an engine apart in the Lab, and a model\'s winner puts its engine first', function () {
    Queue::fake();
    $this->admin = $this->signInAsAdmin();
    $routes = app(SettingsRepository::class)->get('routing.final');
    $lab = app(AccuracyLab::class);
    $first = gulfSession($this, 'ar');
    $second = gulfSession($this, 'ar');
    foreach ([$first, $second] as $session) {
        $lab->setReference($session, 'مرحبا كيف حالك اليوم');
        gulfRun($session, 'groq', 'مرحبا كيف', null);
    }
    gulfRun($first, 'elevenlabs', 'مرحبا كيف حالك', 'scribe_v2');
    gulfRun($second, 'elevenlabs', 'مرحبا كيف حالك اليوم', 'scribe_v3');
    foreach ([$first, $second] as $session) {
        $lab->scoreSession($session->refresh());
    }

    $arabic = collect($lab->report($this->admin->current_workspace_id)['languages'])->firstWhere('language', 'ar');
    expect($arabic['winner'])->toBe('elevenlabs:scribe_v3')
        ->and(collect($arabic['engines'])->pluck('label', 'provider')->all())->toBe([
            'elevenlabs:scribe_v3' => 'ElevenLabs Scribe · Scribe v3',
            'elevenlabs:scribe_v2' => 'ElevenLabs Scribe · Scribe v2',
            'groq' => 'Groq Whisper large-v3',
        ])
        ->and(collect($arabic['engines'])->pluck('model', 'provider')->all())->toBe(['elevenlabs:scribe_v3' => 'scribe_v3', 'elevenlabs:scribe_v2' => 'scribe_v2', 'groq' => null]);

    expect($lab->useWinners($this->admin->current_workspace_id))->toBe([['language' => 'Arabic', 'provider' => 'ElevenLabs Scribe · Scribe v3']])
        ->and(app(SettingsRepository::class)->get('routing.final')['ar'])->toBe(['elevenlabs', ...array_values(array_diff($routes['ar'], ['elevenlabs']))]);
});

it('lists every model of an engine in the Compare engines dialog and queues the picked ones', function () {
    Queue::fake();
    $this->admin = $this->signInAsAdmin();
    app(CredentialVault::class)->put('elevenlabs', 'api_key', 'el_test_key_1234567890');
    app(CredentialVault::class)->put('soniox', 'api_key', 'soniox_test_key_1234567890');
    useAzure();
    $this->mock(PlanLimits::class)->shouldReceive('allows')->andReturnTrue();
    $session = gulfSession($this, 'ar');
    $recording = $this->readyRecording($session);
    // MAI reads one side at a time: a stereo recording without a file per side is not offered to it, in any language.
    expect(app(EngineComparison::class)->choices('ar', $session))->not->toContain(SttProviderKey::AzureMai);
    $recording->update(['channels' => 1]);
    expect(app(EngineComparison::class)->choices('ar', $session->refresh()))->toContain(SttProviderKey::AzureMai);

    $page = $this->panelComponent(ViewCaptureSession::class, ['record' => $session->id])->mountAction('compare_engines');
    expect($this->modalHtml($page))->toContain('ElevenLabs Scribe · Scribe v3')->toContain('Azure Speech (MAI-Transcribe) · MAI-Transcribe-2.5');
    $this->panelComponent(ViewCaptureSession::class, ['record' => $session->id])
        ->callAction('compare_engines', data: ['language' => 'ar', 'engines' => ['elevenlabs:scribe_v3', 'azure_mai:MAI-Transcribe-2.5', 'soniox']])
        ->assertHasNoActionErrors();

    expect($session->trials()->get()->map(fn (Transcript $r): string => $r->provider.':'.($r->meta['model_choice'] ?? ''))->sort()->values()->all())
        ->toBe(['azure_mai:MAI-Transcribe-2.5', 'elevenlabs:scribe_v3', 'soniox:']);
});
