<?php

declare(strict_types=1);

use App\Enums\SttProviderKey;
use App\Enums\SttUseCase;
use App\Enums\TranscriptErrorCode;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Exceptions\RetranscribeRefused;
use App\Jobs\EngineFallbackJob;
use App\Jobs\TranscribeFinalJob;
use App\Models\CaptureSession;
use App\Models\Transcript;
use App\Services\Accuracy\EnginePick;
use App\Services\Assist\PrepVoice;
use App\Services\CredentialVault;
use App\Services\DoubleCheck;
use App\Services\EngineComparison;
use App\Services\Entitlements\Entitlements;
use App\Services\FinalTranscriptCoordinator;
use App\Services\Madad\EngineKeys;
use App\Services\Retranscriber;
use App\Services\SettingsRepository;
use App\Services\ShortNoteCheck;
use App\Services\TranscriptImprover;
use App\Stt\Drivers\ElevenLabsDriver;
use App\Stt\Exceptions\ProviderNotConfigured;
use App\Stt\LanguageRouter;
use App\Stt\SttManager;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Api\Support\Fixtures;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class);

/*
 * MX-70: no sound of a customer goes to ElevenLabs while its one switch (`elevenlabs.hears_customers`) is off, and off is
 * how it ships: not with its key saved, not from a stored list that names it first, not for a recording that was given to
 * it before. The next engine of the language takes its place, so nobody loses a transcript. The workspace here is on the
 * Personal plan: every feature and every engine, so only the switch can be what stops it.
 */

const EL_LANGUAGES = ['en', 'ur', 'ar', 'fr', null];

beforeEach(function () {
    [$this->device] = $this->enroll(platform: 'android');
    foreach (['elevenlabs' => 'el-test-key-1234567890', 'groq' => 'gsk_test_key_1234567890', 'soniox' => 'soniox-test-key-123456', 'assemblyai' => 'aai-test-key-1234567890'] as $provider => $key) {
        app(CredentialVault::class)->put($provider, 'api_key', $key);
    }
    // As the server could still have it stored: ElevenLabs first in every language.
    $this->first = fn () => app(SettingsRepository::class)->set('routing.final', array_fill_keys(
        array_keys(LanguageRouter::DEFAULT_FINAL_ROUTES), ['elevenlabs', 'groq', 'soniox', 'assemblyai']));
    $this->recording = fn (?string $language, array $with = []): CaptureSession => $this->makeReadySession($this->device, Fixtures::audio(4000), ['language' => $language, ...$with]);
    $this->transcript = fn (string $provider, ?string $language = 'en', TranscriptStatus $status = TranscriptStatus::Completed): Transcript => ($this->recording)($language, ['status' => 'completed'])
        ->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => $provider, 'status' => $status, 'language' => $language, 'text' => 'x', 'segments' => []]);
});

it('ships switched off, and names it in no list', function () {
    expect(SettingsRepository::DEFAULTS['elevenlabs.hears_customers'] ?? null)->toBeFalse()
        ->and(app(LanguageRouter::class)->configured(SttProviderKey::ElevenLabs))->toBeFalse();
    foreach (LanguageRouter::DEFAULT_FINAL_ROUTES as $language => $list) {
        expect($list)->not->toContain('elevenlabs', "the list of {$language}")->not->toBeEmpty();
    }
});

it('counts only a real yes as on', function (mixed $stored) {
    app(SettingsRepository::class)->set('elevenlabs.hears_customers', $stored);

    expect(app(LanguageRouter::class)->configured(SttProviderKey::ElevenLabs))->toBeFalse();
})->with([[null], ['yes'], [1], [[]], ['true']]);

