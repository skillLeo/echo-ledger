<?php

declare(strict_types=1);

use App\Enums\SttProviderKey;
use App\Enums\SttUseCase;
use App\Enums\TranscriptErrorCode;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Exceptions\RetranscribeRefused;
use App\Filament\Admin\Pages\Settings;
use App\Http\Controllers\Api\Assist\InternalAssistController;
use App\Jobs\EngineFallbackJob;
use App\Jobs\TranscribeFinalJob;
use App\Models\CaptureSession;
use App\Models\Transcript;
use App\Models\User;
use App\Services\Accuracy\AccuracyLab;
use App\Services\Accuracy\EnginePick;
use App\Services\Assist\PrepVoice;
use App\Services\CredentialVault;
use App\Services\EngineComparison;
use App\Services\FinalTranscriptCoordinator;
use App\Services\Madad\EngineKeys;
use App\Services\Retranscriber;
use App\Services\SettingsRepository;
use App\Services\SettingsTransfer;
use App\Services\ShortNoteCheck;
use App\Stt\Data\FinalJobRequest;
use App\Stt\Drivers\GeminiDriver;
use App\Stt\Exceptions\ProviderNotConfigured;
use App\Stt\LanguageRouter;
use App\Stt\SttManager;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Feature\Api\Support\Fixtures;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class);

/*
 * The privacy page names Google no more (28 December 2026). So nothing a customer says goes to Google while the one switch
 * of Gemini (`gemini.hears_customers`) is off, and off is how it ships: not when somebody stores a key again, not from a
 * stored list that names it first, not for a recording that was given to it before. The next engine of the language takes
 * its place. The workspace here is on the Personal plan: every feature and every engine, so only the switch can stop it.
 */

const GEMINI_LANGUAGES = ['en', 'ur', 'ar', 'fr', null];

beforeEach(function () {
    [$this->device] = $this->enroll(platform: 'android');
    foreach (['gemini' => 'gemini-test-key-1234567890', 'groq' => 'gsk_test_key_1234567890', 'soniox' => 'soniox-test-key-123456', 'assemblyai' => 'aai-test-key-1234567890'] as $provider => $key) {
        app(CredentialVault::class)->put($provider, 'api_key', $key);
    }
    $this->first = fn () => app(SettingsRepository::class)->set('routing.final', array_fill_keys(
        array_keys(LanguageRouter::DEFAULT_FINAL_ROUTES), ['gemini', 'groq', 'soniox', 'assemblyai']));
    $this->recording = fn (?string $language, array $with = []): CaptureSession => $this->makeReadySession($this->device, Fixtures::audio(4000), ['language' => $language, ...$with]);
    $this->transcript = fn (string $provider, ?string $language = 'en', TranscriptStatus $status = TranscriptStatus::Completed): Transcript => ($this->recording)($language, ['status' => 'completed'])
        ->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => $provider, 'status' => $status, 'language' => $language, 'text' => 'x', 'segments' => []]);
    $this->toGoogle = fn (Request $r): bool => str_contains($r->url(), 'google');
});

it('ships switched off, also with its key saved', function () {
    expect(SettingsRepository::DEFAULTS['gemini.hears_customers'] ?? null)->toBeFalse()
        ->and(app(LanguageRouter::class)->configured(SttProviderKey::Gemini))->toBeFalse();
});

it('counts only a real yes as on', function (mixed $stored) {
    app(SettingsRepository::class)->set('gemini.hears_customers', $stored);

    expect(app(LanguageRouter::class)->configured(SttProviderKey::Gemini))->toBeFalse();
})->with([[null], ['yes'], [1], [[]], ['true']]);

