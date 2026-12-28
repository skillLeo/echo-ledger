<?php

declare(strict_types=1);

namespace App\Stt;

use App\Enums\RecordingRole;
use App\Enums\SttProviderKey;
use App\Enums\SttUseCase;
use App\Models\CaptureSession;
use App\Services\CredentialVault;
use App\Services\Entitlements\Features;
use App\Services\SettingsRepository;
use App\Services\Usage\UsageLedger;
use App\Services\Workspaces\PlanLimits;
use App\Stt\Drivers\AssemblyAiDriver;

/**
 * Which engine transcribes which language. The console keeps an ordered list per language (Settings → Recording →
 * "Engine per language"); the first engine on the list that has its key and supports the language is used, and when
 * it is not the first one the decision says so ("fallback"). When none has its key, the per-use-case provider is used.
 *
 * Lists are kept for English, Urdu, Arabic, `other` (the More languages) and `auto` (no language chosen).
 *
 * Support tables are from the providers' documentation (checked 2026-10-28):
 * - AssemblyAI pre-recorded: Urdu only on Universal-2 (Universal-3.5 Pro does not list it); code switching takes two
 *   codes, one of them English. Streaming: Universal-3.6 Pro lists Urdu, steered with `language_codes`.
 * - ElevenLabs Scribe v2: 90+ languages incl. Urdu (urd) and Arabic; one `language_code`, ISO 639-1 or 639-3. In no
 *   default list, and left out of a stored one while it may not hear customers (SettingsRepository::mayHear).
 * - Soniox: one model for all languages, `language_hints` (+ strict); final transcripts only here.
 */
final class LanguageRouter
{
    /** Routing key of the More languages. */
    public const OTHER = 'other';

    /** Routing key of recordings whose language is Auto. */
    public const AUTO = 'auto';

    private const ALL = ['en', 'ur', 'ar', 'fr', 'de', 'es', 'it', 'pt', 'nl', 'tr', 'ru'];

    /** @var array<string, list<string>> engine => languages its final transcript supports */
    public const FINAL_SUPPORT = [
        'assemblyai' => self::ALL,
        'elevenlabs' => self::ALL,
        'soniox' => self::ALL,
        'groq' => self::ALL,
        // Since v1.5, final transcripts only; in no default list until the Accuracy Lab picks it.
        'gemini' => self::ALL,
        'azure_mai' => ['en'],
        'whispercpp_local' => self::ALL,
        'parakeet_local' => ['en'],
    ];

    /** @var array<string, list<string>> */
    public const DEFAULT_FINAL_ROUTES = [
        // Since v1.5 (Phase 1C), cheapest first: Whisper large-v3 on Groq. The Accuracy Lab moves a language to another
        // engine only when it is clearly better there; a missing key moves to the next engine on the list.
        'en' => ['groq', 'soniox', 'assemblyai'],
        'ur' => ['groq', 'soniox', 'assemblyai'],
        'ar' => ['groq', 'soniox', 'assemblyai'],
        self::OTHER => ['groq', 'soniox', 'assemblyai'],
        // Auto: Whisper decides each side's language over the whole side (App\Stt\ChannelLanguage); a language whose
        // own list starts with another engine is then run there (TranscriptStore).
        self::AUTO => ['groq', 'soniox', 'assemblyai'],
    ];

    /**
     * The defaults before v1.5 Phase 1C: a stored list still equal to one of them was never chosen by anyone, so the
     * migration 2026_11_27_000001 moves it to the new default.
     *
     * @var array<string, list<string>>
     */
    public const PREVIOUS_FINAL_ROUTES = [
        'en' => ['assemblyai', 'groq', 'elevenlabs', 'soniox'],
        'ur' => ['groq', 'soniox', 'elevenlabs', 'assemblyai'],
        'ar' => ['elevenlabs', 'soniox', 'groq', 'assemblyai'],
        self::OTHER => ['elevenlabs', 'soniox', 'groq', 'assemblyai'],
        self::AUTO => ['groq', 'assemblyai', 'soniox', 'elevenlabs'],
    ];

