<?php

declare(strict_types=1);

use Anthropic\Client;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Filament\Infolists\TranscriptPlayerEntry;
use App\Filament\Resources\CaptureSessions\Pages\ViewCaptureSession;
use App\Jobs\MakeTranscriptViewsJob;
use App\Models\CaptureSession;
use App\Models\Transcript;
use App\Models\UsageLedgerEntry;
use App\Services\CredentialVault;
use App\Services\Madad\KeyFacts\Book;
use App\Services\SettingsRepository;
use App\Services\TranscriptEditor;
use App\Services\TranscriptStore;
use App\Services\Views\ClaudeTranscriptConverter;
use App\Services\Views\SoundCheck;
use App\Services\Views\TooLongForOneRequest;
use App\Services\Views\TranscriptConverter;
use App\Services\Views\TranscriptViews;
use App\Services\Views\WordByWordConverter;
use App\Stt\Data\NormalizedTranscript;
use App\Stt\Data\Segment;
use Filament\Facades\Filament;
use GuzzleHttp\Psr7\Response;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Psr\Http\Message\RequestInterface;
use Tests\Feature\Admin\Support\AdminTestHelpers;
use Tests\Feature\Api\Support\Fixtures;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class, AdminTestHelpers::class);

/*
 * Show as (v1.2): Roman Urdu and English reading views of a finished transcript, made once with the Claude API on the
 * queue and kept with the transcript; the transcript itself never changes.
 */

/**
 * A converter that writes each line's Roman Urdu letter by letter (a real transliteration, as the views check wants since
 * v1.5, Phase 1C), "E:" / "U:" before the translations, and records the chunks it was given.
 */
function fakeConverter(int $maxLines = 1000): object
{
    $fake = new class($maxLines) implements TranscriptConverter
    {
        /** @var list<array<int, string>> */
        public array $chunks = [];

        public function __construct(private readonly int $maxLines) {}

        public function convert(array $lines, string $language, array $views): array
        {
            if (count($lines) > $this->maxLines) {
                throw new TooLongForOneRequest('too long');
            }
            $this->chunks[] = $lines;

            return [
                'lines' => array_map(fn (string $t): array => array_intersect_key(['roman' => fakeRoman($t), 'english' => 'E: '.$t, 'urdu' => 'U: '.$t], array_flip($views)), $lines),
                'input_tokens' => 1000, 'output_tokens' => 2000, 'model' => 'claude-opus-5-5',
            ];
        }
    };
    app()->instance(TranscriptConverter::class, $fake);

    return $fake;
}

/** Roman Urdu letter by letter ("آپ کیسے ہیں" → "aap kese hen"). */
function fakeRoman(string $text): string
{
    return implode(' ', array_map(SoundCheck::plainRoman(...), SoundCheck::words($text)));
}

function urduTranscript(object $test, string $language = 'ur'): Transcript
{
    $session = $test->makeReadySession($test->device, Fixtures::audio(4000), ['language' => $language, 'status' => 'completed']);

    return $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'groq', 'status' => TranscriptStatus::Completed, 'language' => $language,
        'text' => "Me: آپ کیسے ہیں\nClient: میں ٹھیک ہوں", 'segments' => [
            ['channel' => 1, 'speaker' => 'Me', 'start_ms' => 0, 'end_ms' => 1000, 'text' => 'آپ کیسے ہیں'],
            ['channel' => 2, 'speaker' => 'Client', 'start_ms' => 1500, 'end_ms' => 3000, 'text' => 'میں ٹھیک ہوں'],
        ]]);
}

beforeEach(function () {
    [$this->device, $this->token] = $this->enroll(platform: 'android');
    $this->asToken($this->token);
});

it('offers Roman Urdu, اردو and English for Urdu, Urdu for English, English and Urdu for Arabic, English for the rest', function () {
    expect(TranscriptViews::available(urduTranscript($this)))->toBe(['roman', 'urdu', 'english'])
        ->and(TranscriptViews::available(urduTranscript($this, 'ar')))->toBe(['english', 'urdu'])
        ->and(TranscriptViews::available(urduTranscript($this, 'fr')))->toBe(['english'])
        ->and(TranscriptViews::available(urduTranscript($this, 'en')))->toBe(['urdu'])
        // Auto with Urdu letters is an Urdu call.
        ->and(TranscriptViews::available(urduTranscript($this, '')))->toBe(['roman', 'urdu', 'english']);
});

it('needs the AI key (said in plain words, never who runs the server), then makes the views on the queue once, opening Urdu in Roman Urdu', function () {
    Queue::fake();
    $transcript = urduTranscript($this);

    $this->postJson("/api/transcripts/{$transcript->id}/views")->assertStatus(409)->assertJsonPath('code', 'views_unavailable')
        ->assertJsonPath('message', 'Roman Urdu and English views are not set up yet. Try again later.');
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');

    $this->postJson("/api/transcripts/{$transcript->id}/views")->assertStatus(202)->assertJsonPath('status', 'making');
    $this->postJson("/api/transcripts/{$transcript->id}/views")->assertStatus(202);
    Queue::assertPushed(MakeTranscriptViewsJob::class, 1);
    $this->getJson("/api/transcripts/{$transcript->id}")->assertOk()->assertJsonPath('views', ['available' => ['roman', 'urdu', 'english'], 'status' => 'making', 'default' => 'roman', 'progress' => []]);
});