it('sends a finished recording to the next engine, whatever list names Gemini first', function () {
    ($this->first)();
    $router = app(LanguageRouter::class);

    foreach (GEMINI_LANGUAGES as $language) {
        foreach ([SttUseCase::FinalTranscript, SttUseCase::VoiceNote] as $use) {
            $route = $router->final($language, $use, ($this->recording)($language));
            // It is no longer what the language wanted either: nothing says "a backup engine wrote this".
            expect($route->provider)->toBe(SttProviderKey::Groq)
                ->and($route->wanted)->toBe(SttProviderKey::Groq)
                ->and($route->fallback)->toBeFalse();
        }
        expect($router->candidates($language))->not->toContain(SttProviderKey::Gemini)->toContain(SttProviderKey::Groq);
    }
});

it('gives a list that names only Gemini back to the language\'s own list', function () {
    app(SettingsRepository::class)->set('routing.final', ['ur' => ['gemini']]);

    expect(app(LanguageRouter::class)->final('ur', SttUseCase::FinalTranscript)->provider->value)->toBe(LanguageRouter::DEFAULT_FINAL_ROUTES['ur'][0]);
});

it('does not fall back on it as the engine of the use case', function () {
    foreach (['final_transcript', 'voice_note'] as $use) {
        app(SettingsRepository::class)->set('provider.'.$use, 'gemini');
    }
    foreach (['groq', 'soniox'] as $gone) {
        app(CredentialVault::class)->forget($gone, 'api_key');
    }

    foreach (GEMINI_LANGUAGES as $language) {
        expect(app(LanguageRouter::class)->final($language, SttUseCase::FinalTranscript)->provider)->toBe(SttProviderKey::AssemblyAi)
            ->and(app(SettingsRepository::class)->providerFor(SttUseCase::VoiceNote))->toBe(SttProviderKey::AssemblyAi);
    }
});

it('takes an Automatic recording away from it that was given to it before', function () {
    $plan = app(FinalTranscriptCoordinator::class)->plan(($this->recording)(null, ['final_provider' => 'gemini']));

    expect($plan['provider'])->toBe(SttProviderKey::Groq)->and($plan['route']->provider)->toBe(SttProviderKey::Groq);
});

it('sends a transcript that already waits for it to the next engine, and nothing to Google', function () {
    Queue::fake();
    Http::fake();
    $transcript = ($this->transcript)('gemini', 'en', TranscriptStatus::Pending);

    app()->call([new TranscribeFinalJob($transcript->id), 'handle']);

    Http::assertNotSent($this->toGoogle);
    expect($transcript->refresh()->error_code)->toBe(TranscriptErrorCode::ProviderNotConfigured->value);
    Queue::assertPushed(EngineFallbackJob::class);

    app()->call([new EngineFallbackJob($transcript->id), 'handle']);
    expect($transcript->refresh()->provider)->toBe('groq')->and($transcript->status)->toBe(TranscriptStatus::Pending);
});

it('breaks no tie of a short note', function () {
    $check = app(ShortNoteCheck::class);

    foreach (GEMINI_LANGUAGES as $language) {
        expect($check->cheapest($language, []))->not->toContain(SttProviderKey::Gemini);
        foreach (['assemblyai', 'groq', 'soniox'] as $first) {
            $note = ($this->transcript)($first, $language);
            expect($check->checkerFor($note))->not->toBe(SttProviderKey::Gemini)
                ->and($check->tieBreakerFor($note, $check->checkerFor($note)))->not->toBe(SttProviderKey::Gemini);
        }
    }
});

it('checks a short note on which two engines disagree without a word to Google', function () {
    Http::fake(['*' => Http::response([], 500)]);
    $note = ($this->recording)('en', ['status' => 'completed', 'source_app' => 'voice_note', 'duration_ms' => 2000])->transcripts()->create([
        'kind' => TranscriptKind::Final, 'provider' => 'assemblyai', 'status' => TranscriptStatus::Completed, 'language' => 'en', 'text' => 'Bring the red folder',
        'segments' => [['id' => 's1', 'channel' => 1, 'speaker' => 'Me', 'start_ms' => 0, 'end_ms' => 2000, 'text' => 'Bring the red folder']],
        'meta' => ['first_run' => ['provider' => 'groq', 'channels' => ['1' => 'Bring the wet folder']]]]);

    app(ShortNoteCheck::class)->run($note);

    Http::assertNotSent($this->toGoogle);
    // The second engine's word is still shown beside the first one's.
    expect($note->refresh()->segments[0]['check']['text'] ?? null)->toBe('Bring the wet folder');
});