    /** The routing key of a language: its own list for English, Urdu and Arabic, `other` for the rest, `auto`. */
    public static function routeKey(?string $language): string
    {
        $language = LanguageChoice::normalize($language);
        if ($language === null) {
            return self::AUTO;
        }

        return in_array($language, ['en', 'ur', 'ar'], true) ? $language : self::OTHER;
    }

    public static function routeLabel(string $key): string
    {
        return match ($key) {
            self::OTHER => 'Other languages',
            self::AUTO => 'Auto',
            default => LanguageChoice::label($key),
        };
    }

    /** @return list<string> the default list of a routing key */
    public static function defaultsFor(string $key): array
    {
        return self::DEFAULT_FINAL_ROUTES[$key] ?? self::DEFAULT_FINAL_ROUTES[self::OTHER];
    }

    /**
     * Live captions follow the engine the console picked for them, then the live engines in their order: no per-language
     * list unless one is stored (`routing.live`).
     *
     * @var array<string, list<string>>
     */
    public const DEFAULT_LIVE_ROUTES = [];

    /**
     * Engines that tell the speakers on one channel apart (since 2.1, REC-02). A recording of several people in one room
     * goes to the first of them on its language's list, the others (Whisper on Groq) only after them, unless the console
     * switches it off (`routing.in_person_speakers`, for cost).
     */
    public const SPEAKER_ENGINES = ['assemblyai', 'elevenlabs', 'soniox'];

    /**
     * Engines the server gives a streaming key for (live captions, dictation, the Soniox stream in AssemblyAI's place and
     * Azure's speech): a plan without any of them has neither live captions nor dictation (since 2.0.0-ch).
     */
    public const STREAMING_ENGINES = ['assemblyai', 'soniox', 'azure_mai'];

    /**
     * Engines live captions stream from, in order: Soniox where AssemblyAI has no key or does not hear the language.
     * Never ElevenLabs: it keeps live sessions and has no call to delete them.
     */
    private const LIVE_ENGINES = ['assemblyai', 'soniox'];

    public function __construct(
        private readonly SettingsRepository $settings,
        private readonly CredentialVault $vault,
    ) {}

    /** The language a recording is transcribed in: its own choice, else its client's, else the console default. */
    public function languageFor(CaptureSession $session, ?string $override = null): ?string
    {
        return LanguageChoice::normalize($override) ?? LanguageChoice::normalize($session->language)
            ?? LanguageChoice::normalize($session->client?->language) ?? LanguageChoice::normalize($this->settings->get('default_language'));
    }

    /**
     * The engine for a final transcript (or voice note) in [$language]. [$session] may be one not stored yet (its first
     * choice when it is created): its person's plan and its recording mode count, it has no files to check yet.
     */
    public function final(?string $language, SttUseCase $useCase, ?CaptureSession $session = null): RouteDecision
    {
        $language = LanguageChoice::normalize($language);
        $default = $this->settings->providerFor($useCase);
        $routes = $this->routes('routing.final', self::DEFAULT_FINAL_ROUTES);
        // Auto has its own list like every language (Auto checks the language afterwards); the engine chosen for the
        // use case is the last resort when no engine on the list has its key.
        $list = $routes[self::routeKey($language)] ?? [$default->value];
        if ($this->separatesSpeakers($session?->recording_mode)) {
            $list = self::speakersFirst($list);
        }
        $wanted = SttProviderKey::tryFrom($list[0] ?? '') ?? $default;
        foreach ($list as $engine) {
            $key = SttProviderKey::tryFrom($engine);
            if ($key !== null && ($language === null || $this->supportsFinal($key, $language)) && $this->configured($key) && $this->fits($key, $session, $language)) {
                return new RouteDecision($key, $wanted, $language, $key !== $wanted);
            }
        }

        // Since v1.6 the use case's engine may be a premium one the person's plan leaves out: the first one it allows.
        if ($session !== null && ! $this->fits($default, $session, $language)) {
            $default = $this->candidates($language, $session)[0] ?? $default;
        }

        return new RouteDecision($default, $wanted, $language, $default !== $wanted);
    }