it('sends a finished recording to the next engine, whatever list names ElevenLabs first', function () {
    ($this->first)();
    $router = app(LanguageRouter::class);

    foreach (EL_LANGUAGES as $language) {
        foreach ([SttUseCase::FinalTranscript, SttUseCase::VoiceNote] as $use) {
            $route = $router->final($language, $use, ($this->recording)($language));
            // It is no longer what the language wanted either: nothing says "a backup engine wrote this".
            expect($route->provider)->toBe(SttProviderKey::Groq)
                ->and($route->wanted)->toBe(SttProviderKey::Groq)
                ->and($route->fallback)->toBeFalse();
        }
        expect($router->candidates($language))->not->toContain(SttProviderKey::ElevenLabs)->toHaveCount(3);
    }
});

it('gives a list that names only ElevenLabs back to the language\'s own list', function () {
    app(SettingsRepository::class)->set('routing.final', ['ar' => ['elevenlabs']]);

    expect(app(LanguageRouter::class)->final('ar', SttUseCase::FinalTranscript)->provider->value)->toBe(LanguageRouter::DEFAULT_FINAL_ROUTES['ar'][0]);
});

it('does not fall back on it as the engine of the use case', function () {
    foreach (['final_transcript', 'voice_note'] as $use) {
        app(SettingsRepository::class)->set('provider.'.$use, 'elevenlabs');
    }
    foreach (['groq', 'soniox'] as $gone) {
        app(CredentialVault::class)->forget($gone, 'api_key');
    }

    foreach (EL_LANGUAGES as $language) {
        expect(app(LanguageRouter::class)->final($language, SttUseCase::FinalTranscript)->provider)->toBe(SttProviderKey::AssemblyAi)
            ->and(app(SettingsRepository::class)->providerFor(SttUseCase::VoiceNote))->toBe(SttProviderKey::AssemblyAi);
    }
});

it('takes an Automatic recording away from it that was given to it before', function () {
    $session = ($this->recording)(null, ['final_provider' => 'elevenlabs']);

    $plan = app(FinalTranscriptCoordinator::class)->plan($session);

    expect($plan['provider'])->toBe(SttProviderKey::Groq)->and($plan['route']->provider)->toBe(SttProviderKey::Groq);
});

it('sends a transcript that already waits for it to the next engine, and no sound to ElevenLabs', function () {
    Queue::fake();
    Http::fake();
    $transcript = ($this->transcript)('elevenlabs', 'en', TranscriptStatus::Pending);

    app()->call([new TranscribeFinalJob($transcript->id), 'handle']);

    Http::assertNotSent(fn (Request $r): bool => str_contains($r->url(), 'elevenlabs'));
    expect($transcript->refresh()->error_code)->toBe(TranscriptErrorCode::ProviderNotConfigured->value);
    Queue::assertPushed(EngineFallbackJob::class);

    app()->call([new EngineFallbackJob($transcript->id), 'handle']);
    expect($transcript->refresh()->provider)->toBe('groq')->and($transcript->status)->toBe(TranscriptStatus::Pending);
});

it('never lets it listen again to what Whisper was not sure of: Soniox does', function () {
    $check = app(DoubleCheck::class);
    expect($check->checkerFor(($this->transcript)('groq')))->toBe(SttProviderKey::Soniox)
        ->and($check->checkerFor(($this->transcript)('assemblyai')))->toBe(SttProviderKey::Groq);

    app(CredentialVault::class)->forget('soniox', 'api_key');
    expect($check->checkerFor(($this->transcript)('groq')))->toBeNull();
});

it('breaks a tie of two engines with Gemini, else with the next engine that has its key', function () {
    $check = app(ShortNoteCheck::class);
    $transcript = ($this->transcript)('assemblyai');
    expect($check->tieBreakerFor($transcript, SttProviderKey::Groq))->toBe(SttProviderKey::Soniox)
        ->and($check->tieBreakerFor($transcript, SttProviderKey::Soniox))->toBe(SttProviderKey::Groq)
        // Both engines that hear a clip have been heard: nobody is left, and nobody is asked twice.
        ->and($check->tieBreakerFor(($this->transcript)('groq'), SttProviderKey::Soniox))->toBeNull();

    app(CredentialVault::class)->put('gemini', 'api_key', 'gemini-test-key-1234567890');
    geminiHearsCustomers();
    expect($check->tieBreakerFor($transcript, SttProviderKey::Groq))->toBe(SttProviderKey::Gemini)
        ->and($check->tieBreakerFor(($this->transcript)('groq'), SttProviderKey::Soniox))->toBe(SttProviderKey::Gemini)
        ->and($check->checkerFor($transcript))->not->toBe(SttProviderKey::ElevenLabs);
});

