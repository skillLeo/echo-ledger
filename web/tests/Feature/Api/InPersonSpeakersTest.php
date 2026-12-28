<?php

declare(strict_types=1);

use App\Enums\SttProviderKey;
use App\Enums\SttUseCase;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Jobs\TranscribeFinalJob;
use App\Models\CaptureSession;
use App\Models\Plan;
use App\Models\Transcript;
use App\Models\Workspace;
use App\Services\CredentialVault;
use App\Services\FinalTranscriptCoordinator;
use App\Services\SettingsRepository;
use App\Stt\Audio\AudioPrep;
use App\Stt\Drivers\AssemblyAiDriver;
use App\Stt\Drivers\ElevenLabsDriver;
use App\Stt\Drivers\SonioxDriver;
use App\Stt\LanguageRouter;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Api\Support\Fixtures;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class);

/*
 * A recording of several people in one room (REC-02, contract 2.0.0-ag): the desktop's Record now with no meeting sends
 * `recording_mode: "in_person"`, and its one-channel file has its speakers told apart by the engine (AssemblyAI speaker
 * labels, ElevenLabs diarize, Soniox speaker diarization), each as "Speaker 1", "Speaker 2", …. A voice note, and a call's
 * two channels, are as before.
 */

beforeEach(function () {
    [$this->device, $this->token] = $this->enroll(platform: 'macos');
    $this->configureAssemblyAi();
    app(CredentialVault::class)->put('elevenlabs', 'api_key', 'xi_test_key_1234567890');
    elevenLabsHearsCustomers();
    app(CredentialVault::class)->put('soniox', 'api_key', 'soniox_test_key_1234567890');
});

/** A ready one-channel recording on [$provider] with its final transcript waiting; [$session] its own fields. */
function inRoom(object $test, string $provider, array $session = ['source_app' => 'other', 'recording_mode' => 'in_person'], int $channels = 1): Transcript
{
    $s = $test->makeReadySession($test->device, Fixtures::audio(4000), ['final_provider' => $provider, 'language' => 'en', ...$session], ['channels' => $channels]);

    return $s->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => $provider, 'status' => TranscriptStatus::Pending, 'language' => 'en']);
}

/** The JSON body of the last request to [$path]. */
function lastSent(string $path): array
{
    $last = collect(Http::recorded())->filter(fn (array $pair): bool => $pair[0]->method() === 'POST' && parse_url($pair[0]->url(), PHP_URL_PATH) === $path)->last();

    return $last[0]->data();
}

it('takes in_person on a new recording, keeps it and gives it back; any other mode is refused', function () {
    $this->asToken($this->token);
    $payload = ['client_ref' => 'room-1', 'source_app' => 'other', 'recording_mode' => 'in_person', 'started_at' => now()->subMinutes(5)->toAtomString()];

    $created = $this->postJson('/api/sessions', $payload)->assertCreated()->json('session');
    expect($created['recording_mode'])->toBe('in_person')
        ->and(CaptureSession::query()->findOrFail($created['id'])->recording_mode)->toBe(CaptureSession::MODE_IN_PERSON)
        ->and($this->getJson("/api/sessions/{$created['id']}")->assertOk()->json('recording_mode'))->toBe('in_person');
    // Without it, as before.
    expect($this->postJson('/api/sessions', [...$payload, 'client_ref' => 'note-1', 'source_app' => 'voice_note', 'recording_mode' => null])
        ->assertCreated()->json('session.recording_mode'))->toBeNull();
    $this->postJson('/api/sessions', [...$payload, 'client_ref' => 'room-2', 'recording_mode' => 'conference'])->assertUnprocessable();
    // An app from before 2.0.0-ag leaves the key out: no mode.
    $old = $payload;
    unset($old['recording_mode']);
    expect($this->postJson('/api/sessions', [...$old, 'client_ref' => 'old-1'])->assertCreated()->json('session.recording_mode'))->toBeNull();
    // A voice note is one speaker: never in one room.
    $this->postJson('/api/sessions', [...$payload, 'client_ref' => 'note-2', 'source_app' => 'voice_note'])
        ->assertUnprocessable()->assertJsonValidationErrors('recording_mode');
});