    /**
     * The engine for live captions in [$language]. Since 2.0.0-ch, with [$allowed] (the engines the person's plan allows,
     * Entitlements::engines), the first engine on the language's list that the plan allows (planAllowsLive), streams the
     * language and has its key; when none does, the list's first that streams it, as without a plan. Soniox only when
     * the app speaks its stream ([$soniox]) and the plan has it, if there is a plan.
     *
     * @param  list<string>|null  $allowed
     */
    public function live(?string $language, ?array $allowed = null, bool $soniox = false): RouteDecision
    {
        $language = LanguageChoice::normalize($language);
        $default = $this->settings->providerFor(SttUseCase::LiveCaptions);
        $soniox = $soniox && ($allowed === null || in_array(SttProviderKey::Soniox->value, $allowed, true));
        $streams = fn (SttProviderKey $key): bool => ($key !== SttProviderKey::Soniox || $soniox) && $this->supportsLive($key, $language) && $this->configured($key);
        if ($language === null) {
            // Auto keeps the console's engine, unless the plan leaves it out or it is AssemblyAI without its key.
            if (($allowed !== null && ! $this->planAllowsLive($default, $allowed)) || ($default === SttProviderKey::AssemblyAi && ! $this->configured($default))) {
                foreach (self::LIVE_ENGINES as $engine) {
                    $key = SttProviderKey::from($engine);
                    if ($streams($key) && ($allowed === null || $this->planAllowsLive($key, $allowed))) {
                        return new RouteDecision($key, $default, null, $key !== $default);
                    }
                }
            }

            return new RouteDecision($default, $default, null, false);
        }
        // A stored list may still name ElevenLabs, from before it left live captions: the others on it count.
        $stored = array_values(array_diff($this->routes('routing.live', self::DEFAULT_LIVE_ROUTES)[$language] ?? [], [SttProviderKey::ElevenLabs->value]));
        $list = $stored !== [] ? $stored : array_values(array_unique([$default->value, ...self::LIVE_ENGINES]));
        $wanted = SttProviderKey::tryFrom($list[0]) ?? $default;
        foreach ($allowed === null ? [] : $list as $engine) {
            $key = SttProviderKey::tryFrom($engine);
            if ($key !== null && $streams($key) && $this->planAllowsLive($key, $allowed)) {
                return new RouteDecision($key, $wanted, $language, $key !== $wanted);
            }
        }
        foreach ($list as $engine) {
            $key = SttProviderKey::tryFrom($engine);
            if ($key !== null && $streams($key)) {
                return new RouteDecision($key, $wanted, $language, $key !== $wanted);
            }
        }

        return new RouteDecision($default, $wanted, $language, $default !== $wanted);
    }

    /** Whether [$key] can stream [$language] (null: Auto) here now: it hears it and has its key. */
    public function streamsNow(SttProviderKey $key, ?string $language): bool
    {
        return $this->supportsLive($key, LanguageChoice::normalize($language)) && $this->configured($key);
    }

    /**
     * Whether the plan's engines [$allowed] let live captions use [$key] (since 2.0.0-ch): an engine on the list, or one
     * the server pays nothing for.
     *
     * @param  list<string>  $allowed
     */
    public function planAllowsLive(SttProviderKey $key, array $allowed): bool
    {
        return ! UsageLedger::isBillable($key) || in_array($key->value, $allowed, true);
    }

    /**
     * Whether the plan's engines [$allowed] hold one the server can give a streaming key for (since 2.0.0-ch): without
     * one, live captions and dictation are not in the plan (Free's engines: Groq, the person's own key, the computer).
     *
     * @param  list<string>  $allowed
     */
    public static function streamsAny(array $allowed): bool
    {
        return array_intersect(self::STREAMING_ENGINES, $allowed) !== [];
    }

    /** A recording in one room goes to an engine that tells its speakers apart first, unless the console says not to. */
    private function separatesSpeakers(?string $recordingMode): bool
    {
        return $recordingMode === CaptureSession::MODE_IN_PERSON && $this->settings->get('routing.in_person_speakers') !== false;
    }

