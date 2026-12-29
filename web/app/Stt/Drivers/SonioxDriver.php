<?php

declare(strict_types=1);

namespace App\Stt\Drivers;

use App\Enums\CompletionMode;
use App\Enums\SttProviderKey;
use App\Models\Transcript;
use App\Services\CredentialVault;
use App\Services\Health\ErrorAlerts;
use App\Services\ProviderCopyEraser;
use App\Services\SettingsRepository;
use App\Services\Usage\SttGrants;
use App\Stt\ChannelLanguage;
use App\Stt\Contracts\ClipTranscriber;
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
use App\Stt\DialectHint;
use App\Stt\EngineLimits;
use App\Stt\EngineNames;
use App\Stt\Exceptions\InvalidWebhookSignature;
use App\Stt\Exceptions\NoTemporaryKey;
use App\Stt\Exceptions\ProviderJobFailed;
use App\Stt\KeytermPolicy;
use App\Stt\LanguageChoice;
use App\Stt\SonioxFallback;
use App\Stt\SonioxKey;
use App\Stt\Support\EngineAnswer;
use App\Stt\TranscriptNormalizer;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Soniox async transcription (docs checked 2026-10-27: soniox.com/docs/stt/api-reference):
 * - `POST /v1/files` (multipart `file`, `client_reference_id`: a random mark of ours) → file id; `GET /v1/files` lists
 *   the files with their marks; `POST /v1/transcriptions` with `model` (`stt-async-v6`), `file_id`, `language_hints`
 *   (+ `language_hints_strict` when the user chose the language), `context.terms`, `webhook_url` and
 *   `webhook_auth_header_name` / `_value`; the webhook body is `{id, status}` with status completed or error.
 * - `GET /v1/transcriptions/{id}` (status queued | processing | completed | error), `GET …/{id}/transcript`
 *   (`text`, `tokens[]` with `text`, `start_ms`, `end_ms`, `confidence`, `speaker` when diarized), and DELETE of the
 *   transcription and the file.
 *
 * Soniox has no per-channel mode. With the per-channel files a device uploaded, each channel is its own job (Me and
 * Client stay exact); otherwise the stereo file is sent once with speaker diarization and the speakers are labelled
 * "Speaker 1" / "Speaker 2". Job ids and file ids are kept comma-separated (channel order) in provider_job_id and
 * provider_transcript_id.
 *
 * Live streams (CA-A9): only as the fallback when AssemblyAI's new sessions this minute are used, to apps that speak
 * Soniox's real-time WebSocket (App\Stt\SonioxFallback); never an engine the console picks for live captions. Each
 * channel gets its own temporary key (`POST /v1/auth/temporary-api-key`, `usage_type: transcribe_websocket`, as Live
 * Translate's), carried in the grant's one init message, the stream's first frame.
 */
final class SonioxDriver implements ClipTranscriber, SttProvider
{
    public const WEBHOOK_HEADER = 'X-EchoLedger-Webhook-Token';

    private const BASE = 'https://api.soniox.com';

    public function __construct(
        private readonly CredentialVault $vault,
        private readonly SettingsRepository $settings,
    ) {}

    public function key(): SttProviderKey
    {
        return SttProviderKey::Soniox;
    }

    public function capabilities(): ProviderCapabilities
    {
        // Context is limited to 8,000 tokens (~10,000 characters); 200 short terms stay well inside it.
        return new ProviderCapabilities(CompletionMode::AsyncWebhook, 'cloud', false, false, [], 200, 100, 8, 0, 0, usesChannelArtifacts: true);
    }

    private function http(): PendingRequest
    {
        return Http::withToken($this->vault->require('soniox', 'api_key'))->acceptJson()->baseUrl(self::BASE)->connectTimeout(15)->timeout(60);
    }

    /**
     * A fallback live stream per channel (CA-A9): `wss://stt-rt.soniox.com/transcribe-websocket`, opened with the
     * grant's init message (model, audio format, the language's hints and the key terms as context). The temporary key
     * goes in that message for an app before 2.0.0-ck, or since then, for an app that lists `soniox_rt_header`, as the
     * grant's `api_key`, which the app sends with the connection (MA-01).
     * The key starts a stream only until `redeem_by` (SonioxFallback::KEY_SECONDS); a stream it opened is not cut then.
     */
    public function streamingGrant(StreamingRequest $request): StreamingGrant
    {
        // Soniox reads the key terms as context, the same limits as its final transcripts.
        $keyterms = KeytermPolicy::forProvider($request->keyterms, $this->capabilities(), false);
        $languages = $request->language === null ? LanguageChoice::autoLanguages($this->settings) : LanguageChoice::codes($request->language);
        // The shortest expiry that works: the key only opens the stream (SonioxFallback::KEY_SECONDS).
        $expires = now()->addSeconds(SonioxFallback::KEY_SECONDS);
        $grants = [];
        $asked = microtime(true);
        foreach ($request->channels as $channel) {
            // Since 2.0.0-by the key opens one stream, and Soniox ends that stream at the grant's length itself (an app
            // that ignored `max_session_seconds` could otherwise stream up to Soniox's 300 minutes on it).
            $body = ['usage_type' => 'transcribe_websocket', 'expires_in_seconds' => SonioxFallback::KEY_SECONDS, 'single_use' => true];
            if ($request->maxSessionSeconds !== null) {
                $body['max_session_duration_seconds'] = max(1, min(SttGrants::TRANSLATE_STREAM_SECONDS, $request->maxSessionSeconds));
            }
            $http = $this->http()->timeout(10);
            if ($request->keyWithinSeconds !== null) {
                // Another engine waits to take this start: what one key took is not there for the next.
                $left = max(1, $request->keyWithinSeconds - (int) floor(microtime(true) - $asked));
                $http = $http->connectTimeout($left)->timeout($left);
            }
            $answer = $http->post('/v1/auth/temporary-api-key', $body);
            ErrorAlerts::liveAnswer(SttProviderKey::Soniox->value, $answer);
            $answer = $answer->throw()->json();
            $key = is_array($answer) ? ($answer['api_key'] ?? null) : null;
            if (! is_string($key) || $key === '') {
                throw new NoTemporaryKey('Soniox returned no temporary key.');
            }
            // Since 2.0.0-ck an app that sends the key with the connection gets it beside the first frame, never in it
            // (MA-01: from 15 January 2027 Soniox refuses a key only in the first message).
            $config = ($request->keyOnConnect ? [] : ['api_key' => $key]) + [
                'model' => SonioxFallback::model(),
                'audio_format' => 'pcm_s16le',
                'sample_rate' => $request->sampleRate,
                'num_channels' => 1,
                'enable_endpoint_detection' => true,
            ];
            if ($languages !== []) {
                $config['language_hints'] = $languages;
            }
            if ($keyterms !== []) {
                $config['context'] = ['terms' => $keyterms];
            }
            $grants[] = [
                'channel' => $channel,
                'transport' => 'websocket',
                'protocol' => $request->keyOnConnect ? SonioxKey::ON_CONNECT : SonioxFallback::PROTOCOL,
                'ws_url' => SonioxFallback::WS_URL,
                'redeem_by' => $expires->toAtomString(),
                // What the person has left (SttGrants): the app ends the stream there, and since 2.0.0-by Soniox too.
                'max_session_seconds' => $request->maxSessionSeconds,
                'audio' => ['encoding' => 'pcm_s16le', 'sample_rate' => $request->sampleRate, 'channels' => 1, 'frame_ms' => 50],
                'init_messages' => [$config],
            ] + ($request->keyOnConnect ? ['api_key' => $key] : []);
        }

        return new StreamingGrant(SttProviderKey::Soniox->value, 'cloud', $expires, $keyterms, $grants);
    }

    /**
     * The request body of `POST /v1/transcriptions` (public for the request-building tests).
     *
     * @return array<string, mixed>
     */
    public function transcriptionBody(string $fileId, FinalJobRequest $request, bool $diarize, string $rid): array
    {
        $body = [
            'model' => $this->fileModel(),
            'file_id' => $fileId,
            'client_reference_id' => $rid,
        ];
        $codes = LanguageChoice::codes($request->language);
        if ($codes === []) {
            // Auto: detect per part, steered (not restricted) to the languages Auto may pick; the result is checked again.
            $body['enable_language_identification'] = true;
            $body['language_hints'] = LanguageChoice::autoLanguages($this->settings);
        } else {
            // A chosen language is a hint the model should rely on, so Urdu is not drifted to Hindi.
            $body['language_hints'] = array_values(array_unique([...array_filter($codes, fn (string $c): bool => $c !== 'en'), ...array_filter($codes, fn (string $c): bool => $c === 'en')]));
            $body['language_hints_strict'] = true;
        }
        if ($diarize) {
            $body['enable_speaker_diarization'] = true;
        }
        $terms = KeytermPolicy::forProvider($request->keyterms, $this->capabilities(), false);
        if ($terms !== []) {
            $body['context'] = ['terms' => $terms];
        }
        $secret = $this->vault->get('soniox', 'webhook_secret');
        if ($request->webhookUrl !== null && $secret !== null) {
            $body['webhook_url'] = $request->webhookUrl;
            $body['webhook_auth_header_name'] = self::WEBHOOK_HEADER;
            $body['webhook_auth_header_value'] = self::webhookToken($secret, $rid);
        }

        return $body;
    }

    public function submitFinal(FinalJobRequest $request): SubmitResult
    {
        $rid = $request->transcript->id;
        $channels = $request->hasChannelArtifacts()
            ? [[$request->channel1Path, (string) $request->channel1Mime], [$request->channel2Path, (string) $request->channel2Mime]]
            : [[$request->primaryPath, $request->primary->mime]];
        // A stereo file sent once is told apart into its two sides; since 2.1 also one channel, for a recording in one room
        // (REC-02) or Improve's Speakers.
        $diarize = ! $request->hasChannelArtifacts() && ($request->isStereo() || $request->separatesSpeakers());

        $jobs = [];
        $files = [];
        try {
            foreach ($channels as [$path, $mime]) {
                $fileId = $this->upload((string) $path, $mime, count($channels));
                $files[] = $fileId;
                $id = (string) $this->http()->post('/v1/transcriptions', $this->transcriptionBody($fileId, $request, $diarize, $rid))->throw()->json('id');
                if ($id === '') {
                    throw new RuntimeException('Soniox returned no transcription id.');
                }
                $jobs[] = $id;
            }
        } catch (Throwable $e) {
            // Nothing half-submitted is left behind on the provider.
            $this->deleteUnnamed($jobs, $files);
            throw $e;
        }

        return SubmitResult::submitted(implode(',', $jobs), implode(',', $files));
    }

    /** Sends one of the [$files] files of a recording and gives back its id. */
    private function upload(string $path, string $mime, int $files = 1): string
    {
        $http = $this->http()->timeout(EngineLimits::sendSeconds((int) @filesize($path), $files)); // no key: stops here, nothing is sent
        $mark = Str::random(40); // says nothing about the person or the recording
        $stream = fopen($path, 'rb');
        if ($stream === false) {
            throw new RuntimeException('Cannot read decrypted recording.');
        }
        try {
            $id = (string) $http->attach('file', $stream, 'recording', ['Content-Type' => $mime])
                ->post('/v1/files', ['client_reference_id' => $mark])->throw()->json('id');
            if ($id === '') {
                throw new RuntimeException('Soniox returned no file id.');
            }

            return $id;
        } catch (Throwable $e) {
            // Unless Soniox refused it, it may have the file and only its answer was lost: found by the mark (deleteMarked).
            if (! $e instanceof RequestException || ! $e->response->clientError()) {
                app(ProviderCopyEraser::class)->schedule(SttProviderKey::Soniox, self::MARK_PREFIX.$mark, null, ProviderCopyEraser::reason($e));
            }
            throw $e;
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    /** Stateless per-recording webhook secret: base64url(HMAC-SHA256(secret, "soniox|{rid}")). */
    public static function webhookToken(string $secret, string $rid): string
    {
        return rtrim(strtr(base64_encode(hash_hmac('sha256', 'soniox|'.$rid, $secret, true)), '+/', '-_'), '=');
    }

    public function verifyWebhook(Request $request): WebhookEnvelope
    {
        $secret = $this->vault->get('soniox', 'webhook_secret')
            ?? throw new InvalidWebhookSignature('Soniox webhook secret is not configured.');
        $rid = $request->query('rid', '');
        $rid = is_string($rid) ? $rid : '';
        $given = (string) $request->header(self::WEBHOOK_HEADER, '');
        if ($rid === '' || $given === '' || ! hash_equals(self::webhookToken($secret, $rid), $given)) {
            throw new InvalidWebhookSignature('Invalid Soniox webhook token.');
        }
        $payload = json_decode($request->getContent(), true);
        $payload = is_array($payload) ? $payload : [];
        $id = is_scalar($payload['id'] ?? null) ? (string) $payload['id'] : '';
        $status = is_scalar($payload['status'] ?? null) ? (string) $payload['status'] : '';
        if ($id === '') {
            throw new InvalidWebhookSignature('Webhook body has no transcription id.');
        }

        // A two-channel recording has two jobs: the job id is not cross-checked against the stored list here;
        // fetchResult reads every job and only finishes when all are done.
        return new WebhookEnvelope("soniox:{$id}:{$status}", $rid, null, $status === 'completed' ? 'completed' : ($status === 'error' ? 'error' : $status), $payload);
    }

    public function fetchResult(Transcript $transcript, ?array $webhookPayload = null): ?NormalizedTranscript
    {
        $jobs = self::ids($transcript->provider_job_id);
        if ($jobs === []) {
            return null;
        }
        $tokensByJob = [];
        foreach ($jobs as $job) {
            $status = (array) $this->http()->get('/v1/transcriptions/'.rawurlencode($job))->throw()->json();
            $state = (string) ($status['status'] ?? '');
            if ($state === 'error') {
                throw new ProviderJobFailed((string) ($status['error_message'] ?? 'Soniox reported an error.'));
            }
            if ($state !== 'completed') {
                return null;
            }
            $tokensByJob[] = $this->tokens($job);
        }

        $channels = (int) ($transcript->captureSession->recordings()->where('role', 'primary')->value('channels') ?? 1);

        return $this->normalize($tokensByJob, $transcript->language, oneChannel: $channels < 2);
    }

    /** @return array<string, mixed> the finished job's `GET …/transcript` body */
    private function tokens(string $job): array
    {
        return (array) EngineAnswer::read('Soniox',
            fn (): array => (array) $this->http()->get('/v1/transcriptions/'.rawurlencode($job).'/transcript')->throw()->json(),
            fn (array $a): bool => EngineAnswer::holdsWords($a['tokens'] ?? null, $a['text'] ?? null));
    }

    /**
     * Soniox transcripts (one per job) as our segments. One job per channel: job 1 is Me, job 2 is Client. One job
     * for a stereo file: diarized speakers 1 and 2 go to channels 1 and 2 as "Speaker 1" / "Speaker 2". One mono
     * job: "Speaker", or since 2.1 (REC-02, [$oneChannel]) the speakers it told apart, each turn on channel 1 as
     * "Speaker 1", "Speaker 2", … in the order they first speak.
     *
     * @param  list<array<string, mixed>>  $transcripts  GET /v1/transcriptions/{id}/transcript bodies, in channel order
     */
    public function normalize(array $transcripts, ?string $language = null, bool $oneChannel = false): NormalizedTranscript
    {
        $segments = [];
        $perChannel = count($transcripts) >= 2;
        foreach ($transcripts as $index => $data) {
            $tokens = array_values(array_filter((array) ($data['tokens'] ?? []), 'is_array'));
            if ($perChannel) {
                $channel = $index + 1;
                array_push($segments, ...self::withLanguages(TranscriptNormalizer::segmentWords(self::words($tokens), $channel, TranscriptNormalizer::speakerFor($channel, 2)), $tokens));

                continue;
            }
            $bySpeaker = [];
            foreach ($tokens as $token) {
                $bySpeaker[(string) ($token['speaker'] ?? '')][] = $token;
            }
            // One channel told apart: its turns, "Speaker 1" first, also when it found one speaker (as every engine).
            if ($oneChannel && (count($bySpeaker) > 1 || array_key_first($bySpeaker) !== '')) {
                array_push($segments, ...self::turns($tokens));

                continue;
            }
            $diarized = count($bySpeaker) > 1 || array_key_first($bySpeaker) !== '';
            foreach ($bySpeaker as $speaker => $speakerTokens) {
                $channel = $diarized && (string) $speaker !== '1' ? 2 : 1;
                $label = $diarized ? 'Speaker '.($speaker === '' ? '1' : $speaker) : 'Speaker';
                array_push($segments, ...self::withLanguages(TranscriptNormalizer::segmentWords(self::words($speakerTokens), $channel, $label), $speakerTokens));
            }
        }
        $segments = TranscriptNormalizer::sortByStart($segments);
        if ($perChannel) {
            $segments = TranscriptNormalizer::dedupeBleed($segments);
        }

        return new NormalizedTranscript(
            TranscriptNormalizer::plainText($segments),
            $segments,
            LanguageChoice::normalize($language) ?? $this->heardIn($segments),
            ['model' => $this->fileModel(), 'audio_channels' => $perChannel ? 2 : 1],
        );
    }

    /**
     * The language of the whole recording, decided over all its lines ([ChannelLanguage::overLines]), never by the first
     * word: a call in Urdu that begins with "Okay" is Urdu. A language that Auto may not pick comes back as Soniox named it
     * ("fa"), so that TranscriptStore asks again; null when it named none.
     *
     * @param  list<Segment>  $segments
     */
    private function heardIn(array $segments): ?string
    {
        $lines = $greeting = [];
        foreach ($segments as $segment) {
            $line = [];
            foreach ($segment->words as $word) {
                if ($word->language === null) {
                    continue;
                }
                $name = LanguageChoice::fromDetected($word->language) ?? $word->language;
                if (ChannelLanguage::isGreeting($word->text)) {
                    $greeting[] = $name; // counts only when nothing else was said
                } else {
                    $line[] = $name;
                }
            }
            $lines[] = $line;
        }

        $allowed = LanguageChoice::autoLanguages($this->settings);

        return ChannelLanguage::overLines($lines, $allowed) ?? ChannelLanguage::overLines([$greeting], $allowed);
    }

    /**
     * One channel's tokens told apart by speaker (since 2.1, REC-02): each turn (the tokens in a row of one speaker) as
     * segments on channel 1, "Speaker 1", "Speaker 2", … in the order they first speak, each line in its language.
     *
     * @param  list<array<string, mixed>>  $tokens
     * @return list<Segment>
     */
    private static function turns(array $tokens): array
    {
        $order = [];
        $segments = [];
        $turn = [];
        $current = null;
        foreach ([...$tokens, null] as $token) {
            $speaker = $token !== null ? (string) ($token['speaker'] ?? '') : null;
            if ($turn !== [] && ($token === null || $speaker !== $current)) {
                $label = TranscriptNormalizer::numberedSpeaker((string) $current, $order);
                array_push($segments, ...self::withLanguages(TranscriptNormalizer::segmentWords(self::words($turn), 1, $label), $turn));
                $turn = [];
            }
            if ($token !== null) {
                $current = $speaker;
                $turn[] = $token;
            }
        }

        return $segments;
    }

    /**
     * Since 2.0.0-o: each line in the language most of its tokens were heard in (Soniox names one per token when it
     * identifies languages); a line with none stays unknown.
     *
     * @param  list<Segment>  $segments  lines made from [$tokens]
     * @param  list<array<string, mixed>>  $tokens
     * @return list<Segment>
     */
    public static function withLanguages(array $segments, array $tokens): array
    {
        $heard = [];
        foreach ($tokens as $token) {
            $language = LanguageChoice::fromDetected($token['language'] ?? null);
            if ($language !== null && trim((string) ($token['text'] ?? '')) !== '') {
                $heard[] = [(int) ($token['start_ms'] ?? 0), $language];
            }
        }
        if ($heard === []) {
            return $segments;
        }
        // The lines of one side come in order and do not overlap: one pass over the tokens in time order.
        usort($heard, fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $next = 0;
        $out = [];
        foreach ($segments as $segment) {
            while ($next < count($heard) && $heard[$next][0] < $segment->startMs) {
                $next++;
            }
            $count = [];
            for ($i = $next; $i < count($heard) && $heard[$i][0] <= $segment->endMs; $i++) {
                $count[$heard[$i][1]] = ($count[$heard[$i][1]] ?? 0) + 1;
            }
            arsort($count);
            $out[] = $count === [] ? $segment : $segment->withLanguage((string) array_key_first($count));
        }

        return $out;
    }

    /**
     * Soniox tokens are pieces of words: a piece that starts with a space begins a new word, the others continue it.
     *
     * @param  list<array<string, mixed>>  $tokens
     * @return list<Word>
     */
    public static function words(array $tokens): array
    {
        $words = [];
        $current = null;
        foreach ($tokens as $token) {
            $text = (string) ($token['text'] ?? '');
            if ($text === '' || $text === '<end>') {
                continue;
            }
            $start = (int) ($token['start_ms'] ?? 0);
            $end = (int) ($token['end_ms'] ?? $start);
            $confidence = isset($token['confidence']) ? (float) $token['confidence'] : null;
            $startsWord = $current === null || preg_match('/^\s/u', $text) === 1;
            if ($startsWord) {
                if ($current !== null) {
                    $words[] = new Word($current['text'], $current['start'], $current['end'], $current['confidence'], $current['language']);
                }
                $name = $token['language'] ?? null;
                $current = ['text' => trim($text), 'start' => $start, 'end' => $end, 'confidence' => $confidence, 'language' => is_string($name) && $name !== '' ? $name : null];
            } else {
                $current['text'] .= $text;
                $current['end'] = max($current['end'], $end);
                $current['confidence'] = $confidence === null ? $current['confidence'] : min($current['confidence'] ?? $confidence, $confidence);
            }
        }
        if ($current !== null && $current['text'] !== '') {
            $words[] = new Word($current['text'], $current['start'], $current['end'], $current['confidence'], $current['language']);
        }

        return array_values(array_filter($words, fn (Word $w): bool => $w->text !== ''));
    }

    /** How long a clip may take at Soniox before the double-check gives up on it (short notes answer in seconds). */
    public const CLIP_WAIT_S = 45;

    /**
     * Double-check (since v1.5, Phase 1C): one side of a short note, transcribed and waited for here; the file and the
     * job are deleted at once. [$language] is a strict hint; the Arabic dialect hint goes in as context.
     *
     * @return array{text: string, billed_ms: int}
     */
    public function transcribeClip(string $path, float $seconds, ?string $language): array
    {
        $fileId = $this->upload($path, str_ends_with($path, '.wav') ? 'audio/wav' : 'audio/flac');
        $job = null;
        try {
            $body = ['model' => $this->fileModel(), 'file_id' => $fileId];
            $codes = LanguageChoice::codes($language);
            if ($codes === []) {
                $body['enable_language_identification'] = true;
                $body['language_hints'] = LanguageChoice::autoLanguages($this->settings);
            } else {
                $body['language_hints'] = $codes;
                $body['language_hints_strict'] = true;
            }
            $hint = DialectHint::text($language, $this->settings);
            if ($hint !== null) {
                $body['context'] = ['text' => $hint];
            }
            $job = (string) $this->http()->post('/v1/transcriptions', $body)->throw()->json('id');
            $deadline = microtime(true) + self::CLIP_WAIT_S;
            do {
                $status = (array) $this->http()->get('/v1/transcriptions/'.rawurlencode($job))->throw()->json();
                $state = (string) ($status['status'] ?? '');
                if ($state === 'error') {
                    throw new ProviderJobFailed((string) ($status['error_message'] ?? 'Soniox reported an error.'));
                }
                if ($state === 'completed') {
                    $data = $this->tokens($job);
                    $words = self::words(array_values(array_filter((array) ($data['tokens'] ?? []), 'is_array')));
                    $text = trim(implode(' ', array_map(fn (Word $w): string => $w->text, $words)));

                    return ['text' => $text, 'billed_ms' => (int) round($seconds * 1000)];
                }
                usleep(700_000);
            } while (microtime(true) < $deadline);

            throw new RuntimeException('Soniox did not answer within '.self::CLIP_WAIT_S.' s.');
        } finally {
            $this->deleteUnnamed($job !== null && $job !== '' ? [$job] : [], [$fileId]);
        }
    }

    public function keepsCopy(): bool
    {
        return true;
    }

    /** Before the id of an uploaded file that waits for its delete without a job (`provider_deletions`). */
    private const FILE_PREFIX = 'files/';

    /** Before our own mark of a file whose id we were never told (`provider_deletions`). */
    private const MARK_PREFIX = 'marked/';

    /** A marked file that is not listed this long after it was sent never arrived. */
    private const MARK_LOOKED_FOR_MINUTES = 15;

    public function deleteRemote(Transcript $transcript): void
    {
        $jobs = self::ids($transcript->provider_job_id);
        if (count($jobs) === 1 && str_starts_with($jobs[0], self::MARK_PREFIX)) {
            $this->deleteMarked(mb_substr($jobs[0], mb_strlen(self::MARK_PREFIX)), $transcript->created_at->lte(now()->subMinutes(self::MARK_LOOKED_FOR_MINUTES)));

            return;
        }
        $files = array_filter($jobs, fn (string $id): bool => str_starts_with($id, self::FILE_PREFIX));
        $failed = $this->deleteIds(array_values(array_diff($jobs, $files)), [
            ...array_map(fn (string $id): string => mb_substr($id, mb_strlen(self::FILE_PREFIX)), array_values($files)),
            ...self::ids($transcript->provider_transcript_id),
        ]);
        if ($failed !== []) {
            throw reset($failed);
        }
    }

    /**
     * Deletes the file that carries exactly [$mark], never one by its age or name. Not listed: it may still be on its way,
     * so it is looked for again, unless this is the [$last] look.
     */
    private function deleteMarked(string $mark, bool $last): void
    {
        $found = [];
        $cursor = null;
        do {
            $page = (array) $this->http()->connectTimeout(5)->timeout(10)->get('/v1/files', ['limit' => 1000] + ($cursor !== null ? ['cursor' => $cursor] : []))->throw()->json();
            foreach (array_filter((array) ($page['files'] ?? []), 'is_array') as $file) {
                if (($file['client_reference_id'] ?? null) === $mark && is_string($file['id'] ?? null)) {
                    $found[] = $file['id'];
                }
            }
            $before = $cursor;
            $cursor = is_string($page['next_page_cursor'] ?? null) && $page['next_page_cursor'] !== '' ? $page['next_page_cursor'] : null;
        } while ($found === [] && $cursor !== null && $cursor !== $before);
        if ($found === [] && ! $last) {
            throw new RuntimeException('The file is not listed yet.');
        }
        $failed = $this->deleteIds([], $found);
        if ($failed !== []) {
            throw reset($failed);
        }
    }

    /**
     * Deletes a job and its files that no transcript names (a clip, a half-sent recording); stt:reconcile tries a failed
     * one again.
     *
     * @param  list<string>  $jobs
     * @param  list<string>  $files
     */
    private function deleteUnnamed(array $jobs, array $files): void
    {
        foreach ($this->deleteIds($jobs, $files) as $id => $e) {
            app(ProviderCopyEraser::class)->keepForLater(SttProviderKey::Soniox, (string) $id, null, $e);
        }
    }

    /**
     * Asks for every id's delete, also after one failed. When Soniox does not answer at all, the others are not asked
     * for: a person's delete waits for this, and a recording of two channels has four ids (10 s each).
     *
     * @param  list<string>  $jobs
     * @param  list<string>  $files
     * @return array<string, Throwable> what was not deleted: the job's id, or FILE_PREFIX and the file's
     */
    private function deleteIds(array $jobs, array $files): array
    {
        $failed = [];
        $silent = null;
        foreach ([['/v1/transcriptions/', '', $jobs], ['/v1/files/', self::FILE_PREFIX, $files]] as [$path, $prefix, $ids]) {
            foreach ($ids as $id) {
                if ($silent !== null) {
                    $failed[$prefix.$id] = $silent;

                    continue;
                }
                try {
                    $response = $this->http()->connectTimeout(5)->timeout(10)->delete($path.rawurlencode($id));
                    if ($response->failed() && $response->status() !== 404) {
                        $response->throw();
                    }
                } catch (Throwable $e) {
                    $failed[$prefix.$id] = $e;
                    $silent = $e instanceof ConnectionException ? $e : null;
                }
            }
        }

        return $failed;
    }

    /** The model of every recording and note. */
    private function fileModel(): string
    {
        return EngineNames::current((string) $this->settings->get('soniox.async_model', SettingsRepository::DEFAULTS['soniox.async_model']));
    }

    /** @return list<string> */
    private static function ids(?string $value): array
    {
        return array_values(array_filter(array_map('trim', explode(',', (string) $value)), fn (string $id): bool => $id !== ''));
    }
}