it('makes the views on a queue of their own that gives a job back only after it can have finished (since launch, 2.3)', function () {
    // A job may run 30 minutes; the default connection gives one back after 960 s, where a second worker would take it over.
    $job = new MakeTranscriptViewsJob('x');
    expect($job->tries)->toBe(1)->and($job->timeout)->toBe(1800)
        ->and($job->connection)->toBe('transcript-views')->and($job->queue)->toBe('transcript-views')
        ->and(config('queue.connections.transcript-views.retry_after'))->toBe(1860)
        ->and(config('queue.connections.transcript-views.queue'))->toBe('transcript-views');

    Queue::fake();
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    $transcript = urduTranscript($this);
    $this->postJson("/api/transcripts/{$transcript->id}/views")->assertStatus(202);
    Queue::connection('transcript-views')->assertPushedOn('transcript-views', MakeTranscriptViewsJob::class);
    // One worker for it, with the job's own limit.
    $events = collect(app(Schedule::class)->events())->map(fn ($e): string => (string) $e->command);
    expect($events->filter(fn (string $c): bool => str_contains($c, 'queue:work transcript-views --queue=transcript-views')
        && str_contains($c, '--timeout=1800') && str_contains($c, '--tries=1')))->toHaveCount(1);
});

it('checks every line: markers kept, a transliteration within 25 % of the words, no Hindi letters', function () {
    $source = 'kal [?meeting] hai, [unclear] theek hai na';
    $views = ['roman', 'urdu', 'english'];
    expect(TranscriptViews::failures($source, ['roman' => 'kal [?meeting] hai, [unclear] theek hai na', 'urdu' => 'کل [?meeting] ہے، [unclear] ٹھیک ہے نا', 'english' => 'The [?meeting] is tomorrow, [unclear] right?'], $views, 'ur'))->toBe([])
        // A marker dropped, a line summarised, Hindi letters, a missing view.
        ->and(TranscriptViews::failures($source, ['roman' => 'kal meeting hai, [unclear] theek hai na', 'urdu' => 'کل [?meeting] ہے، [unclear] ٹھیک ہے نا', 'english' => ''], $views, 'ur'))->toBe(['roman', 'english'])
        ->and(TranscriptViews::failures($source, ['roman' => '[?meeting] [unclear]'], ['roman'], 'ur'))->toBe(['roman'])
        ->and(TranscriptViews::failures($source, ['roman' => 'कल [?meeting] है [unclear] ठीक है ना'], ['roman'], 'ur'))->toBe(['roman'])
        // A translation may change its length; a translation into Urdu of an English call too.
        ->and(TranscriptViews::failures('I will send it', ['urdu' => 'میں اسے کل صبح ای میل پر بھیج دوں گا'], ['urdu'], 'en'))->toBe([]);
});

it('asks once more for the lines that fail, and mends a line whose second answer fails too with the original words in plain letters', function () {
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    $fake = new class implements TranscriptConverter
    {
        public int $calls = 0;

        public function convert(array $lines, string $language, array $views): array
        {
            $this->calls++;
            $out = [];
            foreach ($lines as $i => $text) {
                // Line 0 is right the first time; line 1 is summarised once, then right; line 2 is always summarised.
                $roman = match (true) {
                    $i === 0 => 'aap kaise hain',
                    $i === 1 && $this->calls === 1 => 'theek',
                    $i === 1 => 'main bilkul theek hoon',
                    default => 'ok',
                };
                $out[$i] = ['roman' => $roman, 'urdu' => $text, 'english' => 'E: '.$text];
            }

            return ['lines' => $out, 'input_tokens' => 10, 'output_tokens' => 10, 'model' => 'claude-sonnet-5-5'];
        }
    };
    app()->instance(TranscriptConverter::class, $fake);
    $session = $this->makeReadySession($this->device, Fixtures::audio(4000), ['language' => 'ur', 'status' => 'completed']);
    $transcript = $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'groq', 'status' => TranscriptStatus::Completed, 'language' => 'ur', 'text' => 'x', 'segments' => [
        ['channel' => 1, 'speaker' => 'Me', 'start_ms' => 0, 'end_ms' => 900, 'text' => 'آپ کیسے ہیں'],
        ['channel' => 1, 'speaker' => 'Me', 'start_ms' => 1000, 'end_ms' => 1900, 'text' => 'میں بالکل ٹھیک ہوں'],
        ['channel' => 2, 'speaker' => 'Client', 'start_ms' => 2000, 'end_ms' => 2900, 'text' => 'کل صبح دس بجے آفس میں ملتے ہیں'],
    ]]);

    app(TranscriptViews::class)->make($transcript);

    $state = app(TranscriptViews::class)->state($transcript->fresh());
    expect($fake->calls)->toBe(2)
        // Since v1.5 (Phase 1C) no word of "ok" sounds like the line, so each word is the original's in plain letters.
        ->and($state['roman'])->toBe(['aap kaise hain', 'main bilkul theek hoon', 'kal sabh das baje aafs men malte hen'])
        ->and($state['kept'])->toEqual((object) []);
    expect($transcript->fresh()->meta['views']['mended'])->toBe(['roman' => [2]]);
});

it('lets Roman Urdu split a word in two but never drop or add one (since v1.5, word by word since Phase 1C)', function () {
    $source = implode(' ', array_fill(0, 40, 'لفظ'));
    $roman = fn (int $n): string => implode(' ', array_fill(0, $n, 'lafz'));
    expect(TranscriptViews::failures($source, ['roman' => $roman(40)], ['roman'], 'ur'))->toBe([])
        ->and(TranscriptViews::failures('یہ آپ کیلئے ہے', ['roman' => 'yeh aap ke liye hai'], ['roman'], 'ur'))->toBe([])
        ->and(TranscriptViews::failures($source, ['roman' => $roman(41)], ['roman'], 'ur'))->toBe(['roman'])
        ->and(TranscriptViews::failures($source, ['roman' => $roman(39)], ['roman'], 'ur'))->toBe(['roman'])
        ->and(TranscriptViews::failures($source, ['roman' => $roman(36)], ['roman'], 'ur'))->toBe(['roman'])
        ->and(TranscriptViews::wordList('کل [unclear: دو لفظ] ٹھیک [?ہے]،'))->toBe(['کل', '[unclear: دو لفظ]', 'ٹھیک', '[?ہے]،']);
});