it('runs Re-transcribe on the next engine', function () {
    Queue::fake();
    ($this->first)();
    $session = ($this->transcript)('assemblyai', 'ur')->captureSession;

    expect(app(Retranscriber::class)->startAs($session, 'ur')->provider)->toBe('groq');
});

it('refuses a second version by Gemini that somebody asks for by name, and keeps the one there was', function () {
    Queue::fake();
    $session = ($this->transcript)('assemblyai')->captureSession;
    $second = $session->transcripts()->create(['kind' => TranscriptKind::Alternate, 'provider' => 'groq', 'status' => TranscriptStatus::Completed, 'language' => 'en', 'text' => 'y', 'segments' => []]);

    expect(fn () => app(Retranscriber::class)->start($session, SttProviderKey::Gemini, 'en'))->toThrow(RetranscribeRefused::class);
    Queue::assertNothingPushed();
    expect($session->transcripts()->count())->toBe(2)->and($second->fresh())->not->toBeNull();
});

it('is offered in no comparison of engines, and put first nowhere', function () {
    Queue::fake();
    $session = ($this->transcript)('assemblyai', 'ur')->captureSession;
    $comparison = app(EngineComparison::class);

    expect($comparison->choices('ur', $session))->not->toContain(SttProviderKey::Gemini)
        ->and(array_keys($comparison->options('ur', $session)))->each->not->toStartWith('gemini')
        ->and(fn () => $comparison->start($session, [EnginePick::parse('gemini'), SttProviderKey::Gemini], 'ur'))->toThrow(RuntimeException::class);

    // An earlier run of it can still be the best one in the table: it is not made the first engine.
    $before = app(LanguageRouter::class)->routes('routing.final', LanguageRouter::DEFAULT_FINAL_ROUTES);
    $run = $session->transcripts()->create(['kind' => TranscriptKind::Trial, 'provider' => 'gemini', 'status' => TranscriptStatus::Completed, 'language' => 'ur', 'text' => 'x', 'segments' => []]);
    expect(app(LanguageRouter::class)->preferKey('ur', SttProviderKey::Gemini))->toBeFalse()
        ->and(fn () => $comparison->pick($run))->toThrow(RuntimeException::class)
        ->and(app(LanguageRouter::class)->routes('routing.final', LanguageRouter::DEFAULT_FINAL_ROUTES))->toBe($before);

    // "Apply winners" says why it leaves the list as it is.
    $note = fn (): ?string => (new ReflectionMethod(AccuracyLab::class, 'winnerNote'))->invoke(app(AccuracyLab::class), 'gemini', 'ur');
    expect($note())->toContain('may not hear customers');
    geminiHearsCustomers();
    expect($note())->toBeNull();
});

it('keeps it in a stored list when another engine is put first there', function () {
    ($this->first)();

    app(LanguageRouter::class)->preferKey('ur', SttProviderKey::Soniox);

    expect(app(SettingsRepository::class)->get('routing.final')['ur'])->toBe(['soniox', 'gemini', 'groq', 'assemblyai'])
        ->and(app(LanguageRouter::class)->final('ur', SttUseCase::FinalTranscript)->provider)->toBe(SttProviderKey::Soniox);
});

it('hears no voice note of Call Assistant', function () {
    $engines = (new ReflectionMethod(PrepVoice::class, 'engines'))->invoke(app(PrepVoice::class), 'ur');

    expect($engines)->not->toContain(SttProviderKey::Gemini)->not->toBeEmpty();
});

