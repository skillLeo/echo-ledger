<?php

declare(strict_types=1);

namespace App\Stt\Drivers;

use App\Enums\CompletionMode;
use App\Enums\SttProviderKey;
use App\Enums\SttUseCase;
use App\Models\Transcript;
use App\Services\CredentialVault;
use App\Services\ProviderCopyEraser;
use App\Services\SettingsRepository;
use App\Stt\Contracts\SttProvider;
use App\Stt\Data\FinalJobRequest;
use App\Stt\Data\NormalizedTranscript;
use App\Stt\Data\ProviderCapabilities;
use App\Stt\Data\Segment;
use App\Stt\Data\StreamingGrant;
use App\Stt\Data\StreamingRequest;
use App\Stt\Data\SubmitResult;
use App\Stt\Data\WebhookEnvelope;
use App\Stt\Data\Word;
use App\Stt\EngineLimits;
use App\Stt\EngineNames;
use App\Stt\Exceptions\InvalidWebhookSignature;
use App\Stt\Exceptions\NoTemporaryKey;
use App\Stt\Exceptions\ProviderJobFailed;
use App\Stt\Exceptions\ProviderRefused;
use App\Stt\Exceptions\SttException;
use App\Stt\KeytermPolicy;
use App\Stt\LanguageChoice;
use App\Stt\SttRefusals;
use App\Stt\Support\EngineAnswer;
use App\Stt\TranscriptNormalizer;
use App\Stt\UrduExpected;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * AssemblyAI: Universal-Streaming v3 temp tokens + async multichannel transcripts with webhooks.
 * Every endpoint/field below is from docs/research/stt-assemblyai.md (R2–R8).
 */
final class AssemblyAiDriver implements SttProvider
{
    public const WEBHOOK_HEADER = 'X-EchoLedger-Webhook-Token';

    /** The value of the setting `assemblyai.region` with which all sound goes to the European servers. */
    public const EUROPE = 'eu';

    /**
     * What a job number begins with here when the European server has the recording (`eu_{their id}`); one without it is
     * at the server in the United States, as every job was before. So the result, the callback and the deletion go to the
     * server that took the recording, whatever the setting says by then, also from the queue of copies to delete.
     */
    private const EUROPE_JOB = 'eu_';

    /** AssemblyAI deletes a transcript and its sound by itself after 30 days, and may take a few more (docs/research/stt-assemblyai.md §3.8). */
    private const GONE_BY_ITSELF_DAYS = 35;

    private const API = ['us' => 'https://api.assemblyai.com', self::EUROPE => 'https://api.eu.assemblyai.com'];

    private const STREAM_HOSTS = ['us' => 'streaming.assemblyai.com', self::EUROPE => 'streaming.eu.assemblyai.com'];

    /**
     * A streaming token is redeemed within this many seconds of the grant (since 2.0.0-by 15, was 60: AssemblyAI's token
     * opens any number of sessions until then, so the window is the shortest an app needs to open its socket; an app
     * whose token ran out first asks for a new one, once),
     */
    public const REDEEM_SECONDS = 15;

    /** and the live session it opens lasts at most this long (3 hours). */
    public const MAX_SESSION_SECONDS = 10800;

    /**
     * Caption speed (Admin › Settings › AssemblyAI): the provider's turn presets, with their turn silences in ms
     * (docs: streaming/turn-detection). min_latency ends a turn after 640 ms of silence instead of balanced's 1280 ms
     * and sends the first partial at once, so captions follow speech by about a second (partials every 1 to 1.5 s).
     * The silences are also sent explicitly, so a change of the server's presets does not slow captions down.
     * The values assume no speaker_labels (with them the provider's defaults are 640 / 768 ms whatever the mode); the
     * grant never asks for speaker labels, because the two channels already tell the speakers apart.
     */
    public const STREAMING_MODES = [
        'min_latency' => ['min_turn_silence' => self::FASTEST_MIN_SILENCE_DEFAULT, 'max_turn_silence' => 640],
        'balanced' => ['min_turn_silence' => 128, 'max_turn_silence' => 1280],
        'max_accuracy' => ['min_turn_silence' => 512, 'max_turn_silence' => 2560],
    ];

    public const STREAMING_MODE_DEFAULT = 'min_latency';

