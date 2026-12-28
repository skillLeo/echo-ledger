<?php

declare(strict_types=1);

namespace App\Stt;

use App\Enums\SttProviderKey;
use App\Models\Device;
use App\Services\CredentialVault;
use App\Services\Usage\FallbackStart;
use App\Services\Usage\FallbackStarts;
use App\Stt\Data\StreamingGrant;
use App\Stt\Data\StreamingRequest;
use App\Stt\Drivers\AssemblyAiDriver;
use App\Stt\Exceptions\NoTemporaryKey;
use App\Stt\Exceptions\ProviderNotConfigured;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Speech-to-text capacity on launch day (CA-A9). AssemblyAI starts only so many new live sessions a minute
 * (App\Services\Usage\StreamingStarts: 5 on its Free plan) and refuses the next ones with close 1008. A start past
 * them, from an app that speaks Soniox's real-time stream, streams from Soniox instead (POST /api/stt/token answers
 * `provider: "soniox"`, grants with protocol `soniox_rt`): the app says so with `protocols: ["soniox_rt"]`, or asks
 * with `fallback: "soniox"` after AssemblyAI refused its stream as busy. Soniox needs its key and a language it takes
 * here (config echoledger.stt_fallback); otherwise, and for every older app, the start waits its turn as before.
 *
 * Soniox's temporary key is a general key for its real-time stream (Soniox scopes it by use, `transcribe_websocket`,
 * and expiry only), so grant() gives one only to a device that AssemblyAI's count held back or that AssemblyAI refused
 * as busy in the last minute, once, within the device's, person's, workspace's and site's own limits of Soniox starts
 * a minute (App\Services\Usage\FallbackStarts), and each key opens a stream only within KEY_SECONDS. Its minutes are
 * reported and billed as AssemblyAI's live minutes are (POST /api/usage, provider `soniox`): they count against the
 * person's minutes and only for the time since this grant (StreamingGrants).
 */
final class SonioxFallback
{
    /**
     * The grant protocol an app lists in `protocols` when it speaks Soniox's real-time WebSocket with the key in the
     * grant's first message (until SonioxKey's cutoff only). An app that sends the key with the connection lists
     * SonioxKey::ON_CONNECT, and its grants say that protocol and carry the key as `api_key` (2.0.0-ck).
     */
    public const PROTOCOL = 'soniox_rt';

    /** The `fallback` value an app sends after AssemblyAI refused its stream as busy (close 1008). */
    public const HINT = 'soniox';

    /** Soniox's real-time endpoint: the key goes with the connection (SonioxKey::ON_CONNECT), or until the cutoff in the first frame. */
    public const WS_URL = 'wss://stt-rt.soniox.com/transcribe-websocket';

    /** Soniox's real-time model when config has none (docs: soniox.com/docs/stt/models, one model for every language). */
    public const DEFAULT_MODEL = 'stt-rt-v6';

    /**
     * How long a fallback key may open its stream: the shortest that still works, the same minute AssemblyAI's own
     * token has (a stream it opened is not cut when it expires).
     */
    public const KEY_SECONDS = AssemblyAiDriver::REDEEM_SECONDS;

    /** The longest a start waits when Soniox gave no key (it may be back sooner than the next minute). */
    public const KEY_RETRY_SECONDS = 5;

    /** After Soniox gave no key, so long no start goes to it that another engine can take (SonioxFirst). */
    private const NO_KEY_SECONDS = 60;

    private const NO_KEY = 'soniox:gave-no-key';

    public function __construct(
        private readonly CredentialVault $vault,
        private readonly FallbackStarts $starts,
        private readonly SttManager $stt,
    ) {}