it('sends a recording in one room to the first engine that tells speakers apart, Whisper on Groq only after them', function () {
    // The default routes start with Groq for English and Auto; Soniox, AssemblyAI and ElevenLabs have keys too.
    app(CredentialVault::class)->put('groq', 'api_key', 'gsk_test_key_1234567890');
    $this->asToken($this->token);
    $payload = ['source_app' => 'other', 'language' => 'en', 'started_at' => now()->subMinutes(5)->toAtomString()];
    $create = fn (string $ref, array $more = []): CaptureSession => CaptureSession::query()->findOrFail(
        $this->postJson('/api/sessions', [...$payload, 'client_ref' => $ref, ...$more])->assertCreated()->json('session.id'));

    $room = $create('room-r', ['recording_mode' => 'in_person']);
    $auto = $create('room-auto', ['recording_mode' => 'in_person', 'language' => null]);
    expect($room->final_provider)->toBe('soniox')->and($auto->final_provider)->toBe('soniox')
        ->and(app(LanguageRouter::class)->final('en', SttUseCase::FinalTranscript, $room)->provider)->toBe(SttProviderKey::Soniox)
        ->and(app(FinalTranscriptCoordinator::class)->plan($room)['provider'])->toBe(SttProviderKey::Soniox)
        // The next engine when it fails: the others that tell speakers apart before Groq.
        ->and(array_map(fn (SttProviderKey $k): string => $k->value, array_slice(app(LanguageRouter::class)->candidates('en', $room), 0, 4)))
        ->toBe(['soniox', 'assemblyai', 'elevenlabs', 'groq']);
    // Without Soniox's key, the next one on the list that tells speakers apart.
    app(CredentialVault::class)->forget('soniox', 'api_key');
    expect(app(LanguageRouter::class)->final('en', SttUseCase::FinalTranscript, $room)->provider)->toBe(SttProviderKey::AssemblyAi);
    app(CredentialVault::class)->put('soniox', 'api_key', 'soniox_test_key_1234567890');

    // A voice note and a two-channel call as before: Groq first.
    $call = $create('call-r', ['source_app' => 'whatsapp', 'artifacts' => [['role' => 'primary', 'mime' => 'audio/ogg', 'codec' => 'opus', 'channels' => 2,
        'sample_rate' => 48000, 'size_bytes' => 2048, 'sha256' => str_repeat('a', 64), 'duration_ms' => 1000]]]);
    expect($create('note-r', ['source_app' => 'voice_note'])->final_provider)->toBe('groq')
        ->and($call->final_provider)->toBe('groq')
        ->and($call->recordings()->where('role', 'primary')->value('channels'))->toBe(2)
        ->and(app(LanguageRouter::class)->final('en', SttUseCase::FinalTranscript, $call)->provider)->toBe(SttProviderKey::Groq);

    // Switched off in the console (for cost): the list's order, as any recording.
    app(SettingsRepository::class)->set('routing.in_person_speakers', false);
    expect($create('room-off', ['recording_mode' => 'in_person'])->final_provider)->toBe('groq')
        ->and(app(LanguageRouter::class)->final('en', SttUseCase::FinalTranscript, $room)->provider)->toBe(SttProviderKey::Groq);
});

it('asks AssemblyAI for speaker labels on a recording in one room, and not for a voice note or a call', function () {
    $this->fakeAssemblyAi();

    dispatch_sync(new TranscribeFinalJob(inRoom($this, 'assemblyai')->id));
    expect(lastSent('/v2/transcript'))->toMatchArray(['speaker_labels' => true, 'multichannel' => false])
        ->not->toHaveKey('speakers_expected')->not->toHaveKey('speaker_options');

    dispatch_sync(new TranscribeFinalJob(inRoom($this, 'assemblyai', ['source_app' => 'voice_note'])->id));
    expect(lastSent('/v2/transcript'))->not->toHaveKey('speaker_labels');

    // A call's two channels already tell its sides apart.
    dispatch_sync(new TranscribeFinalJob(inRoom($this, 'assemblyai', channels: 2)->id));
    expect(lastSent('/v2/transcript'))->not->toHaveKey('speaker_labels')->and(lastSent('/v2/transcript')['multichannel'])->toBeTrue();

    // With Improve's Speakers: its number.
    $run = inRoom($this, 'assemblyai');
    $run->update(['meta' => ['speakers' => 2]]);
    dispatch_sync(new TranscribeFinalJob($run->id));
    expect(lastSent('/v2/transcript'))->toMatchArray(['speaker_labels' => true, 'speakers_expected' => 2]);
});