    /**
     * Fastest's min_turn_silence (ms): how soon AssemblyAI checks whether a line has ended, so its words show sooner
     * (target: words on screen within a second). Admin › Settings › AssemblyAI sets it; 80 by default, never under the
     * provider's floor of 50, and below Fastest's max_turn_silence.
     */
    public const FASTEST_MIN_SILENCE_DEFAULT = 80;

    /**
     * Since V23-32: while the Call Assistant listens, a line is checked for its end after at least this much silence
     * (ms), instead of Fastest's 80, so fewer questions are split in two (docs: streaming/turn-detection,
     * `min_turn_silence`). A slower setting of the admin's stays; plain captions keep theirs.
     */
    public const ASSIST_MIN_TURN_SILENCE = 128;

    /** The streaming model; the only one offered in Admin › Settings since the Universal-Streaming ones left AssemblyAI's docs. */
    public const STREAMING_MODEL = 'universal-3-6-pro';

    /**
     * "Fast English captions" (Admin › Settings, off by default): English-only recordings stream on AssemblyAI-STT-3.7
     * Realtime (docs: api-reference/specs/streaming.yaml, 2026-11-18): partials while speech is in progress (on by
     * default), the presets, the silences and language_codes accepted; its end-of-turn check never runs before 320 ms.
     */
    public const FAST_ENGLISH_MODEL = 'assemblyai-stt-3-7-realtime';

    public const FAST_ENGLISH_MIN_SILENCE = 320;

    public const FASTEST_MIN_SILENCE_FLOOR = 50;

    public const FASTEST_MIN_SILENCE_CEILING = 600;

    /** The end of a copy for a single line, on the clock (within()), and the most seconds for one of its requests; null: a recording's own limits. */
    private ?float $until = null;

    private float $most = 0.0;

    public function __construct(
        private readonly CredentialVault $vault,
        private readonly SettingsRepository $settings,
    ) {}

    /**
     * A copy of this driver for a single line of a recording (App\Stt\AssemblyAiClips): all its requests together take no longer than
     * [$seconds], and each no longer than [$most], because the job that asks holds the worker of everybody's transcripts.
     */
    public function within(float $seconds, float $most): self
    {
        $copy = clone $this;
        $copy->until = now()->getPreciseTimestamp(3) / 1000 + $seconds;
        $copy->most = $most;

        return $copy;
    }

    public function key(): SttProviderKey
    {
        return SttProviderKey::AssemblyAi;
    }

    public function capabilities(): ProviderCapabilities
    {
        // Streaming hard limit 100 terms ≤ 50 chars; one list (≤ 6 words) also fits async + the universal-2 fallback.
        return new ProviderCapabilities(CompletionMode::AsyncWebhook, 'cloud', true, false, [], 100, 50, 6, 100, 50);
    }

    /** Where new sound goes: live and finished follow the one setting. */
    public static function region(SettingsRepository $settings): string
    {
        return $settings->get('assemblyai.region') === self::EUROPE ? self::EUROPE : 'us';
    }

    public static function api(string $region): string
    {
        return self::API[$region];
    }

    /** @return array{0: string, 1: string} the server that has the job [$jobId], and the job's number there */
    private static function placeOf(string $jobId): array
    {
        return str_starts_with($jobId, self::EUROPE_JOB) ? [self::EUROPE, substr($jobId, strlen(self::EUROPE_JOB))] : ['us', $jobId];
    }

    /** The job number as it is kept here. */
    private static function jobAt(string $region, string $id): string
    {
        return $region === self::EUROPE && $id !== '' ? self::EUROPE_JOB.$id : $id;
    }

    /** A request with the key. Europe's answers are never followed to another address: sound for Europe stays there. */
    private function to(string $region): PendingRequest
    {
        // Raw key, no "Bearer" prefix.
        $http = Http::withHeaders(['Authorization' => $this->vault->require('assemblyai', 'api_key')]);

        return $region === self::EUROPE ? $http->withoutRedirecting() : $http;
    }

    private function http(string $region): PendingRequest
    {
        return $this->limited($this->to($region)->acceptJson(), 10, 30);
    }

    /** [$request] with its limits in seconds, for the connection and for all of it; less in a copy for a single line (within()). */
    private function limited(PendingRequest $request, int|float $connect, int|float $whole): PendingRequest
    {
        if ($this->until !== null) {
            // Never 0: curl reads that as no limit at all.
            $whole = max(1.0, min($whole, $this->most, $this->until - now()->getPreciseTimestamp(3) / 1000));
        }

        return $request->connectTimeout(min($connect, $whole))->timeout($whole);
    }