    /**
     * Soniox's grant for [$device]'s start that AssemblyAI can't take this minute (held back or refused as busy, it
     * waits [$busyFor] seconds otherwise): the grant, else the seconds the app waits before it asks again (429
     * streaming_busy). Only with the device's fallback ticket and within FallbackStarts' limits; when Soniox gives no
     * key, at most KEY_RETRY_SECONDS. [$asked]: the app sent `fallback: "soniox"` (logged as a count). [$routed]: the
     * server chose Soniox itself (LanguageRouter::live: AssemblyAI has no key here, or does not hear the language; or its
     * European server gave no key), so there is no start of AssemblyAI's to show a ticket for; the limits are the same.
     * [$first]: Soniox is the first engine of this start's language (SonioxFirst), told apart in the log only.
     */
    public function grant(Device $device, StreamingRequest $request, int $busyFor, bool $asked, bool $routed = false, bool $first = false): StreamingGrant|int
    {
        $sessions = count($request->channels);
        $start = $this->starts->admit($device, $sessions, $busyFor, ! $routed);
        if (! $start instanceof FallbackStart) {
            return $start;
        }

        try {
            $grant = $this->stt->driver(SttProviderKey::Soniox)->streamingGrant($request);
        } catch (Throwable $e) {
            try {
                $this->starts->giveBack($start);
            } catch (Throwable $giveBack) {
                // The start stays counted until its minute ends.
                Log::warning('Fallback sessions not given back after a failed grant', ['sessions' => $sessions, 'error' => $giveBack::class]);
            }
            // Only Soniox giving no key: anything else is a fault of ours and is reported as one.
            if (! ($e instanceof RequestException || $e instanceof ConnectionException || $e instanceof ProviderNotConfigured || $e instanceof NoTemporaryKey)) {
                throw $e;
            }
            Cache::put(self::NO_KEY, true, self::NO_KEY_SECONDS);
            // Soniox gave no key: the start waits its turn (the app keeps "Starting…"), a little. Counts only.
            Log::warning('Live sessions held back: the fallback engine gave no streaming key', ['use_case' => $request->useCase->value,
                'sessions' => $sessions, 'status' => $e instanceof RequestException ? $e->response->status() : null, 'error' => $e::class]);

            return max(1, min($busyFor, self::KEY_RETRY_SECONDS));
        }
        // Counts only: never a key, a session or anything said.
        $why = match (true) {
            $first => 'it is the first one for this language',
            $routed => 'the live engine has no key, not this language, or gave no answer',
            default => 'the live engine is busy this minute',
        };
        Log::info('Live sessions streamed on the fallback engine: '.$why, ['use_case' => $request->useCase->value,
            'sessions' => $sessions, 'asked' => $asked]);

        return $grant;
    }

    /** Whether Soniox gave no key a moment ago: a start that has another engine doesn't wait for it again. */
    public static function gaveNoKeyLately(): bool
    {
        return Cache::has(self::NO_KEY);
    }

    /**
     * Whether a start in [$language] (an offered code, null for Auto) may stream from Soniox now: the fallback on, its
     * key set and the language one it takes here.
     */
    public function available(?string $language): bool
    {
        return self::streams($language) && $this->vault->has('soniox', 'api_key');
    }

    /** Whether live starts may stream from Soniox here in [$language] (null for Auto), its key aside. */
    public static function streams(?string $language): bool
    {
        return (bool) config('echoledger.stt_fallback.enabled', true) && ($language === null || in_array($language, self::languages(), true));
    }

    /** Whether the request's `protocols` or `fallback` say the app speaks Soniox's stream. */
    public static function spokenBy(mixed $protocols, mixed $fallback): bool
    {
        if (SonioxKey::sentWithConnection($protocols)) {
            return true;
        }

        // An app that puts the key in the first message: only until Soniox stops taking it there (MA-01); after that its
        // start waits its turn, as every older app's does, rather than stream from a key Soniox refuses.
        return SonioxKey::inMessageWorks() && ($fallback === self::HINT || (is_array($protocols) && in_array(self::PROTOCOL, $protocols, true)));
    }

    /** @return list<string> the languages a fallback may stream in (Auto always may) */
    public static function languages(): array
    {
        $languages = config('echoledger.stt_fallback.soniox_languages');

        return is_array($languages) ? array_values(array_filter($languages, 'is_string')) : [];
    }

    /** The real-time model of every live Soniox stream: captions, dictation and Live Translate. */
    public static function model(): string
    {
        $model = config('echoledger.stt_fallback.soniox_model');

        return is_string($model) && $model !== '' ? mb_substr(EngineNames::current($model), 0, 64) : self::DEFAULT_MODEL;
    }
}