it('redoes Roman Urdu word by word when a line lost words twice, and mends it when the words still do not match', function () {
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    $fake = new class implements TranscriptConverter, WordByWordConverter
    {
        public int $calls = 0;

        /** @var array<int, list<string>> */
        public array $byWord = [];

        public function convert(array $lines, string $language, array $views): array
        {
            $this->calls++;
            $out = [];
            foreach ($lines as $i => $text) {
                // Line 0 is right; lines 1 and 2 lose half their words every time.
                $out[$i] = ['roman' => $i === 0 ? 'aap kaise hain' : 'theek', 'urdu' => $text, 'english' => 'E: '.$text];
            }

            return ['lines' => $out, 'input_tokens' => 10, 'output_tokens' => 10, 'model' => 'claude-sonnet-5-5'];
        }

        public function romanWords(array $lines, string $language): array
        {
            $this->byWord = $lines;

            // Line 1: one entry per word; line 2: one entry short.
            return ['lines' => [1 => ['main', 'bilkul', 'theek', 'hoon'], 2 => ['kal', 'subah']], 'input_tokens' => 5, 'output_tokens' => 5, 'model' => 'claude-sonnet-5-5'];
        }
    };
    app()->instance(TranscriptConverter::class, $fake);
    $session = $this->makeReadySession($this->device, Fixtures::audio(4000), ['language' => 'ur', 'status' => 'completed']);
    $transcript = $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'groq', 'status' => TranscriptStatus::Completed, 'language' => 'ur', 'text' => 'x', 'segments' => [
        ['channel' => 1, 'speaker' => 'Me', 'start_ms' => 0, 'end_ms' => 900, 'text' => 'آپ کیسے ہیں'],
        ['channel' => 1, 'speaker' => 'Me', 'start_ms' => 1000, 'end_ms' => 1900, 'text' => 'میں بالکل ٹھیک ہوں'],
        ['channel' => 2, 'speaker' => 'Client', 'start_ms' => 2000, 'end_ms' => 2900, 'text' => 'کل صبح دس بجے ملتے ہیں'],
    ]]);

    app(TranscriptViews::class)->make($transcript);

    $state = app(TranscriptViews::class)->state($transcript->fresh());
    expect($fake->byWord)->toBe([1 => ['میں', 'بالکل', 'ٹھیک', 'ہوں'], 2 => ['کل', 'صبح', 'دس', 'بجے', 'ملتے', 'ہیں']])
        // The words that sound right stay ("theek" was not one of them), the others are the original's in plain letters.
        ->and($state['roman'])->toBe(['aap kaise hain', 'main bilkul theek hoon', 'kal sabh das baje malte hen'])
        ->and($state['kept'])->toEqual((object) []);
});

it('makes Roman Urdu as soon as an Urdu transcript is finished, and makes the views searchable in Roman Urdu', function () {
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    $fake = new class implements TranscriptConverter
    {
        public function convert(array $lines, string $language, array $views): array
        {
            return ['lines' => array_map(fn (string $t): array => ['roman' => 'kal meeting kab hai', 'urdu' => $t, 'english' => 'When is the meeting tomorrow'], $lines),
                'input_tokens' => 10, 'output_tokens' => 10, 'model' => 'claude-sonnet-5-5'];
        }
    };
    app()->instance(TranscriptConverter::class, $fake);
    $session = $this->makeReadySession($this->device, Fixtures::audio(4000), ['language' => 'ur', 'status' => 'processing']);
    $transcript = $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'groq', 'status' => TranscriptStatus::Processing, 'language' => 'ur']);

    app(TranscriptStore::class)->complete($transcript, new NormalizedTranscript('کل میٹنگ کب ہے', [
        new Segment(1, 'Me', 0, 1000, 'کل میٹنگ کب ہے'),
    ], 'ur'));

    $fresh = $transcript->fresh();
    expect(app(TranscriptViews::class)->state($fresh)['status'])->toBe('ready')
        ->and($fresh->search_text)->toContain('kal meeting kab hai')->toContain('when is the meeting');
    $this->getJson('/api/search?q='.urlencode('meeting kab hai'))->assertOk()->assertJsonPath('data.0.session.id', $session->id);
});