it('gives the relay no key of it: not for answers, not for the ears of a live call', function () {
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-key-1234567890');
    $answers = fn (): array => app()->call([app(InternalAssistController::class), 'providers'])->getData(true)['keys'];
    expect($answers())->toHaveKey('anthropic')->toHaveKey('groq')->not->toHaveKey('gemini');

    config(['madad.MA-04d.engines_not_allowed' => []]);
    $keys = app(EngineKeys::class);
    $keys->saveKey('gemini', 'call-key-of-nobody-0123456789', null);
    expect($keys->mayBeUsed('gemini'))->toBeFalse()->and($keys->give())->not->toHaveKey('gemini')
        ->and($keys->mayBeUsed('soniox'))->toBeTrue()->and($keys->mayBeUsed('anthropic'))->toBeTrue();

    app(SettingsRepository::class)->set('gemini.hears_customers', true);
    expect($answers())->toHaveKey('gemini')->and($keys->mayBeUsed('gemini'))->toBeTrue()->and($keys->give())->toHaveKey('gemini');

    // The switch opens nothing that the list of closed companies keeps closed.
    config(['madad.MA-04d.engines_not_allowed' => ['gemini']]);
    expect($keys->mayBeUsed('gemini'))->toBeFalse();
});

it('sends nothing even when something calls it by itself, and still deletes what it left there', function () {
    Http::fake(['*' => Http::response([], 200)]);
    $driver = app(SttManager::class)->driver(SttProviderKey::Gemini);
    expect($driver)->toBeInstanceOf(GeminiDriver::class);
    $clip = tempnam(sys_get_temp_dir(), 'clip');
    file_put_contents($clip, 'sound');

    expect(fn () => $driver->transcribeClip($clip, 2.0, 'ur'))->toThrow(ProviderNotConfigured::class);
    $session = ($this->recording)('ur');
    $waiting = $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'gemini', 'status' => TranscriptStatus::Pending, 'language' => 'ur']);
    expect(fn () => $driver->submitFinal(new FinalJobRequest($waiting, $session, $session->recordings()->firstOrFail(), $clip, null, null, null, null, [], 'ur', null)))->toThrow(ProviderNotConfigured::class);
    Http::assertNothingSent();

    $old = ($this->transcript)('gemini');
    $old->forceFill(['provider_job_id' => 'files/left1'])->save();
    $driver->deleteRemote($old);
    Http::assertSent(fn (Request $r): bool => $r->method() === 'DELETE' && str_contains($r->url(), 'files/left1'));
    @unlink($clip);
});

it('is turned on only by a person on the settings page, never by a settings file', function () {
    expect(SettingsTransfer::PORTABLE)->not->toContain('gemini.hears_customers');

    $this->provesOnSignIn = true; // saving asks Confirm it's you (Security/AdminSpendProofTest)
    $admin = User::factory()->create();
    $admin->forceFill(['is_super_admin' => true, 'app_authentication_secret' => 'JBSWY3DPEHPK3PXP'])->save();
    $this->actingAs($admin->fresh(), 'web');
    Filament::setCurrentPanel('app');
    Livewire::test(Settings::class)->set('activeTab', 'recording')->assertFormSet(['gemini_hears' => false])->assertSee('until then AssemblyAI takes')
        ->fillForm(['gemini_hears' => true])->call('save')->assertHasNoFormErrors();
    expect(app(SettingsRepository::class)->get('gemini.hears_customers'))->toBeTrue();

    Livewire::test(Settings::class)->assertFormSet(['gemini_hears' => true])
        ->fillForm(['gemini_hears' => false])->call('save')->assertHasNoFormErrors();
    expect(app(SettingsRepository::class)->get('gemini.hears_customers'))->toBeFalse();
});

it('hears customers again once somebody switches it on', function () {
    app(SettingsRepository::class)->set('gemini.hears_customers', true);
    ($this->first)();

    expect(app(LanguageRouter::class)->final('ur', SttUseCase::FinalTranscript)->provider)->toBe(SttProviderKey::Gemini)
        ->and(app(LanguageRouter::class)->candidates('ur'))->toContain(SttProviderKey::Gemini);

    // The key is still needed.
    app(CredentialVault::class)->forget('gemini', 'api_key');
    expect(app(LanguageRouter::class)->configured(SttProviderKey::Gemini))->toBeFalse();
});