it('gives a live call no key of it, whatever the list of closed companies says', function () {
    config(['madad.MA-04d.engines_not_allowed' => []]);
    $keys = app(EngineKeys::class);
    $keys->saveKey('elevenlabs', 'call-key-of-nobody-0123456789', null);
    foreach (EngineKeys::places('elevenlabs') === [] ? [] : [EngineKeys::places('elevenlabs')[0]] as $place) {
        $keys->savePlace('elevenlabs', $place, null);
    }
    expect($keys->mayBeUsed('elevenlabs'))->toBeFalse()->and($keys->give())->not->toHaveKey('elevenlabs')
        ->and($keys->mayBeUsed('soniox'))->toBeTrue();

    elevenLabsHearsCustomers(lists: false);
    expect($keys->mayBeUsed('elevenlabs'))->toBeTrue()->and($keys->give())->toHaveKey('elevenlabs');

    // The switch opens nothing that this list keeps closed.
    config(['madad.MA-04d.engines_not_allowed' => ['elevenlabs']]);
    expect($keys->mayBeUsed('elevenlabs'))->toBeFalse();
});

it('keeps the second opinion of a short note when the engine that breaks the tie cannot answer', function () {
    Http::fake(['*' => Http::response([], 500)]);
    $note = ($this->recording)('en', ['status' => 'completed', 'source_app' => 'voice_note', 'duration_ms' => 2000])->transcripts()->create([
        'kind' => TranscriptKind::Final, 'provider' => 'assemblyai', 'status' => TranscriptStatus::Completed, 'language' => 'en', 'text' => 'Bring the red folder',
        'segments' => [['id' => 's1', 'channel' => 1, 'speaker' => 'Me', 'start_ms' => 0, 'end_ms' => 2000, 'text' => 'Bring the red folder']],
        'meta' => ['first_run' => ['provider' => 'groq', 'channels' => ['1' => 'Bring the wet folder']]]]);
    $check = app(ShortNoteCheck::class);
    expect($check->tieBreakerFor($note, SttProviderKey::Groq))->toBe(SttProviderKey::Soniox);

    expect($check->run($note))->toMatchArray(['provider' => 'groq', 'tie_breaker' => null, 'reused_first_run' => true, 'disputed' => 1, 'cost_usd' => 0.0])
        ->and($note->refresh()->segments[0]['check']['text'] ?? null)->toBe('Bring the wet folder')
        ->and($note->meta['short_check']['disputed'])->toBe(1);
});

it('runs Improve and Re-transcribe on the next engine', function () {
    Queue::fake();
    ($this->first)();
    $session = ($this->transcript)('assemblyai', 'ar')->captureSession;

    $run = app(Retranscriber::class)->startAs($session, 'ar');

    expect($run->provider)->toBe('groq')
        ->and(app(TranscriptImprover::class)->overview($session->refresh())['speakers_supported'])->toBeFalse(); // Whisper's answer, not ElevenLabs'
});

it('refuses a second version by ElevenLabs that somebody asks for by name', function () {
    Queue::fake();
    $session = ($this->transcript)('assemblyai')->captureSession;

    expect(fn () => app(Retranscriber::class)->start($session, SttProviderKey::ElevenLabs, 'en'))->toThrow(RetranscribeRefused::class);
    Queue::assertNothingPushed();
    expect($session->transcripts()->count())->toBe(1);
});