it('stores both views aligned with the lines, bills the tokens and serves them until the transcript is edited', function () {
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    fakeConverter();
    $transcript = urduTranscript($this);

    dispatch_sync(new MakeTranscriptViewsJob($transcript->id));

    $state = $this->getJson("/api/transcripts/{$transcript->id}/views")->assertOk()->json();
    expect($state['status'])->toBe('ready')
        ->and($state['roman'])->toBe(['aap kese hen', 'men thek hon'])
        ->and($state['english'])->toBe(['E: آپ کیسے ہیں', 'E: میں ٹھیک ہوں'])
        ->and($state['model'])->toBe('claude-opus-5-5')
        ->and($transcript->fresh()->segments[0]['text'])->toBe('آپ کیسے ہیں');
    $usage = UsageLedgerEntry::query()->where('provider', 'claude')->sole();
    expect($usage->cost_usd)->toEqualWithDelta((1000 * 4 + 2000 * 20) / 1_000_000, 1e-9)->and($usage->use_case)->toBe('show_as')
        // Since v1.5 the tokens are kept too: the server's usage page reads them.
        ->and($usage->input_tokens)->toBe(1000)->and($usage->output_tokens)->toBe(2000);
    $this->postJson("/api/transcripts/{$transcript->id}/views")->assertOk()->assertJsonPath('status', 'ready');

    // An edit makes the views stale; Urdu opens in Roman Urdu, so they are made again from the edited lines.
    app(TranscriptEditor::class)->edit($transcript->fresh(), [1 => 'میں بالکل ٹھیک ہوں']);
    $this->getJson("/api/transcripts/{$transcript->id}/views")->assertOk()->assertJsonPath('status', 'ready')
        ->assertJsonPath('roman', ['aap kese hen', 'men balkl thek hon']);

    // With the original as the default, an edit only makes them stale (made again on the next request).
    app(SettingsRepository::class)->set('views.default_ur', 'original');
    app(TranscriptEditor::class)->edit($transcript->fresh(), [0 => 'آپ کیسے ہو']);
    $this->getJson("/api/transcripts/{$transcript->id}/views")->assertOk()->assertJsonPath('status', 'none')->assertJsonPath('roman', null);
});

it('sends long transcripts in chunks and splits a chunk whose answer does not fit', function () {
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    $fake = fakeConverter(maxLines: 3);
    $session = $this->makeReadySession($this->device, Fixtures::audio(4000), ['language' => 'ur']);
    $segments = array_map(fn (int $i): array => ['channel' => 1, 'speaker' => 'Me', 'start_ms' => $i * 1000, 'end_ms' => $i * 1000 + 900, 'text' => "لائن {$i}"], range(0, 7));
    $transcript = $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'groq', 'status' => TranscriptStatus::Completed, 'language' => 'ur', 'text' => 'x', 'segments' => $segments]);

    app(TranscriptViews::class)->make($transcript);

    expect(array_map('count', $fake->chunks))->toBe([2, 2, 2, 2])
        ->and(app(TranscriptViews::class)->state($transcript->fresh())['english'][7])->toBe('E: لائن 7')
        ->and(TranscriptViews::chunks(array_fill(0, 3, str_repeat('ا', 2500))))->toHaveCount(2);
});

it('keeps the reason when the views could not be made', function () {
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    app()->instance(TranscriptConverter::class, new class implements TranscriptConverter
    {
        public function convert(array $lines, string $language, array $views): array
        {
            throw new RuntimeException('The AI declined to write the views of this transcript.');
        }
    });
    $transcript = urduTranscript($this);

    app(TranscriptViews::class)->make($transcript);

    $this->getJson("/api/transcripts/{$transcript->id}/views")->assertOk()
        ->assertJsonPath('status', 'failed')->assertJsonPath('error', 'The AI declined to write the views of this transcript.');
});

it('exports a view instead of the original words and shows the views in the console player', function () {
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    fakeConverter();
    $transcript = urduTranscript($this);
    app(TranscriptViews::class)->make($transcript);

    $roman = $this->get("/api/transcripts/{$transcript->id}/export?format=txt&view=roman")->assertOk()->getContent();
    $original = $this->get("/api/transcripts/{$transcript->id}/export?format=txt")->assertOk()->getContent();
    expect($roman)->toContain('aap kese hen')->and($original)->not->toContain('aap kese hen')->and($original)->toContain('آپ کیسے ہیں');
    $this->getJson("/api/transcripts/{$transcript->id}/export?format=txt&view=klingon")->assertStatus(422);

    $player = TranscriptPlayerEntry::payload(CaptureSession::query()->findOrFail($transcript->capture_session_id));
    expect($player['views']['status'])->toBe('ready')->and($player['views']['english'][1])->toBe('E: میں ٹھیک ہوں');
});

it('asks Claude for structured JSON with the model from Settings and the refusal fallback, and reads the answer', function () {
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    $sent = [];
    $converter = new class(app(CredentialVault::class), app(SettingsRepository::class), $sent) extends ClaudeTranscriptConverter
    {
        /** @param  list<RequestInterface>  $sent */
        public function __construct(CredentialVault $vault, SettingsRepository $settings, public array &$sent)
        {
            parent::__construct($vault, $settings);
        }

        protected function client(string $key): Client
        {
            $answer = ['lines' => [['index' => 0, 'roman' => 'aap kaise hain', 'english' => 'How are you?', 'urdu' => ''], ['index' => 1, 'roman' => 'main theek hoon', 'english' => 'I am fine.', 'urdu' => '']]];

            return new Client(apiKey: $key, requestOptions: ['maxRetries' => 0, 'middleware' => [function (RequestInterface $request) use (&$answer): Response {
                $this->sent[] = $request;

                return new Response(200, ['Content-Type' => 'application/json'], (string) json_encode([
                    'id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5', 'stop_reason' => 'end_turn', 'stop_sequence' => null,
                    'content' => [['type' => 'text', 'text' => json_encode($answer, JSON_UNESCAPED_UNICODE)]],
                    'usage' => ['input_tokens' => 120, 'output_tokens' => 40, 'cache_read_input_tokens' => 0, 'cache_creation_input_tokens' => 0],
                ], JSON_UNESCAPED_UNICODE));
            }]]);
        }
    };

    $answer = $converter->convert([0 => 'آپ کیسے ہیں', 1 => 'میں ٹھیک ہوں'], 'ur', ['roman', 'english']);

    expect($answer['lines'])->toBe([0 => ['roman' => 'aap kaise hain', 'english' => 'How are you?'], 1 => ['roman' => 'main theek hoon', 'english' => 'I am fine.']])
        ->and($answer['input_tokens'])->toBe(120)->and($answer['output_tokens'])->toBe(40);
    expect($sent)->toHaveCount(1);
    $body = json_decode((string) $sent[0]->getBody(), true);
    expect($body['model'])->toBe('claude-sonnet-5-5')
        ->and($body['output_config']['format']['type'])->toBe('json_schema')
        ->and($body['output_config']['effort'])->toBe('medium')
        ->and($body['fallbacks'])->toBe('default')
        ->and($body['system'][0]['cache_control'])->toBe(['type' => 'ephemeral'])
        ->and(json_decode($body['messages'][0]['content'], true)['views_wanted'])->toBe(['roman', 'english'])
        ->and(json_decode($body['messages'][0]['content'], true)['language_code'])->toBe('ur')
        ->and($body)->not->toHaveKey('temperature')
        ->and(json_decode($body['messages'][0]['content'], true)['lines'][1])->toBe(['index' => 1, 'text' => 'میں ٹھیک ہوں'])
        ->and($sent[0]->getHeaderLine('anthropic-beta'))->toContain('server-side-fallback-2026-07-01');
});

