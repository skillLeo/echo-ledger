<?php

declare(strict_types=1);

namespace App\Stt;

use App\Services\CredentialVault;

/**
 * Speech-to-text capacity on launch day (CA-A9). AssemblyAI starts only so many new live sessions a minute
 * (App\Services\Usage\StreamingStarts: 5 on its Free plan) and refuses the next ones with close 1008. A start past
 * them, from an app that speaks Soniox's real-time stream, streams from Soniox instead (POST /api/stt/token answers
 * `provider: "soniox"`, grants with protocol `soniox_rt`): the app says so with `protocols: ["soniox_rt"]`, or asks
 * with `fallback: "soniox"` after AssemblyAI refused its stream as busy. Soniox needs its key and a language it takes
 * here (config echoledger.stt_fallback); otherwise, and for every older app, the start waits its turn as before.
 */
final class SonioxFallback
{
    /** The grant protocol an app lists in `protocols` when it speaks Soniox's real-time WebSocket. */
    public const PROTOCOL = 'soniox_rt';

    /** The `fallback` value an app sends after AssemblyAI refused its stream as busy (close 1008). */
    public const HINT = 'soniox';

    /** Soniox's real-time endpoint: the grant's first init message, sent as the first frame, carries the key. */
    public const WS_URL = 'wss://stt-rt.soniox.com/transcribe-websocket';

    /** Soniox's real-time model when config has none (docs: soniox.com/docs/stt/models, one model for every language). */
    public const DEFAULT_MODEL = 'stt-rt-v5';

    public function __construct(private readonly CredentialVault $vault) {}

    /**
     * Whether a start in [$language] (an offered code, null for Auto) may stream from Soniox now: the fallback on, its
     * key set and the language one it takes here.
     */
    public function available(?string $language): bool
    {
        if (! (bool) config('echoledger.stt_fallback.enabled', true) || ! $this->vault->has('soniox', 'api_key')) {
            return false;
        }

        return $language === null || in_array($language, self::languages(), true);
    }

    /** Whether the request's `protocols` or `fallback` say the app speaks Soniox's stream. */
    public static function spokenBy(mixed $protocols, mixed $fallback): bool
    {
        return $fallback === self::HINT || (is_array($protocols) && in_array(self::PROTOCOL, $protocols, true));
    }

    /** @return list<string> the languages a fallback may stream in (Auto always may) */
    public static function languages(): array
    {
        $languages = config('echoledger.stt_fallback.soniox_languages');

        return is_array($languages) ? array_values(array_filter($languages, 'is_string')) : [];
    }

    /** The real-time model a fallback stream runs on. */
    public static function model(): string
    {
        $model = config('echoledger.stt_fallback.soniox_model');

        return is_string($model) && $model !== '' ? mb_substr($model, 0, 64) : self::DEFAULT_MODEL;
    }
}