    public function streamingGrant(StreamingRequest $request): StreamingGrant
    {
        // Since launch (2.3): a session lasts at most what the person has left (SttGrants), AssemblyAI's minimum 60 s.
        $longest = max(60, min(self::MAX_SESSION_SECONDS, $request->maxSessionSeconds ?? self::MAX_SESSION_SECONDS));
        $region = self::region($this->settings);
        // In Europe the next engine takes over when no token comes (SttTokenController), so nobody waits long for it.
        $response = $this->http($region)->connectTimeout($region === self::EUROPE ? 5 : 10)->timeout($region === self::EUROPE ? 6 : 10)
            ->get('https://'.self::STREAM_HOSTS[$region].'/v3/token', [
                'expires_in_seconds' => self::REDEEM_SECONDS,
                'max_session_duration_seconds' => $longest,
            ]);
        // ADM-01: no credit or a key AssemblyAI does not accept is the admin's to fix: counted for the console's alert
        // (the kind only, never AssemblyAI's words), and answered as any refused request.
        $refusal = $response->failed() ? self::refusalKind($response) : null;
        if ($refusal !== null) {
            try {
                app(SttRefusals::class)->record($refusal, $request->useCase === SttUseCase::Dictation ? 'dictation' : 'captions', SttRefusals::REPORTER_SERVER);
            } catch (Throwable $e) {
                // A count that cannot be written does not change the answer: the app still gets 502 provider_error.
                report($e);
            }

            throw new ProviderRefused($response, $refusal);
        }
        $token = $response->throw()->json('token');
        if (! is_string($token) || $token === '') {
            throw new NoTemporaryKey('AssemblyAI returned no streaming token.');
        }

        $keyterms = KeytermPolicy::forProvider($request->keyterms, $this->capabilities(), true);
        $model = $this->streamingModelFor($request->language);
        $query = http_build_query([
            'speech_model' => $model,
            'encoding' => 'pcm_s16le',
            'sample_rate' => $request->sampleRate,
            // A stream that gets nothing for 30 s, neither audio nor a KeepAlive, ends (3006) and stops costing:
            // the apps send a KeepAlive after 10 s with nothing to send (ringing with captions open, a pause).
            'inactivity_timeout' => 30,
            ...$this->turnSettings($model, $request->assist),
            'token' => $token,
        ], '', '&', PHP_QUERY_RFC3986);
        $wsUrl = 'wss://'.self::STREAM_HOSTS[$region].'/v3/ws?'.$query;
        // Universal-3.6 Pro is steered to the chosen languages with language_codes in UpdateConfiguration (an array;
        // language_code is ignored by streaming). Automatic leaves it out: native code switching.
        $update = [];
        if ($keyterms !== []) {
            $update['keyterms_prompt'] = $keyterms;
        }
        if ($request->language !== null && self::streamingSupportsLanguages($model)) {
            $codes = LanguageChoice::codes($request->language);
            if ($codes !== []) {
                $update['language_codes'] = $codes;
            }
        }
        $init = $update === [] ? [] : [['type' => 'UpdateConfiguration', ...$update]];
        $expires = now()->addSeconds(self::REDEEM_SECONDS);

        // Tokens are multi-use and not config-bound: one token serves every channel session.
        $grants = array_map(fn (string $channel): array => [
            'channel' => $channel,
            'transport' => 'websocket',
            'protocol' => 'assemblyai_v3',
            'ws_url' => $wsUrl,
            'redeem_by' => $expires->toAtomString(),
            'max_session_seconds' => $longest,
            'audio' => ['encoding' => 'pcm_s16le', 'sample_rate' => $request->sampleRate, 'channels' => 1, 'frame_ms' => 50],
            'init_messages' => $init,
        ], $request->channels);

        return new StreamingGrant('assemblyai', 'cloud', $expires, $keyterms, $grants);
    }

    /**
     * `no_credit` or `bad_key` when AssemblyAI refused a request for one of those (docs/research/stt-assemblyai.md §5:
     * 401 for a missing or invalid key, a negative balance or insufficient funds in the error), else null.
     */
    public static function refusalKind(Response $response): ?string
    {
        $error = mb_strtolower((string) (is_array($response->json()) ? ($response->json()['error'] ?? '') : $response->body()));
        if ($response->status() === 402 || preg_match('/balance|insufficient|top up|credit|funds/', $error) === 1) {
            return 'no_credit';
        }
        if ($response->status() === 401 || preg_match('/api key is disabled|invalid api key|authentication error/', $error) === 1) {
            return 'bad_key';
        }

        return null;
    }