it('asks ElevenLabs to diarize a recording in one room, and not a voice note', function () {
    $body = '';
    Http::fake(['api.elevenlabs.io/v1/speech-to-text' => function (HttpRequest $request) use (&$body) {
        $body = $request->body();

        return Http::response(['language_code' => 'en', 'text' => 'Hi', 'words' => [], 'transcription_id' => 'tr_1'], 200);
    }, '*' => Http::response([], 200)]);
    // The multipart field [$name] of the last request (read when called: the request is sent after this is made).
    $part = function (string $name) use (&$body): ?string {
        return preg_match('/name="'.$name.'"\r\n(?:[^\r\n]+\r\n)*\r\n([^\r\n]*)/', $body, $m) === 1 ? $m[1] : null;
    };

    dispatch_sync(new TranscribeFinalJob(inRoom($this, 'elevenlabs')->id));
    expect($part('diarize'))->toBe('true')->and($part('use_multi_channel'))->toBe('false')->and($part('num_speakers'))->toBeNull();

    dispatch_sync(new TranscribeFinalJob(inRoom($this, 'elevenlabs', ['source_app' => 'voice_note'])->id));
    expect($part('diarize'))->toBe('false');

    $two = inRoom($this, 'elevenlabs');
    $two->update(['meta' => ['speakers' => 2]]);
    dispatch_sync(new TranscribeFinalJob($two->id));
    expect($part('num_speakers'))->toBe('2');
});

it('asks Soniox for speaker diarization on a recording in one room, and not for a voice note', function () {
    Http::fake(function (HttpRequest $request) {
        $path = parse_url($request->url(), PHP_URL_PATH);

        return match (true) {
            $path === '/v1/files' => Http::response(['id' => 'file-1'], 201),
            $path === '/v1/transcriptions' => Http::response(['id' => 'job-1', 'status' => 'queued'], 201),
            default => Http::response(null, 204),
        };
    });

    dispatch_sync(new TranscribeFinalJob(inRoom($this, 'soniox')->id));
    expect(lastSent('/v1/transcriptions')['enable_speaker_diarization'] ?? null)->toBeTrue();

    dispatch_sync(new TranscribeFinalJob(inRoom($this, 'soniox', ['source_app' => 'voice_note'])->id));
    expect(lastSent('/v1/transcriptions'))->not->toHaveKey('enable_speaker_diarization');
});

it('labels the speakers of one channel Speaker 1, 2, … in the order they first speak, on every engine', function () {
    // AssemblyAI calls them A and B.
    $aai = app(AssemblyAiDriver::class)->normalize(['audio_channels' => 1, 'utterances' => [
        ['speaker' => 'B', 'start' => 0, 'end' => 900, 'text' => 'Salaam everyone.', 'words' => []],
        ['speaker' => 'A', 'start' => 1000, 'end' => 1900, 'text' => 'Walaikum salaam.', 'words' => []],
        ['speaker' => 'B', 'start' => 2000, 'end' => 2900, 'text' => 'Let us start.', 'words' => []],
    ]]);
    expect(array_map(fn ($s) => [$s->channel, $s->speaker], $aai->segments))->toBe([[1, 'Speaker 1'], [1, 'Speaker 2'], [1, 'Speaker 1']]);

    // ElevenLabs: speaker_0, speaker_1, each turn its own line.
    $word = fn (string $text, float $start, string $speaker): array => ['text' => $text, 'start' => $start, 'end' => $start + 0.3, 'type' => 'word', 'speaker_id' => $speaker];
    $eleven = app(ElevenLabsDriver::class)->normalize(['language_code' => 'en', 'words' => [
        $word('Hello', 0.0, 'speaker_1'), $word('there.', 0.4, 'speaker_1'), $word('Hi', 0.9, 'speaker_0'), $word('again.', 1.6, 'speaker_1'),
    ]]);
    expect(array_map(fn ($s) => [$s->channel, $s->speaker, $s->text], $eleven->segments))->toBe([
        [1, 'Speaker 1', 'Hello there.'], [1, 'Speaker 2', 'Hi'], [1, 'Speaker 1', 'again.'],
    ]);

    // Soniox on one channel: every speaker on channel 1 (a stereo file sent once keeps its two sides).
    $tokens = [
        ['text' => 'Good', 'start_ms' => 0, 'end_ms' => 200, 'speaker' => '2'],
        ['text' => ' morning', 'start_ms' => 250, 'end_ms' => 500, 'speaker' => '2'],
        ['text' => 'Morning', 'start_ms' => 700, 'end_ms' => 900, 'speaker' => '1'],
        ['text' => 'Shall', 'start_ms' => 1000, 'end_ms' => 1200, 'speaker' => '3'],
    ];
    $soniox = app(SonioxDriver::class)->normalize([['text' => 'x', 'tokens' => $tokens]], 'en', oneChannel: true);
    expect(array_map(fn ($s) => [$s->channel, $s->speaker, $s->text], $soniox->segments))->toBe([
        [1, 'Speaker 1', 'Good morning'], [1, 'Speaker 2', 'Morning'], [1, 'Speaker 3', 'Shall'],
    ]);

    // One speaker heard when none were asked for: as before.
    $alone = app(ElevenLabsDriver::class)->normalize(['words' => [$word('Note', 0.0, 'speaker_0'), $word('to self.', 0.4, 'speaker_0')]]);
    expect($alone->segments[0]->speaker)->toBe('Speaker');
});