it('offers it in no comparison of the Accuracy Lab, and puts it first nowhere', function () {
    Queue::fake();
    $session = ($this->transcript)('assemblyai', 'ar')->captureSession;
    $comparison = app(EngineComparison::class);

    expect($comparison->choices('ar', $session))->not->toContain(SttProviderKey::ElevenLabs)
        ->and(array_keys($comparison->options('ar', $session)))->each->not->toStartWith('elevenlabs')
        ->and(fn () => $comparison->start($session, [EnginePick::parse('elevenlabs:scribe_v3'), SttProviderKey::ElevenLabs], 'ar'))->toThrow(RuntimeException::class);

    // An earlier run of it can still be the best one in the lab's table: it is not made the first engine.
    $before = app(LanguageRouter::class)->routes('routing.final', LanguageRouter::DEFAULT_FINAL_ROUTES);
    $run = $session->transcripts()->create(['kind' => TranscriptKind::Trial, 'provider' => 'elevenlabs', 'status' => TranscriptStatus::Completed, 'language' => 'ar', 'text' => 'x', 'segments' => []]);
    expect(app(LanguageRouter::class)->preferKey('ar', SttProviderKey::ElevenLabs))->toBeFalse()
        ->and(fn () => $comparison->pick($run))->toThrow(RuntimeException::class)
        ->and(app(LanguageRouter::class)->routes('routing.final', LanguageRouter::DEFAULT_FINAL_ROUTES))->toBe($before);
});

it('keeps it in a stored list when another engine is put first there', function () {
    ($this->first)();

    app(LanguageRouter::class)->preferKey('ar', SttProviderKey::Soniox);

    expect(app(SettingsRepository::class)->get('routing.final')['ar'])->toBe(['soniox', 'elevenlabs', 'groq', 'assemblyai'])
        ->and(app(LanguageRouter::class)->final('ar', SttUseCase::FinalTranscript)->provider)->toBe(SttProviderKey::Soniox);
});

it('hears no voice note of Call Assistant', function () {
    $engines = (new ReflectionMethod(PrepVoice::class, 'engines'))->invoke(app(PrepVoice::class), 'ar');

    expect($engines)->not->toContain(SttProviderKey::ElevenLabs)->not->toBeEmpty();
});

it('is not one of the engines a plan names', function () {
    $user = $this->device->user;

    expect(app(Entitlements::class)->engines((int) $user->current_workspace_id, $user->id))->not->toContain('elevenlabs')->toContain('groq');
});

it('sends nothing even when something calls it by itself, and still deletes the copies it keeps', function () {
    Http::fake(['api.elevenlabs.io/*' => Http::response([], 200)]);
    $driver = app(SttManager::class)->driver(SttProviderKey::ElevenLabs);
    expect($driver)->toBeInstanceOf(ElevenLabsDriver::class);
    $clip = tempnam(sys_get_temp_dir(), 'clip');
    file_put_contents($clip, 'sound');

    expect(fn () => $driver->transcribeClip($clip, 2.0, 'ar'))->toThrow(ProviderNotConfigured::class);
    Http::assertNothingSent();

    $old = ($this->transcript)('elevenlabs');
    $old->forceFill(['provider_job_id' => 'job-1', 'provider_transcript_id' => 'copy-1'])->save();
    $driver->deleteRemote($old);
    Http::assertSent(fn (Request $r): bool => $r->method() === 'DELETE' && str_ends_with($r->url(), '/copy-1'));
    @unlink($clip);
});

it('hears customers again once somebody switches it on', function () {
    app(SettingsRepository::class)->set('elevenlabs.hears_customers', true);
    ($this->first)();

    expect(app(LanguageRouter::class)->final('ar', SttUseCase::FinalTranscript)->provider)->toBe(SttProviderKey::ElevenLabs)
        ->and(app(LanguageRouter::class)->candidates('ar'))->toContain(SttProviderKey::ElevenLabs);

    // The key is still needed.
    app(CredentialVault::class)->forget('elevenlabs', 'api_key');
    expect(app(LanguageRouter::class)->configured(SttProviderKey::ElevenLabs))->toBeFalse();
});