    /**
     * The models that may hear a finished recording, the preferred one first (AssemblyAI-STT-3.7 goes first wherever it
     * stands): Universal-2 behind it takes the languages it does not know.
     *
     * @return list<string>
     */
    private function fileModels(): array
    {
        return EngineNames::currentList($this->settings->get('assemblyai.async_models')) ?: SettingsRepository::DEFAULTS['assemblyai.async_models'];
    }

    /**
     * Whether [$response] may refuse a request for its field [$field]: `named` when a 400 names it, `general` when it
     * names none of the fields that were [$sent]; null for a 400 about another field, a missing credit, a key or an
     * account that is not allowed, and any other answer.
     *
     * @param  list<string>  $sent
     */
    private static function mayRefuse(Response $response, string $field, array $sent): ?string
    {
        if ($response->status() !== 400) {
            return null;
        }
        $named = self::fieldsNamed($response, $sent);
        if (in_array($field, $named, true)) {
            return 'named';
        }

        return $named === [] && self::refusalKind($response) === null && preg_match('/authori[sz]|authenti|api key|permission|forbidden/i', $response->body()) !== 1
            ? 'general' : null;
    }

    /**
     * The fields of [$sent] that the refusal [$response] names, as whole words.
     *
     * @param  list<string>  $sent
     * @return list<string>
     */
    private static function fieldsNamed(Response $response, array $sent): array
    {
        return array_values(array_filter($sent, fn (string $field): bool => preg_match('/\b'.preg_quote($field, '/').'\b/i', $response->body()) === 1));
    }