it('offers Show as on the recording page and says when the key is missing', function () {
    Queue::fake();
    Filament::setCurrentPanel('app');
    $admin = $this->signInAsAdmin();
    $session = $this->sessionWithTranscript($admin, [['channel' => 1, 'speaker' => 'Me', 'start_ms' => 0, 'end_ms' => 1000, 'text' => 'آپ کیسے ہیں']],
        ['status' => 'completed', 'language' => 'ur'], transcript: ['language' => 'ur']);

    $this->panelComponent(ViewCaptureSession::class, ['record' => $session->id])
        ->callAction('show_as')->assertNotified(TranscriptViews::missingKeyMessage());
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    $this->panelComponent(ViewCaptureSession::class, ['record' => $session->id])
        ->callAction('show_as')->assertNotified('Making the Show as views (Roman Urdu, English or Urdu). Reload the page in a minute or two.');
    Queue::assertPushed(MakeTranscriptViewsJob::class, 1);
});

it('opens a share link in the chosen view once it is made, and in the original words otherwise', function () {
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    fakeConverter();
    $transcript = urduTranscript($this);
    $session = CaptureSession::query()->findOrFail($transcript->capture_session_id);

    $created = $this->postJson("/api/sessions/{$session->id}/shares", ['expires_in' => 3600, 'view' => 'english'])->assertCreated();
    expect($created->json('view'))->toBe('english');
    $this->get($created->json('url'))->assertOk()->assertSee('میں ٹھیک ہوں')->assertDontSee('English view, written by AI');
    // The page loads the Nastaliq font from this server for the Urdu lines.
    $plain = $this->postJson("/api/sessions/{$session->id}/shares", ['expires_in' => 3600])->assertCreated();
    $this->get($plain->json('url'))->assertOk()->assertSee('lang="ur"', false)->assertSee('fonts/noto-nastaliq-urdu-arabic.woff2', false);

    app(TranscriptViews::class)->make($transcript);
    // Who wrote the view is said in plain words: never the model or its maker (D-129).
    $this->get($created->json('url'))->assertOk()->assertSee('E: میں ٹھیک ہوں')->assertSee('English view, written by AI from the transcript.')
        ->assertDontSee('Claude')->assertDontSee('claude-');
    $this->postJson("/api/sessions/{$session->id}/shares", ['expires_in' => 3600, 'view' => 'french'])->assertStatus(422);
});

it('asks once more for a translation that changes a number, and keeps it marked to check when it still does (Gulf plan GT-02)', function () {
    checkNumbers();
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    $fake = new class implements TranscriptConverter
    {
        public int $calls = 0;

        public function convert(array $lines, string $language, array $views): array
        {
            $this->calls++;
            $out = [];
            foreach ($lines as $i => $text) {
                // Line 0 is right; line 1 says 50,000 for 15,000 once, then right; line 2 says 50,000 both times.
                $english = match (true) {
                    str_contains($text, 'کیسے') => 'How are you',
                    str_contains($text, 'بجٹ') && $this->calls > 1 => 'The budget is 15,000 rupees',
                    default => 'The price is 50,000 rupees',
                };
                $out[$i] = ['roman' => fakeRoman($text), 'urdu' => $text, 'english' => $english];
            }

            return ['lines' => $out, 'input_tokens' => 10, 'output_tokens' => 10, 'model' => 'claude-sonnet-5-5'];
        }
    };
    app()->instance(TranscriptConverter::class, $fake);
    $session = $this->makeReadySession($this->device, Fixtures::audio(4000), ['language' => 'ur', 'status' => 'completed']);
    $transcript = $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'groq', 'status' => TranscriptStatus::Completed, 'language' => 'ur', 'text' => 'x', 'segments' => [
        ['channel' => 2, 'speaker' => 'Client', 'start_ms' => 0, 'end_ms' => 900, 'text' => 'قیمت پندرہ ہزار روپے ہے'],
        ['channel' => 1, 'speaker' => 'Me', 'start_ms' => 1000, 'end_ms' => 1900, 'text' => 'آپ کیسے ہیں'],
        ['channel' => 2, 'speaker' => 'Client', 'start_ms' => 2000, 'end_ms' => 2900, 'text' => 'بجٹ پندرہ ہزار روپے ہے'],
    ]]);

    app(TranscriptViews::class)->make($transcript);

    $response = $this->getJson("/api/transcripts/{$transcript->id}/views")->assertOk();
    $state = $response->json();
    // The translation stays (its reader may not read Urdu), with the heard words beside it; nothing falls back.
    expect($fake->calls)->toBe(2)
        ->and($state['english'])->toBe(['The price is 50,000 rupees', 'How are you', 'The budget is 15,000 rupees'])
        ->and($state['kept'])->toBe([])
        ->and($state['check'])->toBe(['english' => [0 => [['kind' => 'amount', 'heard' => 'پندرہ ہزار روپے', 'shown' => '50,000 rupees', 'at' => [13, 26]]]]])
        // A map of line indexes, also for line 0 alone.
        ->and($response->getContent())->toContain('"check":{"english":{"0":[{"kind":"amount"');
    expect($transcript->fresh()->meta['views']['kept'])->toBe([]);
});