    /**
     * [$list] with the engines that tell speakers apart first, each group in the list's order.
     *
     * @param  list<string>  $list
     * @return list<string>
     */
    public static function speakersFirst(array $list): array
    {
        $apart = array_values(array_filter($list, fn (string $e): bool => in_array($e, self::SPEAKER_ENGINES, true)));

        return [...$apart, ...array_values(array_diff($list, $apart))];
    }

    /**
     * Engines that can transcribe [$language] here (key present, language supported), in routing order then the rest
     * (a recording in one room: the engines that tell speakers apart first, as [final]):
     * the choices for "Compare engines" and for "Re-transcribe with …".
     *
     * @return list<SttProviderKey>
     */
    public function candidates(?string $language, ?CaptureSession $session = null): array
    {
        $language = LanguageChoice::normalize($language);
        $ordered = $this->routes('routing.final', self::DEFAULT_FINAL_ROUTES)[self::routeKey($language)] ?? [];
        foreach (array_keys(self::FINAL_SUPPORT) as $engine) {
            if (! in_array($engine, $ordered, true)) {
                $ordered[] = $engine;
            }
        }
        if ($this->separatesSpeakers($session?->recording_mode)) {
            $ordered = self::speakersFirst($ordered);
        }
        $out = [];
        foreach ($ordered as $engine) {
            $key = SttProviderKey::tryFrom($engine);
            if ($key !== null && ($language === null || $this->supportsFinal($key, $language)) && $this->configured($key) && $this->fits($key, $session, $language)
                && ! in_array($key, [SttProviderKey::ParakeetLocal], true)) {
                $out[] = $key;
            }
        }

        return $out;
    }

    /** Puts [$engine] first for [$language]'s list (the winner of a comparison; a More language moves `other`). */
    public function prefer(string $language, SttProviderKey $engine): void
    {
        if (LanguageChoice::normalize($language) === null) {
            return;
        }
        $this->preferKey(self::routeKey($language), $engine);
    }

    /**
     * Puts [$engine] first in the list of routing key [$key] (en, ur, ar, other or auto; since v1.5 for the Accuracy
     * Lab's categories); the other engines keep their order behind it. False for a key that has no list, and for an engine
     * that may not hear customers.
     */
    public function preferKey(string $key, SttProviderKey $engine): bool
    {
        if (! array_key_exists($key, self::DEFAULT_FINAL_ROUTES) || ! $this->settings->mayHear($engine)) {
            return false;
        }
        $routes = self::merge($this->settings->get('routing.final'), self::DEFAULT_FINAL_ROUTES); // as stored, whatever is off now
        $routes[$key] = array_values(array_unique([$engine->value, ...($routes[$key] ?? [])]));
        $this->settings->set('routing.final', $routes);

        return true;
    }

    public function supportsFinal(SttProviderKey $key, string $language): bool
    {
        return in_array($language, self::FINAL_SUPPORT[$key->value], true);
    }

    /** Whether [$key] streams live captions in [$language] (null: Auto) here; its key is configured()'s. */
    public function supportsLive(SttProviderKey $key, ?string $language): bool
    {
        return match ($key) {
            SttProviderKey::AssemblyAi => $language === null || $language === 'en'
                || AssemblyAiDriver::streamingSupportsLanguages(AssemblyAiDriver::storedStreamingModel($this->settings->get('assemblyai.streaming_model'))),
            SttProviderKey::Soniox => SonioxFallback::streams($language),
            default => false,
        };
    }

    /** The engine may hear customers and has what it needs to run here: a key (cloud) or a server address (self-hosted). */
    public function configured(SttProviderKey $key): bool
    {
        return $this->settings->mayHear($key) && match ($key) {
            SttProviderKey::AssemblyAi => $this->vault->has('assemblyai', 'api_key'),
            SttProviderKey::ElevenLabs => $this->vault->has('elevenlabs', 'api_key'),
            SttProviderKey::Soniox => $this->vault->has('soniox', 'api_key'),
            SttProviderKey::Groq => $this->vault->has('groq', 'api_key'),
            SttProviderKey::Gemini => $this->vault->has('gemini', 'api_key'),
            SttProviderKey::AzureMai => $this->vault->has('azure', 'api_key') && $this->settings->get('azure.endpoint') !== null,
            SttProviderKey::WhisperCppLocal => $this->settings->get('whisper.base_url') !== null,
            SttProviderKey::ParakeetLocal => true,
        };
    }