    public function submitFinal(FinalJobRequest $request): SubmitResult
    {
        $region = self::region($this->settings); // once: the upload and the start go to the same server
        $base = self::api($region);

        $stream = fopen($request->primaryPath, 'rb');
        if ($stream === false) {
            throw new RuntimeException('Cannot read decrypted recording.');
        }
        try {
            $uploadUrl = (string) $this->limited($this->to($region), EngineLimits::connectSeconds(), EngineLimits::sendSeconds((int) @filesize($request->primaryPath)))
                ->withBody(Utils::streamFor($stream), 'application/octet-stream')
                ->post($base.'/v2/upload')->throw()->json('upload_url');
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
        if ($uploadUrl === '') {
            throw EngineAnswer::broken('AssemblyAI'); // nothing to transcribe without the upload's address
        }

        $body = [
            'audio_url' => $uploadUrl,
            'speech_models' => $this->fileModels(),
            'multichannel' => $request->isStereo(),
            'punctuate' => true,
            'format_text' => true,
            // "um" and "uh" stay out whichever model hears it: Universal-2 leaves them out by default, AssemblyAI-STT-3.7
            // keeps them unless told (docs, 2026-12-25: pre-recorded-audio/include-filler-words).
            'disfluencies' => false,
        ];
        // Since 2.1: speakers told apart on one channel, for a recording in one room (REC-02) or with Improve's Speakers
        // (RTX-01: 2, or 3 for "3 or more"); a call's two channels already tell its sides apart, so never there.
        if ($request->separatesSpeakers()) {
            $body['speaker_labels'] = true;
            if ($request->speakers() === 2) {
                $body['speakers_expected'] = 2;
            } elseif ($request->speakers() === 3) {
                $body['speaker_options'] = ['min_speakers_expected' => 3];
            }
        }
        // Urdu and Arabic come with English words: Universal-2 code switching (two codes, one English; AssemblyAI-STT-3.7
        // lists both too, but has not been compared on our calls). Another language: its code. Auto: detection limited to
        // the languages Auto may pick (`expected_languages` is a hint, so the result is checked again when it arrives),
        // and Universal-2 alone when Urdu is to be expected, which AssemblyAI-STT-3.7 writes in Hindi letters.
        // These three options are mutually exclusive (docs/research/stt-assemblyai.md).
        $codes = LanguageChoice::codes($request->language);
        if (count($codes) === 2) {
            $body['language_codes'] = $codes;
            $body['speech_models'] = ['universal-2'];
        } elseif ($codes !== []) {
            $body['language_code'] = $codes[0];
        } else {
            $body['language_detection'] = true;
            $body['language_detection_options'] = ['expected_languages' => LanguageChoice::autoLanguages($this->settings), 'fallback_language' => 'auto'];
            // Asked only now, after the upload: the apps send a recording's captions right after its last piece.
            if (UrduExpected::in($request->session)) {
                $body['speech_models'] = ['universal-2'];
            }
        }
        $keyterms = KeytermPolicy::forProvider($request->keyterms, $this->capabilities(), false);
        if ($keyterms !== []) {
            $body['keyterms_prompt'] = $keyterms;
        }
        $secret = $this->vault->get('assemblyai', 'webhook_secret');
        if ($request->webhookUrl !== null && $secret !== null) {
            // Their callback names the job only: the address says which server calls (verifyWebhook).
            $body['webhook_url'] = $request->webhookUrl.($region === self::EUROPE ? '&region='.self::EUROPE : '');
            $body['webhook_auth_header_name'] = self::WEBHOOK_HEADER;
            $body['webhook_auth_header_value'] = self::webhookToken($secret, $request->ref());
        }
        if ($request->begins !== null) {
            ($request->begins)();
        }

        $start = fn (array $body): Response => $this->limited($this->to($region)->acceptJson(), 15, 60)
            ->post($base.'/v2/transcript', $body);
        $response = $start($body);
        // Their reference names `disfluencies` for AssemblyAI-STT-3.7 and Universal-2 only, and does not say what another
        // model answers to it: a 400 that may be about it is followed by the same request without it, once. A 400 starts
        // nothing, so nothing is billed twice. The notes never hold the recording or AssemblyAI's words (they can quote
        // what we sent); the transcript keeps the last answer's words, as for any refusal.
        $about = self::mayRefuse($response, 'disfluencies', array_keys($body));
        if ($about !== null) {
            $note = ['field' => 'disfluencies', 'answer' => $about, 'speech_models' => $body['speech_models']];
            Log::warning('AssemblyAI refused a transcript sent with a field it may not take: asked for again without it', $note);
            unset($body['disfluencies']);
            $response = $start($body);
            if ($response->failed()) {
                Log::warning('AssemblyAI refused the transcript again, now without the field the first try carried', [...$note,
                    'status' => $response->status(), 'names' => self::fieldsNamed($response, array_keys($body))]);
            }
        }
        $id = (string) $response->throw()->json('id');
        if ($id === '') {
            throw new RuntimeException('AssemblyAI returned no transcript id.');
        }

        return SubmitResult::submitted(self::jobAt($region, $id));
    }

    /**
     * The turn settings for the stream: `mode` on Universal-3.6 Pro (the model with the presets), and the preset's turn silences on every model (the budget Universal-Streaming models take
     * those too). An unknown stored mode falls back to min_latency. [$assist]: captions the Call Assistant listens to,
     * whose min_turn_silence is at least ASSIST_MIN_TURN_SILENCE (since V23-32).
     *
     * @return array<string, string|int>
     */
    public function turnSettings(string $model, bool $assist = false): array
    {
        $mode = (string) $this->settings->get('assemblyai.streaming_mode', self::STREAMING_MODE_DEFAULT);
        if (! array_key_exists($mode, self::STREAMING_MODES)) {
            $mode = self::STREAMING_MODE_DEFAULT;
        }

        $silences = self::STREAMING_MODES[$mode];
        if ($mode === 'min_latency') {
            $silences['min_turn_silence'] = self::fastestMinSilence($this->settings->get('assemblyai.fastest_min_silence_ms'));
        }
        if ($assist) {
            $silences['min_turn_silence'] = max(self::ASSIST_MIN_TURN_SILENCE, (int) $silences['min_turn_silence']);
        }

        if ($model === self::FAST_ENGLISH_MODEL) {
            // Its end-of-turn check never runs before 320 ms: say so rather than send a value it ignores.
            $silences['min_turn_silence'] = max(self::FAST_ENGLISH_MIN_SILENCE, (int) $silences['min_turn_silence']);
        }

        return (in_array($model, [self::STREAMING_MODEL, self::FAST_ENGLISH_MODEL], true) ? ['mode' => $mode] : []) + $silences;
    }

    /**
     * The streaming model stored by the admin, read as Universal-3.6 Pro when it is anything else (the Universal-Streaming
     * models are no longer documented).
     */
    public static function storedStreamingModel(mixed $value): string
    {
        return $value === self::STREAMING_MODEL ? $value : self::STREAMING_MODEL;
    }

    /** The model for a stream in [$language]: 3.7 Realtime for English only when Fast English captions is on. */
    public function streamingModelFor(?string $language): string
    {
        if ((bool) $this->settings->get('assemblyai.fast_english', false) && LanguageChoice::codes($language) === ['en']) {
            return self::FAST_ENGLISH_MODEL;
        }

        return self::storedStreamingModel($this->settings->get('assemblyai.streaming_model'));
    }

    /** The admin's Fastest min_turn_silence, kept between the floor and the ceiling; anything else is the default. */
    public static function fastestMinSilence(mixed $value): int
    {
        if (! is_numeric($value)) {
            return self::FASTEST_MIN_SILENCE_DEFAULT;
        }

        return max(self::FASTEST_MIN_SILENCE_FLOOR, min(self::FASTEST_MIN_SILENCE_CEILING, (int) $value));
    }

    /**
     * Streaming models that take language_codes: Universal-3.6 Pro (32 languages incl. Urdu and Hindi, code switching in
     * one stream). The English and the six-language multilingual models do not cover Urdu or Hindi (docs: models.md).
     */
    public static function streamingSupportsLanguages(string $model): bool
    {
        return $model === self::STREAMING_MODEL || $model === self::FAST_ENGLISH_MODEL;
    }

    /** Stateless per-recording webhook secret: base64url(HMAC-SHA256(secret, "assemblyai|{rid}")). */
    public static function webhookToken(string $secret, string $rid): string
    {
        return rtrim(strtr(base64_encode(hash_hmac('sha256', 'assemblyai|'.$rid, $secret, true)), '+/', '-_'), '=');
    }

    public function verifyWebhook(Request $request): WebhookEnvelope
    {
        $secret = $this->vault->get('assemblyai', 'webhook_secret')
            ?? throw new InvalidWebhookSignature('AssemblyAI webhook secret is not configured.');
        // A malformed recording id (for example `rid[]=x`) is a bad signature, never a server error.
        $rid = $request->query('rid', '');
        $rid = is_string($rid) ? $rid : '';
        $given = (string) $request->header(self::WEBHOOK_HEADER, '');
        if ($rid === '' || $given === '' || ! hash_equals(self::webhookToken($secret, $rid), $given)) {
            throw new InvalidWebhookSignature('Invalid AssemblyAI webhook token.');
        }

        $payload = json_decode($request->getContent(), true);
        $payload = is_array($payload) ? $payload : [];
        $jobId = is_scalar($payload['transcript_id'] ?? null) ? (string) $payload['transcript_id'] : '';
        // The number as our start stored it, in the stored body too: what is deleted later is read from there.
        if ($jobId !== '' && $request->query('region') === self::EUROPE) {
            $payload['transcript_id'] = $jobId = self::jobAt(self::EUROPE, $jobId);
        }
        $status = is_scalar($payload['status'] ?? null) ? (string) $payload['status'] : '';
        if ($jobId === '') {
            throw new InvalidWebhookSignature('Webhook body has no transcript_id.');
        }

        return new WebhookEnvelope("assemblyai:{$jobId}:{$status}", $rid, $jobId, $status === 'completed' ? 'completed' : ($status === 'error' ? 'error' : $status), $payload);
    }

    public function fetchResult(Transcript $transcript, ?array $webhookPayload = null): ?NormalizedTranscript
    {
        $jobId = (string) $transcript->provider_job_id;
        if ($jobId === '') {
            return null;
        }
        [$region, $id] = self::placeOf($jobId);
        $read = fn (): array => (array) $this->http($region)->get(self::api($region).'/v2/transcript/'.rawurlencode($id))->throw()->json();
        $isWhole = fn (array $a): bool => ($a['status'] ?? '') !== 'completed' || self::holdsWords($a);
        // A finished job whose answer has no words is read again; one that is not finished is looked at later. For a single line both are
        // looked at later, by the next job: this one does not hold its worker with a pause.
        $data = $this->until === null ? (array) EngineAnswer::read('AssemblyAI', $read, $isWhole) : $read();
        if (! $isWhole($data)) {
            return null;
        }
        $status = (string) ($data['status'] ?? '');
        if ($status === 'error') {
            throw new ProviderJobFailed((string) ($data['error'] ?? 'AssemblyAI reported an error.'));
        }

        return $status === 'completed' ? $this->normalize($data) : null;
    }

    /**
     * Whether a finished job's body carries its transcript. One channel's text alone is one too (normalize() keeps it).
     *
     * @param  array<string, mixed>  $data  GET /v2/transcript/{id} body
     */
    private static function holdsWords(array $data): bool
    {
        $list = is_array($data['utterances'] ?? null) && $data['utterances'] !== [] ? $data['utterances'] : ($data['words'] ?? null);
        $text = $data['text'] ?? null;

        return EngineAnswer::holdsWords($list, $text) || ((int) ($data['audio_channels'] ?? 1) < 2 && is_string($text));
    }

    /** @param array<string, mixed> $data GET /v2/transcript/{id} body */
    public function normalize(array $data): NormalizedTranscript
    {
        $channelCount = (int) ($data['audio_channels'] ?? 1);
        $multichannel = $channelCount >= 2;
        $segments = [];
        $order = [];

        $utterances = is_array($data['utterances'] ?? null) ? $data['utterances'] : [];
        if ($utterances !== []) {
            foreach ($utterances as $u) {
                $channel = max(1, min(2, (int) ($u['channel'] ?? 1))); // channel is a string: "1" = left = Me
                $words = array_map(fn (array $w): Word => new Word((string) $w['text'], (int) $w['start'], (int) $w['end'],
                    isset($w['confidence']) ? (float) $w['confidence'] : null), array_values((array) ($u['words'] ?? [])));
                // One channel told apart (A, B, …): "Speaker 1", "Speaker 2", … as every engine's (REC-02).
                $speaker = $multichannel ? TranscriptNormalizer::speakerFor($channel, 2)
                    : (isset($u['speaker']) ? TranscriptNormalizer::numberedSpeaker((string) $u['speaker'], $order) : 'Speaker');
                $segments[] = new Segment($channel, $speaker, (int) $u['start'], (int) $u['end'], trim((string) $u['text']), $words);
            }
        } else {
            $byChannel = [];
            foreach ((array) ($data['words'] ?? []) as $w) {
                $channel = max(1, min(2, (int) ($w['channel'] ?? 1)));
                $byChannel[$channel][] = new Word((string) $w['text'], (int) $w['start'], (int) $w['end'],
                    isset($w['confidence']) ? (float) $w['confidence'] : null);
            }
            foreach ($byChannel as $channel => $words) {
                array_push($segments, ...TranscriptNormalizer::segmentWords($words, $channel,
                    TranscriptNormalizer::speakerFor($channel, $multichannel ? 2 : 1)));
            }
        }

        $segments = TranscriptNormalizer::sortByStart($segments);
        if ($multichannel) {
            $segments = TranscriptNormalizer::dedupeBleed($segments);
        }

        return new NormalizedTranscript(
            $multichannel ? TranscriptNormalizer::plainText($segments) : trim((string) ($data['text'] ?? TranscriptNormalizer::plainText($segments))),
            $segments,
            isset($data['language_code']) ? (string) $data['language_code'] : null,
            array_filter([
                'speech_model_used' => $data['speech_model_used'] ?? null,
                'audio_channels' => $channelCount,
                'audio_duration_s' => $data['audio_duration'] ?? null,
            ], fn ($v) => $v !== null),
        );
    }

    public function keepsCopy(): bool
    {
        return true;
    }

    public function deleteRemote(Transcript $transcript): void
    {
        if ($transcript->provider_job_id === null) {
            return;
        }
        if (str_starts_with($transcript->provider_job_id, ProviderCopyEraser::MARK_PREFIX)) {
            // Our own number of a job that nobody has named: AssemblyAI would answer 404 to it, and that counts as deleted.
            if ($transcript->created_at->lte(now()->subDays(self::GONE_BY_ITSELF_DAYS))) {
                return;
            }
            throw new SttException('AssemblyAI has not named the job of this line yet.');
        }
        // DELETE also removes the uploaded audio (no standalone upload delete exists). It may run inside a device's
        // DELETE /api/sessions request, so it gets at most 10 seconds; a failure is retried by stt:reconcile.
        [$region, $id] = self::placeOf($transcript->provider_job_id);
        $response = $this->http($region)->connectTimeout(5)->timeout(10)->delete(self::api($region).'/v2/transcript/'.rawurlencode($id));
        if ($response->failed() && $response->status() !== 404) {
            $response->throw();
        }
        if ($response->redirect()) {
            throw new RuntimeException('AssemblyAI sent the deletion to another address; it is tried again.');
        }
    }
}