it('keeps the first answers, marked to check, when the second request fails, and sends no third one after two failures', function () {
    checkNumbers();
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    $fake = new class implements TranscriptConverter
    {
        /** @var list<int> the lines of each request */
        public array $asked = [];

        public function convert(array $lines, string $language, array $views): array
        {
            $this->asked[] = count($lines);
            if (count($lines) === 1) {
                throw new RuntimeException('did not answer in time');
            }

            // The first line of every part says 50,000 for 15,000.
            return ['lines' => array_map(fn (string $text): array => ['roman' => fakeRoman($text), 'urdu' => $text,
                'english' => str_contains($text, 'قیمت') ? 'The price is 50,000 rupees' : 'How are you'], $lines),
                'input_tokens' => 10, 'output_tokens' => 10, 'model' => 'claude-sonnet-5-5'];
        }
    };
    app()->instance(TranscriptConverter::class, $fake);
    $session = $this->makeReadySession($this->device, Fixtures::audio(4000), ['language' => 'ur', 'status' => 'completed']);
    // Three parts of two lines: each second line fills its part.
    $long = trim(str_repeat('آپ کیسے ہیں ', intdiv(TranscriptViews::CHUNK_CHARS, 12) - 3));
    $segments = [];
    foreach (range(0, 5) as $n) {
        $segments[] = ['channel' => 2, 'speaker' => 'Client', 'start_ms' => $n * 1000, 'end_ms' => $n * 1000 + 900, 'text' => $n % 2 === 0 ? 'قیمت پندرہ ہزار روپے ہے' : $long];
    }
    $transcript = $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'groq', 'status' => TranscriptStatus::Completed, 'language' => 'ur', 'text' => 'x', 'segments' => $segments]);

    app(TranscriptViews::class)->make($transcript);

    $state = $this->getJson("/api/transcripts/{$transcript->id}/views")->assertOk()->json();
    expect($fake->asked)->toBe([2, 1, 2, 1, 2])
        ->and($state['status'])->toBe('ready')
        ->and($state['error'])->toBeNull()
        ->and($state['english'][4])->toBe('The price is 50,000 rupees')
        ->and($state['english'][5])->toBe('How are you')
        ->and(array_keys($state['check']))->toBe(['english'])
        ->and(array_keys($state['check']['english']))->toBe([0, 2, 4])
        ->and($state['check']['english'][4][0]['heard'])->toBe('پندرہ ہزار روپے');
});

it('sends no word-by-word request after a second request that failed', function () {
    checkNumbers();
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    $fake = new class implements TranscriptConverter, WordByWordConverter
    {
        public int $requests = 0;

        public int $byWord = 0;

        public function convert(array $lines, string $language, array $views): array
        {
            if (++$this->requests === 2) {
                throw new RuntimeException('did not answer in time');
            }

            // Every word of Roman Urdu is off, so the line would be asked word by word.
            return ['lines' => array_map(fn (string $text): array => ['roman' => 'bilkul aur hi kuch likha', 'urdu' => $text, 'english' => 'The price is 15,000 rupees'], $lines),
                'input_tokens' => 10, 'output_tokens' => 10, 'model' => 'claude-sonnet-5-5'];
        }

        public function romanWords(array $lines, string $language): array
        {
            $this->byWord++;
            throw new RuntimeException('did not answer in time');
        }
    };
    app()->instance(TranscriptConverter::class, $fake);
    $session = $this->makeReadySession($this->device, Fixtures::audio(4000), ['language' => 'ur', 'status' => 'completed']);
    $transcript = $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'groq', 'status' => TranscriptStatus::Completed, 'language' => 'ur', 'text' => 'x',
        'segments' => [['channel' => 2, 'speaker' => 'Client', 'start_ms' => 0, 'end_ms' => 900, 'text' => 'قیمت پندرہ ہزار روپے ہے']]]);

    app(TranscriptViews::class)->make($transcript);

    expect($fake->requests)->toBe(2)
        ->and($fake->byWord)->toBe(0)
        ->and($this->getJson("/api/transcripts/{$transcript->id}/views")->assertOk()->json('status'))->toBe('ready');
});

it('marks a wrong number in Roman Urdu, the view an Urdu call opens in', function () {
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    app()->instance(TranscriptConverter::class, new class implements TranscriptConverter
    {
        public function convert(array $lines, string $language, array $views): array
        {
            return ['lines' => array_map(fn (string $text): array => ['roman' => 'qeemat 50,000 rupay hai', 'urdu' => $text, 'english' => 'The price is 15,000 rupees'], $lines),
                'input_tokens' => 10, 'output_tokens' => 10, 'model' => 'claude-sonnet-5-5'];
        }
    });
    $transcript = urduTranscript($this);
    $transcript->forceFill(['segments' => [['channel' => 1, 'speaker' => 'Me', 'start_ms' => 0, 'end_ms' => 1000, 'text' => 'قیمت پندرہ ہزار روپے ہے']]])->save();

    app(TranscriptViews::class)->make($transcript);

    $state = $this->getJson("/api/transcripts/{$transcript->id}/views")->assertOk()->json();
    expect($state['default'])->toBe('roman')
        ->and($state['roman'])->toBe(['qeemat 50,000 rupay hai'])
        ->and($state['check'])->toBe(['roman' => [[['kind' => 'amount', 'heard' => 'پندرہ ہزار روپے', 'shown' => '50,000 rupay', 'at' => [7, 19]]]]]);
});

