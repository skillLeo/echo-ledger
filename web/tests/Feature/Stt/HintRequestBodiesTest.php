<?php

declare(strict_types=1);

use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Jobs\TranscribeFinalJob;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientKeyterm;
use App\Services\ChunkedUploadService;
use App\Services\CredentialVault;
use App\Services\SettingsRepository;
use App\Services\TranscriptStore;
use App\Stt\Audio\AudioPrep;
use App\Stt\SttManager;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Api\Support\Fixtures;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class);

/*
 * What really goes over the wire: the hints in the request of each engine, with numbers in words, days, months and prices
 * among the saved words. The names arrive, the others do not, in any language. All words are invented.
 */

const NUMBER_WORDS = '/five|thousand|percent|twenty|خمس|عشر|[اآ]لاف|بالم|پانچ|ہزار|لاکھ|paanch|haz[a]+r|baje|three|monday|april|نصف|السعر|پرسوں/iu';

beforeEach(function () {
    checkNumbers();
    [$this->device] = $this->enroll(platform: 'windows');
    $this->client = Client::factory()->create(['user_id' => $this->device->user_id]);
    foreach (['Budget five thousand', 'twenty percent', 'الميزانية خمستعش ألف', 'خمسة عشر بالمئة', 'بجٹ پانچ ہزار', 'ڈیڑھ لاکھ', 'kiraya paanch hazaar', 'teen baje', 'Khalid Three',
        'Monday', 'April Johnson', 'نصف السعر', 'پرسوں'] as $term) {
        ClientKeyterm::query()->create(['client_id' => $this->client->id, 'term' => $term]);
    }
    $this->names = ['Budget', 'الميزانية', 'بجٹ', 'kiraya', 'Khalid', 'Johnson'];
});

/** Has the recording written by [$provider], as the queue worker does. */
function sendToEngine(object $test, string $provider, ?string $language = null): CaptureSession
{
    $session = $test->makeReadySession($test->device, Fixtures::audio(4000), ['client_id' => $test->client->id, 'final_provider' => $provider, 'language' => $language]);
    $transcript = $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => $provider, 'status' => TranscriptStatus::Pending, 'language' => $language]);
    (new TranscribeFinalJob($transcript->id))->handle(app(SttManager::class), app(ChunkedUploadService::class), app(TranscriptStore::class));

    return $session;
}

it('gives AssemblyAI the names without the numbers', function () {
    $this->configureAssemblyAi();
    $this->fakeAssemblyAi();

    sendToEngine($this, 'assemblyai');

    $sent = Http::recorded(fn (Request $r): bool => $r->method() === 'POST' && str_ends_with($r->url(), '/v2/transcript'))->sole()[0];
    expect($sent['keyterms_prompt'])->toEqualCanonicalizing($this->names)
        ->and(implode(' ', $sent['keyterms_prompt']))->not->toMatch(NUMBER_WORDS);
});

it('gives Soniox the names without the numbers', function () {
    app(CredentialVault::class)->put('soniox', 'api_key', 'soniox_test_key_1234567890');
    app(CredentialVault::class)->put('soniox', 'webhook_secret', 'whsec_soniox_secret');
    config(['app.url' => 'https://ledger.example.com']);
    Http::fake(fn (Request $r) => str_ends_with($r->url(), '/v1/files') ? Http::response(['id' => 'file-1'], 201) : Http::response(['id' => 'job-1', 'status' => 'queued'], 201));

    sendToEngine($this, 'soniox');

    $sent = Http::recorded(fn (Request $r): bool => $r->method() === 'POST' && str_ends_with($r->url(), '/v1/transcriptions'))->sole()[0];
    expect($sent['context']['terms'])->toEqualCanonicalizing($this->names)
        ->and(json_encode($sent['context'], JSON_UNESCAPED_UNICODE))->not->toMatch(NUMBER_WORDS);
});

it('gives Whisper the names without the numbers', function () {
    app(CredentialVault::class)->put('groq', 'api_key', 'gsk_test_key_1234567890');
    app()->instance(AudioPrep::class, new class(app(SettingsRepository::class)) extends AudioPrep
    {
        public function available(): bool
        {
            return false;
        }
    });
    $prompts = [];
    Http::fake(['api.groq.com/*' => function (Request $r) use (&$prompts) {
        // Read now: afterwards the driver closes the file that is part of it. A second look at a doubtful place goes without a prompt.
        // Byte by byte: the sound beside it is no UTF-8.
        if (preg_match('/name="prompt"\s+(.*?)\s+--/s', $r->body(), $prompt) === 1) {
            $prompts[] = $prompt[1];
        }

        return Http::response(['task' => 'transcribe', 'language' => 'english', 'duration' => 3.0, 'text' => 'Hello there.', 'words' => [],
            'segments' => [['id' => 0, 'start' => 0.0, 'end' => 3.0, 'text' => 'Hello there.', 'avg_logprob' => -0.2, 'compression_ratio' => 1.3, 'no_speech_prob' => 0.01]]]);
    }]);

    sendToEngine($this, 'groq', 'en');

    foreach ($this->names as $name) {
        expect($prompts[0] ?? '')->toContain($name);
    }
    expect(implode("\n", $prompts))->not->toMatch(NUMBER_WORDS);
});