    /** @return list<SttProviderKey> the premium engines that work here now: the only ones a plan may speak of (Features::hidden) */
    public function premiumOn(): array
    {
        return array_values(array_filter(array_map(SttProviderKey::from(...), Features::PREMIUM_ENGINES), $this->configured(...)));
    }

    /**
     * Whether the plan of [$session]'s person lets [$key] transcribe it in [$language] (null: Auto). Since v1.6 ElevenLabs
     * and Gemini are premium engines: only for plans with `premium_engines`. Since GT-01 the console may open one for a
     * language on every paid plan and the trial (Arabic: ElevenLabs, not Whisper).
     */
    public function planAllowsFinal(SttProviderKey $key, CaptureSession $session, ?string $language): bool
    {
        return ! in_array($key->value, Features::PREMIUM_ENGINES, true)
            || app(PlanLimits::class)->allowsPremium((int) $session->workspace_id, (int) $session->user_id, $key, $language);
    }

    /** The plan allows the engine, and one that needs the per-channel files cannot take a stereo recording that has none. */
    private function fits(SttProviderKey $key, ?CaptureSession $session, ?string $language): bool
    {
        if ($session === null) {
            return true;
        }
        if (! $this->planAllowsFinal($key, $session, $language)) {
            return false;
        }
        $caps = app(SttManager::class)->driver($key)->capabilities();
        // A recording not stored yet has no files to check (its first choice, made when it is created).
        if (! $caps->needsChannelArtifacts || ! $session->exists) {
            return true;
        }
        $roles = $session->recordings()->pluck('role')->map(fn ($r) => $r instanceof RecordingRole ? $r->value : (string) $r)->all();
        $primary = $session->recordings()->where('role', RecordingRole::Primary->value)->first();

        return ($primary !== null && $primary->channels < 2) || (in_array('channel_1', $roles, true) && in_array('channel_2', $roles, true));
    }

    /**
     * The stored routing table, merged over the defaults: a language the admin never touched keeps its default list,
     * unknown engines are dropped, and so is one that may not hear customers now (a list of nothing else is the default).
     *
     * @param  array<string, list<string>>  $defaults
     * @return array<string, list<string>>
     */
    public function routes(string $key, array $defaults): array
    {
        $routes = [];
        foreach (self::merge($this->settings->get($key), $defaults) as $language => $list) {
            $heard = array_values(array_filter($list, fn (string $engine): bool => $this->settings->mayHear(SttProviderKey::from($engine))));
            $routes[$language] = $heard !== [] ? $heard : ($defaults[$language] ?? []);
        }

        return $routes;
    }

    /**
     * @param  array<string, list<string>>  $defaults
     * @return array<string, list<string>>
     */
    public static function merge(mixed $stored, array $defaults): array
    {
        $routes = $defaults;
        if (! is_array($stored)) {
            return $routes;
        }
        $exact = [];
        $legacy = [];
        $rank = [];
        foreach ($stored as $raw => $list) {
            $raw = (string) $raw;
            $key = in_array($raw, [self::OTHER, self::AUTO], true) ? $raw : (LanguageChoice::normalize($raw) === null ? null : self::routeKey($raw));
            $clean = is_array($list) ? array_values(array_unique(array_filter(array_map('strval', $list), fn (string $e): bool => SttProviderKey::tryFrom($e) !== null))) : [];
            if ($key === null || $clean === []) {
                continue;
            }
            // A list kept under today's key wins; v1.1 keys only fill a key that has none, and for Urdu the old
            // "Urdu + English" list (what Urdu means now) wins over the old Hindi ones.
            if ($raw === $key) {
                $exact[$key] = $clean;
            } else {
                $score = str_contains($raw, 'ur') || str_contains($raw, 'ar') ? 0 : 1;
                if (! isset($rank[$key]) || $score < $rank[$key]) {
                    $legacy[$key] = $clean;
                    $rank[$key] = $score;
                }
            }
        }

        return array_merge($routes, $legacy, $exact);
    }
}