it('makes the views without the check when the key facts reader fails, and tells nobody why', function () {
    checkNumbers();
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    fakeConverter();
    $transcript = urduTranscript($this);
    Log::spy();
    // Its tables are gone.
    $tables = new ReflectionProperty(Book::class, 'data');
    $books = new ReflectionProperty(Book::class, 'books');
    [$before, $booksBefore] = [$tables->getValue(), $books->getValue()];
    $tables->setValue(null, []);
    $books->setValue(null, []);
    try {
        app(TranscriptViews::class)->make($transcript);
    } finally {
        $tables->setValue(null, $before);
        $books->setValue(null, $booksBefore);
    }

    $state = app(TranscriptViews::class)->state($transcript->fresh());
    expect($state['status'])->toBe('ready')
        ->and($state['error'])->toBeNull()
        ->and($state['english'])->toBe(['E: آپ کیسے ہیں', 'E: میں ٹھیک ہوں'])
        ->and($state['check'])->toEqual((object) []);
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => $message === 'Key facts of a view were not checked'
        && array_keys($context) === ['error', 'at'])->atLeast()->once();
});

it('has nothing to check when every translation keeps its numbers, and for views made before the check', function () {
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    fakeConverter();
    $transcript = urduTranscript($this);

    app(TranscriptViews::class)->make($transcript);
    expect(app(TranscriptViews::class)->state($transcript->fresh())['check'])->toEqual((object) []);

    $meta = $transcript->fresh()->meta;
    unset($meta['views']['check']);
    $transcript->forceFill(['meta' => $meta])->save();
    expect(app(TranscriptViews::class)->state($transcript->fresh())['check'])->toEqual((object) []);
});

it('translates an English call into Urdu and opens it in the default view from Settings', function () {
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    $fake = fakeConverter();
    $session = $this->makeReadySession($this->device, Fixtures::audio(4000), ['language' => 'en', 'status' => 'completed']);
    $transcript = $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'assemblyai', 'status' => TranscriptStatus::Completed, 'language' => 'en',
        'text' => 'Me: I will send the invoice', 'segments' => [['channel' => 1, 'speaker' => 'Me', 'start_ms' => 0, 'end_ms' => 1000, 'text' => 'I will send the invoice']]]);

    app(TranscriptViews::class)->make($transcript);

    $state = $this->getJson("/api/transcripts/{$transcript->id}/views")->assertOk()->json();
    expect($state['urdu'])->toBe(['U: I will send the invoice'])->and($state['roman'])->toBeNull()
        ->and($state['english'])->toBeNull()->and($state['default'])->toBe('original');
    $this->getJson("/api/transcripts/{$transcript->id}")->assertJsonPath('views.default', 'original');

    app(SettingsRepository::class)->set('views.default_en', 'urdu');
    $this->getJson("/api/transcripts/{$transcript->id}")->assertJsonPath('views', ['available' => ['urdu'], 'status' => 'ready', 'default' => 'urdu', 'progress' => []]);
    $this->get("/api/transcripts/{$transcript->id}/export?format=txt&view=urdu")->assertOk()->assertSee('U: I will send the invoice');
    app(SettingsRepository::class)->set('views.default_en', 'english'); // not a view of this transcript
    $this->getJson("/api/transcripts/{$transcript->id}")->assertJsonPath('views.default', 'original');
});

it('says how many lines of each view are done while they are made, and {} otherwise (since v1.5, Phase 1C)', function () {
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    $session = $this->makeReadySession($this->device, Fixtures::audio(4000), ['language' => 'ur', 'status' => 'completed']);
    $long = trim(str_repeat('آپ کیسے ہیں ', 300));
    $transcript = $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'groq', 'status' => TranscriptStatus::Completed, 'language' => 'ur',
        'text' => $long, 'segments' => array_map(fn (int $i): array => ['channel' => 1, 'speaker' => 'Me', 'start_ms' => $i * 1000, 'end_ms' => $i * 1000 + 900, 'text' => $long], range(0, 2))]);
    $seen = [];
    app()->instance(TranscriptConverter::class, new class($transcript->id, $seen) implements TranscriptConverter
    {
        public function __construct(private readonly string $id, private array &$seen) {}

        public function convert(array $lines, string $language, array $views): array
        {
            $this->seen[] = test()->getJson("/api/transcripts/{$this->id}")->json('views.progress');

            return ['lines' => array_map(fn (string $t): array => ['roman' => $t, 'urdu' => $t, 'english' => 'How are you'], $lines), 'input_tokens' => 1, 'output_tokens' => 1, 'model' => 'claude-opus-5-5'];
        }
    });
    $this->postJson("/api/transcripts/{$transcript->id}/views")->assertOk();

    // Three long lines, one request each: 0, 1 and 2 of 3 lines done when each request starts.
    expect($seen)->toBe(array_map(fn (int $done): array => ['roman' => ['done' => $done, 'total' => 3], 'urdu' => ['done' => $done, 'total' => 3], 'english' => ['done' => $done, 'total' => 3]], [0, 1, 2]));
    $this->getJson("/api/transcripts/{$transcript->id}")->assertJsonPath('views.status', 'ready')->assertJsonPath('views.progress', []);
    expect($this->getJson("/api/transcripts/{$transcript->id}/views")->getContent())->toContain('"progress":{}');
});