it('labels one speaker Speaker 1 on every engine when the speakers were asked for', function () {
    $aai = app(AssemblyAiDriver::class)->normalize(['audio_channels' => 1, 'utterances' => [
        ['speaker' => 'A', 'start' => 0, 'end' => 900, 'text' => 'Only me here.', 'words' => []],
    ]]);
    $word = fn (string $text, float $start): array => ['text' => $text, 'start' => $start, 'end' => $start + 0.3, 'type' => 'word', 'speaker_id' => 'speaker_0'];
    $eleven = app(ElevenLabsDriver::class)->normalize(['words' => [$word('Only', 0.0), $word('me.', 0.4)]], toldApart: true);
    $soniox = app(SonioxDriver::class)->normalize([['text' => 'x', 'tokens' => [
        ['text' => 'Only', 'start_ms' => 0, 'end_ms' => 200, 'speaker' => '2'], ['text' => ' me.', 'start_ms' => 250, 'end_ms' => 500, 'speaker' => '2'],
    ]]], 'en', oneChannel: true);

    expect([$aai->segments[0]->speaker, $eleven->segments[0]->speaker, $soniox->segments[0]->speaker])->toBe(['Speaker 1', 'Speaker 1', 'Speaker 1'])
        ->and([$aai->segments[0]->channel, $eleven->segments[0]->channel, $soniox->segments[0]->channel])->toBe([1, 1, 1]);
});

it('keeps a recording in one room made with the person\'s own Groq key on Groq, on Auto too, and never on the server\'s engines', function () {
    // Free as it was before the launch's values: its transcripts come from the person's own key.
    freeOnOwnKey();
    // The Free plan: transcribed only with the person's own Groq key; Soniox, AssemblyAI and ElevenLabs have the server's.
    Workspace::query()->whereKey($this->device->workspace_id)->update(['plan_id' => Plan::free()->id]);
    $this->device->user->forceFill(['transcription_key' => 'gsk_own_person_key_ABCDEFGH1234567890_3f9a', 'transcription_key_provider' => 'groq',
        'transcription_key_last4' => '3f9a'])->save();
    // No ffmpeg: Groq gets the whole file.
    app()->instance(AudioPrep::class, new class(app(SettingsRepository::class)) extends AudioPrep
    {
        public function available(): bool
        {
            return false;
        }
    });
    Http::fake(['api.groq.com/openai/v1/audio/transcriptions' => Http::response(['task' => 'transcribe', 'language' => 'english', 'text' => 'Hello there.',
        'segments' => [['id' => 0, 'start' => 0.0, 'end' => 2.0, 'text' => 'Hello there.', 'avg_logprob' => -0.2, 'compression_ratio' => 1.2, 'no_speech_prob' => 0.01]],
        'words' => []], 200)]);
    $elsewhere = fn (HttpRequest $r): bool => ! str_contains($r->url(), 'api.groq.com');

    // On Auto, Whisper hears English, whose list (in one room) starts with Soniox: it stays on Groq with the own key.
    $session = $this->makeReadySession($this->device, Fixtures::audio(4000), ['language' => null, 'source_app' => 'other', 'recording_mode' => 'in_person'], ['channels' => 1]);
    $transcript = app(FinalTranscriptCoordinator::class)->start($session);
    dispatch_sync(new TranscribeFinalJob($transcript->id));
    $transcript->refresh();
    expect($transcript->provider)->toBe('groq')->and($transcript->status)->toBe(TranscriptStatus::Completed)
        ->and($transcript->meta['own_key'] ?? false)->toBeTrue()->and($transcript->meta)->not->toHaveKey('rerouted_from');
    Http::assertNotSent($elsewhere);

    // A run marked as the own key's that names another engine still goes to Groq.
    $other = inRoom($this, 'soniox');
    $other->update(['meta' => ['own_key' => true]]);
    dispatch_sync(new TranscribeFinalJob($other->id));
    expect($other->refresh()->provider)->toBe('groq');
    Http::assertNotSent($elsewhere);
});