describe('views only transliterate (since v1.5, Phase 1C)', function () {
    it('never turns "تعل رہا ہوں" into "dekh raha hoon": asked again, then the word kept in plain letters, and the guess a suggested fix', function () {
        app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
        $fake = new class implements TranscriptConverter
        {
            public int $calls = 0;

            public function convert(array $lines, string $language, array $views): array
            {
                $this->calls++;
                $out = [];
                $misheard = [];
                foreach ($lines as $i => $text) {
                    $out[$i] = $i === 0
                        // The model "corrects" what it believes was misheard, both times, and says so.
                        ? ['roman' => 'main dekh raha hoon', 'urdu' => 'میں دیکھ رہا ہوں', 'english' => 'I am looking']
                        : ['roman' => 'mujhe 16 GB wala chahiye', 'urdu' => 'مجھے 16 GB والا چاہیے', 'english' => 'I want the 16 GB one'];
                    if ($i === 0) {
                        $misheard[$i] = [['from' => 'تعل', 'to' => 'دیکھ'], ['from' => 'not in the line', 'to' => 'x']];
                    }
                }

                return ['lines' => $out, 'misheard' => $misheard, 'input_tokens' => 10, 'output_tokens' => 10, 'model' => 'claude-sonnet-5-5'];
            }
        };
        app()->instance(TranscriptConverter::class, $fake);
        $session = $this->makeReadySession($this->device, Fixtures::audio(4000), ['language' => 'ur', 'status' => 'completed']);
        $transcript = $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'groq', 'status' => TranscriptStatus::Completed, 'language' => 'ur', 'text' => 'x', 'segments' => [
            ['channel' => 1, 'speaker' => 'Me', 'start_ms' => 0, 'end_ms' => 900, 'text' => 'میں تعل رہا ہوں'],
            ['channel' => 1, 'speaker' => 'Me', 'start_ms' => 1000, 'end_ms' => 1900, 'text' => 'مجھے سولہ جی بی والا چاہیے'],
        ]]);

        app(TranscriptViews::class)->make($transcript);

        $state = app(TranscriptViews::class)->state($transcript->fresh());
        // Asked twice; the word that changed is the original's in plain letters, the rest stays; numbers in digits pass.
        expect($fake->calls)->toBe(2)
            ->and($state['roman'])->toBe(['main tal raha hoon', 'mujhe 16 GB wala chahiye'])
            ->and($state['urdu'])->toBe(['میں تعل رہا ہوں', 'مجھے 16 GB والا چاہیے'])
            ->and($state['english'][0])->toBe('I am looking');

        $suggestions = $this->getJson("/api/transcripts/{$transcript->id}")->assertOk()->json('suggestions');
        expect($suggestions)->toBe([['id' => 0, 'index' => 0, 'from' => 'تعل', 'to' => 'دیکھ', 'reason' => 'view_check', 'status' => 'open']]);
        // Accepted like any suggested fix: the transcript's word changes, as an edit.
        $this->postJson("/api/transcripts/{$transcript->id}/suggestions/0", ['accept' => true])->assertOk()
            ->assertJsonPath('segments.0.text', 'میں دیکھ رہا ہوں')->assertJsonPath('suggestions', []);
    });

    it('puts the guesses of an earlier run aside when the views are made again, and keeps them when the client fixes run', function () {
        app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
        $transcript = urduTranscript($this);
        $transcript->update(['meta' => ['suggestions' => [['line' => 0, 'from' => 'کیسے', 'to' => 'کیسی', 'reason' => 'view_check', 'status' => 'open']]]]);
        fakeConverter();

        app(TranscriptViews::class)->make($transcript->fresh());

        expect($transcript->fresh()->meta['suggestions'][0]['status'])->toBe('stale');
        $this->getJson("/api/transcripts/{$transcript->id}")->assertJsonPath('suggestions', []);
    });

    it('checks the numbers as digits in every transliteration', function () {
        expect(TranscriptViews::failures('مجھے سولہ جی بی والا چاہیے', ['roman' => 'mujhe 16 GB wala chahiye', 'urdu' => 'مجھے 16 GB والا چاہیے'], ['roman', 'urdu'], 'ur'))->toBe([])
            ->and(TranscriptViews::failures('دو ہزار پانچ سو روپے دے دیں', ['roman' => 'Rs 2,500 de dein'], ['roman'], 'ur'))->toBe([])
            ->and(TranscriptViews::failures('میں تعل رہا ہوں', ['roman' => 'main dekh raha hoon', 'english' => 'I am looking'], ['roman', 'english'], 'ur'))->toBe(['roman']);
    });
});

it('says in the Library row how far the views are, without reading the lines (since v1.5, Phase 1C)', function () {
    $transcript = urduTranscript($this);
    $transcript->update(['meta' => ['views' => ['status' => 'making', 'started_at' => now()->toAtomString(), 'lines_done' => 12, 'lines_total' => 20]]]);

    $row = collect($this->getJson('/api/library')->assertOk()->json('data'))->firstWhere('id', $transcript->capture_session_id);

    expect($row['transcript']['views'])->toBe(['status' => 'making', 'default' => 'roman', 'progress' => [
        'roman' => ['done' => 12, 'total' => 20], 'urdu' => ['done' => 12, 'total' => 20], 'english' => ['done' => 12, 'total' => 20],
    ]]);
    $transcript->update(['meta' => ['views' => ['status' => 'ready']]]);
    $row = collect($this->getJson('/api/library')->json('data'))->firstWhere('id', $transcript->capture_session_id);
    expect($row['transcript']['views']['status'])->toBe('ready')->and($row['transcript']['views']['progress'])->toBe([]);
});
