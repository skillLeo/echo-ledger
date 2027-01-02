<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\SttProviderKey;
use App\Enums\SttUseCase;
use App\Models\Device;
use App\Models\Setting;
use App\Models\User;
use App\Rules\CertificatePin;
use App\Services\Deletions\RestoredCopy;
use App\Services\Usage\GeminiPrices;
use App\Services\Workspaces\ChangeSwitch;
use App\Stt\Drivers\GeminiDriver;
use App\Stt\GroqPacer;
use App\Stt\KeytermPolicy;
use App\Stt\LanguageRouter;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Non-secret settings with defaults. Values are JSON in the `settings` table; cached per request/job.
 */
final class SettingsRepository
{
    /** @var array<string, mixed> */
    public const DEFAULTS = [
        'retention_days' => 30,
        // Since v2.0 (owner's decision 2026-11-17): how long a deleted recording waits in Trash, 1 to 720 hours; 7 days
        // since STO-A (docs/PLAN_STORAGE.md §1).
        'trash.keep_hours' => 168,
        // Since STO-A: the daily retention run only logs what it would move until an admin turns this off (the owner
        // approves real deletion after the dry-run week).
        'retention.dry_run' => true,
        'provider.live_captions' => 'assemblyai',
        'provider.dictation' => 'assemblyai',
        'provider.final_transcript' => 'assemblyai',
        'provider.voice_note' => 'assemblyai',
        'captions.channels' => 'both',              // both | client_only | off
        'default_language' => null,                 // null = Auto (English, Urdu or Arabic)
        'languages.auto_more' => [],                // More languages Auto may also pick (fr, de, …)
        'languages.auto_fallback' => 'ur',          // what Auto is forced into when it hears a language it may not pick
        // eu | us. Europe also when nothing is stored or the settings cannot be read: the privacy page says so.
        'assemblyai.region' => 'eu',
        'assemblyai.streaming_model' => 'universal-3-6-pro',
        'assemblyai.streaming_mode' => 'min_latency',   // min_latency | balanced | max_accuracy (caption speed)
        'assemblyai.fastest_min_silence_ms' => 80,       // Fastest's min_turn_silence, 50-600 ms
        'assemblyai.fast_english' => false,              // English-only live captions on AssemblyAI-STT-3.7 Realtime
        // New live sessions the AssemblyAI account opens per minute (Free 5, Paid 200 and up; 5 by default since CA-A9,
        // StreamingStarts::ACCOUNT_DEFAULT): starts past it stream from Soniox for apps that speak it, else wait their
        // turn on this server, instead of being refused by the provider (App\Services\Usage\StreamingStarts).
        'assemblyai.streaming_starts_per_minute' => 5,
        'assemblyai.async_models' => ['assemblyai-stt-3-7', 'universal-2'],   // docs, 2026-12-25
        'elevenlabs.base_url' => 'https://api.elevenlabs.io',
        // Whether ElevenLabs may hear customers (mayHear()). Off: nothing of theirs goes there, also with its key saved.
        self::ELEVENLABS_HEARS => false,
        // Changes that start with our own test account: off | test | everyone.
        ChangeSwitch::RIYALS => ChangeSwitch::OFF,
        ChangeSwitch::LIVE_URDU => ChangeSwitch::OFF,
        ChangeSwitch::LIVE_ARABIC => ChangeSwitch::OFF,
        'elevenlabs.model_id' => 'scribe_v2',
        'elevenlabs.realtime_model_id' => 'scribe_v2_realtime',
        'soniox.async_model' => 'stt-async-v6',          // docs: soniox.com/docs/stt/models (2026-12-25)
        // Since v1.9 (L1): the Live Assist relay's host; the apps get wss://<host>/v1/assist. Null: it cannot start.
        'relay.url' => null,
        // Since 1.9.0-q: how Live Assist's live messages travel (App\Services\Assist\AssistTransport): automatic,
        // shared (HTTP mode on this server) or relay (always the relay).
        'assist.connection' => 'relay',   // the owner: the live relay runs only on the VPS (shared hosting: emergency only)
        // Since launch: when the relay asks the answer's backup model too, in ms (App\Services\Assist\HedgeTiming). Null:
        // worked out each hour from the answers' first words; 0: never.
        'assist.hedge_after_ms' => null,
        // Since 1.9.0-g: the relay host's public-key pins (primary and backup), sent while live_assist is on.
        'relay.pins' => [],
        // A fingerprint of the relay secret once the relay signed with it (App\Services\Assist\RelaySecret::signing).
        'relay.secret_seen' => null,
        'live_translate.monthly_usd' => 10.0,           // Live Translate's own monthly cap (warn at 80 %, pause at 100 %)
        'live_translate.game_target' => 'en',
        'live_translate.game_spoken' => ['ar', 'en'],
        'live_translate.game_speed' => 'fastest',       // fastest | balanced | accurate
        'live_translate.watch_target' => 'ur',
        'live_translate.watch_speed' => 'balanced',
        'claude.model' => 'claude-sonnet-5-5',
        'views.short_model' => null,                     // since v1.5: the views model for notes of 3 minutes or less (null = claude.model)           // Show as (Roman Urdu / اردو / English views), plan A3
        'views.default_ur' => 'roman',                   // the view Urdu and mixed calls open in (plan A3)
        'views.default_en' => 'original',                // English calls (the Urdu translation is one tap away)
        'views.default_ar' => 'original',                // Arabic calls
        // Since launch (2.3), the views' own limits (App\Services\Views\TranscriptViews): a workspace's views budget a
        // month (US$, null = none), the longest transcript they are made for (characters), the wait after an edit (s).
        'views.monthly_usd' => 15.0,
        'views.max_chars' => 120_000,
        'views.edit_wait_seconds' => 120,
        'unsure.style' => 'brackets',                   // unsure words in copies and exports: [?word] | word(?) | off (plan A4)
        'unsure.threshold' => 0.5,                      // a word scored below this is unsure
        'unsure.note' => true,                          // the "Note: [?word] = …" line on copies and exports
        'accuracy.double_check' => false,                // a second engine hears the unsure lines again (DoubleCheck)
        'accuracy.double_check_short' => true,           // since v1.5: a second engine hears every note up to 3 minutes
        'arabic.dialect' => null,                         // since v1.5: gulf | egyptian | levantine | msa (a hint)
        'accuracy.double_check_clients' => true,         // since v1.4: always for recordings filed under a client
        'client_ai.monthly_usd' => 5.0,                  // since v1.4: Claude spend of client workspaces per month
        'screens.describe' => true,                      // since v1.5: Claude Haiku reads each screen moment's text and describes it
        'screens.describe_monthly' => null,              // since launch (2.3): screens described per workspace a month; null: no limit
        'groq.model' => 'whisper-large-v3',              // not turbo (docs: console.groq.com/docs/model/whisper-large-v3)
        'groq.plan' => GroqPacer::DEFAULT_PLAN,          // since v1.5: free | developer, the limits Groq requests are paced under
        // Whether Google Gemini may hear customers (mayHear()). Off: nothing of theirs goes there, also with its key saved.
        self::GEMINI_HEARS => false,
        'gemini.model' => GeminiDriver::DEFAULT_MODEL,   // since v1.5 (docs: aistudio.google.com/docs/models, 2026-11-04)
        'audio.ffmpeg_path' => null,                     // null = FFMPEG_PATH, then ~/bin/ffmpeg, then the system one
        'audio.chunk_seconds' => 600,                    // Whisper chunks are cut at pauses, at most this long
        'audio.silence_db' => -40,                       // quieter than this for 0.6 s is a pause
        // Which engine transcribes each language, in order of preference; the first one with a key wins
        // (App\Stt\LanguageRouter). Automatic uses provider.final_transcript / provider.voice_note.
        'routing.final' => LanguageRouter::DEFAULT_FINAL_ROUTES,
        'routing.live' => LanguageRouter::DEFAULT_LIVE_ROUTES,
        // Since v1.5: an Urdu or Auto recording waits this long for its engine before a lower one takes it (EngineWait).
        'routing.urdu_wait_hours' => EngineWait::DEFAULT_HOURS,
        // Since 2.1 (REC-02): a recording in one room goes first to an engine that tells speakers apart (LanguageRouter).
        'routing.in_person_speakers' => true,
        // Since GT-01 (Gulf plan): languages whose recordings use ElevenLabs on every paid plan and the free trial,
        // premium engines or not (Entitlements::opensPremiumFor): ['ar'] for Arabic. Off by default, it costs more than
        // Whisper; Free stays on its engines.
        'routing.open_premium_for' => [],
        'azure.region' => null,
        'azure.endpoint' => null,
        'azure.model' => 'MAI-Transcribe-2',         // MAI-Transcribe-2 | standard
        'whisper.base_url' => null,
        'whisper.chunk_seconds' => 600,
        'whisper.vad' => true,
        'app.pins' => [],                            // SPKI pins ("sha256/<base64>") handed to devices
        'display.timezone' => 'UTC',                 // IANA zone the admin console shows times in
        // Since v1.5: who may make an account on the console's sign-up page (App\Services\Accounts\SignUp).
        'signup.mode' => 'nobody',                   // nobody | anyone | invited
        'signup.turnstile' => true,                  // since v1.6: the anti-bot check, once its keys are saved
        'signup.allowed_domains' => [],              // since v1.6: empty = any domain (throwaway addresses never)
        'signup.per_ip_day' => 5,                    // since v1.6: new accounts a day from one IP address
        'abuse.hours_per_day' => 6,                  // since v1.6: alert the super admin above these hours a day per person
        'usage.alert_usd' => null,                   // since v1.6 (P2.6): the month's budget alert in US$; null = none
        'ai.off' => [],                              // since launch (2.3): the paid features the admin turned off now (AiOff)
        'usage.alert_sent' => null,                  // since v1.6: "YYYY-MM:80,100", the levels already told this month
        'apps.minimum' => null,                      // since v1.6 (P2.7): {"android": "1.6.0", "windows": …, "macos": …}
        'apps.update_message' => null,
        'apps.refuse_older' => false,                // since v1.6: older apps get 426 update_required
        'announcement' => null,                      // since v1.6: {"text", "level": info|warning, "until"}
        'maintenance' => null,                       // since v1.6: {"on": true, "message", "until"}
        'upgrade.payment_instructions' => null,      // since v1.6: shown after "Request upgrade" (System → Plans)
        // Since v1.7: the account customers pay into (Admin → Plans → Payment details); empty = the text above.
        'payment.bank' => null,
        'payment.branch' => null,
        'payment.account_title' => null,
        'payment.account_number' => null,
        'payment.iban' => null,                      // PK + 22 letters and digits, mod-97 checked
        'payment.jazzcash_title' => null,            // since 2.0.0-bw: the JazzCash account's name, as JazzCash shows it
        'payment.jazzcash_number' => null,           // 03 and 9 digits; empty = no JazzCash on the Pay screens
        'payment.note' => null,                      // what to write in the transfer; {reference} = the request's code
        'console.members' => true,                   // since v1.5: members and viewers get the small read-only console
        // Since v1.5: the SMTP server emails go through (the password is in the credential vault, as `mail.password`).
        // No host = the mailer of the server's .env file.
        'mail.host' => null,
        'mail.port' => 587,
        'mail.encryption' => 'tls',                  // tls (STARTTLS) | ssl | none
        'mail.username' => null,
        'mail.from_address' => null,
        // Since v1.8 P6.4: where Contact support writes to; null = contact@<the app's domain> (SupportMessages::address).
        'support.email' => null,
        'mail.from_name' => null,                    // null = the product's name (MailSettings::from), so a rename follows
        // Monthly transcription limit (whole server). Minutes = billable provider minutes (audio minutes × channels).
        'budget.monthly_minutes' => null,            // int >= 1, or null = no minutes limit
        'budget.monthly_usd' => null,                // decimal >= 0.01, or null = no US$ limit
        'markers.tags' => SessionMarkers::DEFAULT_TAGS,  // one-tap bookmark tags
        'vocabulary.keyterms' => [],                   // keyterms for every recording, after the client's
        'vocabulary.replacements' => [],               // text replacements for every final transcript
        'budget.warn_percent' => 80,                 // 1-100
        // Since launch (2.3): the AI features (views, screen descriptions, project AI, Live Assist) stop at this share of
        // the US$ limit, so the rest of the month is kept for transcription (BudgetGuard::aiStopped). 1-100.
        'budget.ai_stop_percent' => 90,
        // Since launch (2.3), live sessions (App\Services\Usage\SttGrants): how many one person may have started whose
        // usage report has not come (1-50), and whether one whose report never comes is counted (since 2.0.0-bx: on, at
        // most 10 minutes, only from apps that report every session, SttGrants::chargesUnreported); since 2.0.0-bx how
        // many one person may start in any hour, on a free plan and a paid one (10-500).
        'streaming.open_grants' => 6,
        'streaming.charge_unreported' => true,
        'streaming.short_grants' => false,
        // Since 2.0.0-ca: whether a key goes only to an app that reports every grant (SttGrants::reportsRequired).
        'streaming.require_reports_all' => false,
        'streaming.grants_per_hour_free' => 20,
        'streaming.grants_per_hour_paid' => 60,
        // How many live streams an engine takes at the same time (App\Services\Usage\EngineRoom): whether they are counted,
        // the number of the account at Soniox (none: no such limit), and how many of them only calls that are on may take.
        'streaming.count_open_streams' => false,
        'streaming.open_streams.assemblyai' => null,
        'streaming.open_streams.soniox' => 70,
        'streaming.open_streams_reserve' => 2,
        // US$ per audio hour per channel; pairs that are missing price 0 (provider list prices, 2026-10).
        'budget.prices' => [
            'assemblyai' => ['live_captions' => 0.45, 'dictation' => 0.45, 'final_transcript' => 0.26, 'voice_note' => 0.26],
            // https://elevenlabs.io/pricing/api, read on 25 Dec 2026: a recording US$0.20, live 0.22, word hints 0.05 more. A
            // saved table moves too (migration 2027_02_12).
            'elevenlabs' => ['live_captions' => 0.27, 'dictation' => 0.27, 'final_transcript' => 0.25, 'voice_note' => 0.25],
            // Since 24 Dec 2026: Azure's MAI-Transcribe-2 price (US$0.54 an hour, Microsoft's retail price, a promotion until
            // 31 Dec 2026; what it costs after that was not published). A stored 0.10 moves too (migration 2027_02_06).
            'azure_mai' => ['final_transcript' => 0.54, 'voice_note' => 0.54],
            // Live captions and dictation (since CA-A9, the fallback past AssemblyAI's new sessions a minute): Soniox's
            // real-time price.
            'soniox' => ['live_captions' => 0.12, 'dictation' => 0.12, 'final_transcript' => 0.10, 'voice_note' => 0.10, 'game_translate' => 0.18, 'watch_translate' => 0.18],
            'groq' => ['final_transcript' => 0.111, 'voice_note' => 0.111],
            // Since v1.5: the audio input of Gemini 3.1 Pro. While this is not changed, each Gemini model is counted at
            // Google's own price for its tokens and the day (App\Services\Usage\GeminiPrices).
            'gemini' => ['final_transcript' => 0.23, 'voice_note' => 0.23],
        ],
    ];

    /** @var array<string, mixed>|null */
    private ?array $cache = null;

    /** Whether the database is a restored backup whose deletions wait to be applied; read with the settings. */
    private bool $restored = false;

    public function get(string $key, mixed $default = null): mixed
    {
        $all = $this->all();

        return array_key_exists($key, $all) ? $all[$key] : $default;
    }

    /** @return array<string, mixed> */
    public function all(): array
    {
        if ($this->cache !== null) {
            return $this->cache;
        }

        $stored = [];
        $this->restored = false;
        try {
            [$settings, $this->restored] = self::tables();
            if ($settings) {
                $stored = Setting::query()->pluck('value', 'key')->all();
            }
        } catch (Throwable) {
            // During install/migrations the table may not exist yet; defaults apply.
        }

        return $this->cache = array_merge(self::DEFAULTS, $stored);
    }

    /**
     * Whether this database came out of a backup and its deletions were not applied yet (Deletions\RestoredCopy): the
     * site is closed then (Deletions\ClosedAfterRestore). Every request asks before anything else, so the answer comes
     * with the settings and costs no query of its own.
     */
    public function restoredCopy(): bool
    {
        $this->all();

        return $this->restored;
    }

    /** @return array{0: bool, 1: bool} whether the settings' table and the mark of a restored copy are there, in one query */
    private static function tables(): array
    {
        $database = DB::connection();
        $named = $database->getDriverName() === 'sqlite' ? "sqlite_master where type = 'table' and name = ?"
            : 'information_schema.tables where table_schema = database() and table_name = ?';
        $prefix = $database->getTablePrefix();
        $found = $database->selectOne("select (select count(*) from {$named}) as settings, (select count(*) from {$named}) as restored",
            [$prefix.(new Setting)->getTable(), $prefix.RestoredCopy::TABLE]);

        return [(int) $found->settings > 0, (int) $found->restored > 0];
    }

    public function set(string $key, mixed $value): void
    {
        Setting::query()->updateOrCreate(['key' => $key], ['value' => $value]);
        $this->cache = null;
    }

    /** @param array<string, mixed> $values */
    public function setMany(array $values): void
    {
        foreach ($values as $key => $value) {
            Setting::query()->updateOrCreate(['key' => $key], ['value' => $value]);
        }
        $this->cache = null;
    }

    public function retentionDays(): int
    {
        $days = $this->get('retention_days', 30);

        return is_scalar($days) ? max(1, min(365, (int) $days)) : 30;
    }

    /** Whether the daily retention run only logs what it would move (STO-A; on until an admin turns it off). */
    public function retentionDryRun(): bool
    {
        return $this->get('retention.dry_run', true) !== false;
    }

    /** Hours a deleted recording can be restored from Trash (Admin › Settings › Storage), 1 to 720; 168 (7 days) by default since STO-A. */
    public function trashKeepHours(): int
    {
        $hours = $this->get('trash.keep_hours', self::TRASH_HOURS_DEFAULT);

        return is_numeric($hours) ? max(self::TRASH_HOURS_MIN, min(self::TRASH_HOURS_MAX, (int) $hours)) : self::TRASH_HOURS_DEFAULT;
    }

    public const TRASH_HOURS_DEFAULT = 168;

    public const TRASH_HOURS_MIN = 1;

    public const TRASH_HOURS_MAX = 720;

    /** The one switch for ElevenLabs, off unless somebody with the settings turns it on. */
    public const ELEVENLABS_HEARS = 'elevenlabs.hears_customers';

    /** The one switch for Google Gemini, off unless somebody with the settings turns it on: the privacy page does not name Google. */
    public const GEMINI_HEARS = 'gemini.hears_customers';

    /** Whether [$engine] may hear what customers say: ElevenLabs and Gemini only while their switch is on, every other engine always. */
    public function mayHear(SttProviderKey $engine): bool
    {
        return match ($engine) {
            SttProviderKey::ElevenLabs => $this->get(self::ELEVENLABS_HEARS) === true,
            SttProviderKey::Gemini => $this->get(self::GEMINI_HEARS) === true,
            default => true,
        };
    }

    public function providerFor(SttUseCase $useCase): SttProviderKey
    {
        $engine = self::engine($useCase, $this->get('provider.'.$useCase->value));

        return $this->mayHear($engine) ? $engine : SttProviderKey::AssemblyAi;
    }

    /** What [$value], stored for $useCase, means: AssemblyAI for none, and for ElevenLabs stored for live captions or dictation (recordings only, as its driver says). */
    public static function engine(SttUseCase $useCase, mixed $value): SttProviderKey
    {
        $key = is_string($value) ? SttProviderKey::tryFrom($value) : null;

        return $key === null || ($key === SttProviderKey::ElevenLabs && $useCase->isStreaming()) ? SttProviderKey::AssemblyAi : $key;
    }

    /** The site's IANA time zone (Settings): month limits and other shared periods count in it; UTC for anything unrecognised. */
    public function displayTimezone(): string
    {
        $zone = $this->get('display.timezone', 'UTC');

        return is_string($zone) && self::isTimezone($zone) ? $zone : 'UTC';
    }

    /** The zone [$user] reads times in: their own (their browser's, or chosen in Settings › Profile), else the site's. */
    public function timezoneFor(?User $user): string
    {
        $zone = $user?->timezone;

        return is_string($zone) && self::isTimezone($zone) ? $zone : $this->displayTimezone();
    }

    /** The zone the console shows times in: the signed-in person's (timezoneFor), else the site's. */
    public function consoleTimezone(): string
    {
        $user = auth('web')->user();

        return $this->timezoneFor($user instanceof User ? $user : null);
    }

    /**
     * The zone of the person this request is for, signed in to the console, an app (its device's person) or an AI app
     * (the route's guard), else the site's: the zone exports and PDFs print their times in, named.
     */
    public function requestTimezone(): string
    {
        $asker = auth()->user();

        return $this->timezoneFor(match (true) {
            $asker instanceof User => $asker,
            $asker instanceof Device => $asker->user,
            default => null,
        });
    }

    /** Whether [$zone] is an IANA zone name PHP knows (DateTimeZone::listIdentifiers()), the only names a person may keep. */
    public static function isTimezone(string $zone): bool
    {
        static $zones = null;
        $zones ??= array_flip(\DateTimeZone::listIdentifiers());

        return isset($zones[$zone]);
    }

    public function captionChannels(): string
    {
        $value = $this->get('captions.channels', 'both');

        return is_string($value) && in_array($value, ['both', 'client_only', 'off'], true) ? $value : 'both';
    }

    /** @return list<string> */
    public function pins(): array
    {
        $pins = $this->get('app.pins', []);

        // A malformed stored pin would make every pinned connection fail on the devices: hand out only valid ones.
        return is_array($pins) ? array_values(array_filter($pins, CertificatePin::isValid(...))) : [];
    }

    /**
     * The Live Assist relay host's pins (since 1.9.0-g), only valid ones, as pins().
     *
     * @return list<string>
     */
    public function relayPins(): array
    {
        $pins = $this->get('relay.pins', []);

        return is_array($pins) ? array_values(array_filter($pins, CertificatePin::isValid(...))) : [];
    }

    /** Monthly limit in billable provider minutes (audio minutes × channels), or null when none is set. */
    public function monthlyMinutesLimit(): ?int
    {
        $value = $this->get('budget.monthly_minutes');
        if (is_float($value) && floor($value) === $value) {
            $value = (int) $value;
        }

        return is_int($value) && $value >= 1 ? $value : null;
    }

    /** Monthly limit in US dollars, or null when none is set. Stored JSON turns 50.0 into 50, so ints count too. */
    public function monthlyUsdLimit(): ?float
    {
        $value = $this->get('budget.monthly_usd');

        return (is_int($value) || is_float($value)) && $value >= 0.01 ? (float) $value : null;
    }

    /**
     * The bookmark tags offered during a call (docs/API.md config `markers.tags`).
     *
     * @return list<string>
     */
    public function markerTags(): array
    {
        return SessionMarkers::presets($this->get('markers.tags', SessionMarkers::DEFAULT_TAGS));
    }

    /**
     * Keyterms that apply to every recording (the client's come first).
     *
     * @return list<string>
     */
    public function globalKeyterms(): array
    {
        return KeytermPolicy::sanitize((array) $this->get('vocabulary.keyterms', []));
    }

    /**
     * Text replacements for every final transcript.
     *
     * @return list<array{from: string, to: string, match_case: bool, whole_word: bool}>
     */
    public function globalReplacements(): array
    {
        return TextReplacements::rules($this->get('vocabulary.replacements', []));
    }

    /** Share of a limit (1-100 %) at which devices and the console start warning; 80 unless set. */
    public function warnPercent(): int
    {
        $value = $this->get('budget.warn_percent', 80);

        return is_int($value) && $value >= 1 && $value <= 100 ? $value : 80;
    }

    /** The share of the monthly US$ limit the AI features stop at (since launch, 2.3): 1-100, 90 when not set. */
    public function aiStopPercent(): int
    {
        $value = $this->get('budget.ai_stop_percent', 90);
        if (is_float($value) && floor($value) === $value) {
            $value = (int) $value;
        }

        return is_int($value) && $value >= 1 && $value <= 100 ? $value : 90;
    }

    /**
     * US$ per audio hour per channel for a provider and use case: the price table's (enteredPrice), and for Gemini, while
     * its price there is the default, what an hour costs today on the model in use (GeminiPrices).
     */
    public function priceFor(SttProviderKey $provider, SttUseCase $useCase): float
    {
        $entered = $this->enteredPrice($provider, $useCase);

        return $provider === SttProviderKey::Gemini && GeminiPrices::follows($entered)
            ? GeminiPrices::hour(GeminiDriver::modelOr($this->get('gemini.model', GeminiDriver::DEFAULT_MODEL)))
            : $entered;
    }

    /**
     * The price that puts the engines for a clip in order, the cheapest first: the price table's. Not priceFor(), by which
     * Gemini costs more than ElevenLabs: ElevenLabs may train on what it hears until that is switched off in its account,
     * and nothing here says that it is. Until then it hears no more clips than it did.
     */
    public function orderPrice(SttProviderKey $provider, SttUseCase $useCase): float
    {
        return $this->enteredPrice($provider, $useCase);
    }

    /**
     * US$ per audio hour per channel as the console price table holds it. A stored value that is not a number, or is
     * negative, falls back to the default; a pair the default table does not list costs 0.
     */
    public function enteredPrice(SttProviderKey $provider, SttUseCase $useCase): float
    {
        $stored = $this->get('budget.prices');
        $value = is_array($stored) && is_array($stored[$provider->value] ?? null) ? ($stored[$provider->value][$useCase->value] ?? null) : null;
        if ((is_int($value) || is_float($value)) && $value >= 0) {
            return (float) $value;
        }

        $defaults = self::DEFAULTS['budget.prices'];

        return (float) ($defaults[$provider->value][$useCase->value] ?? 0.0);
    }

    public function flush(): void
    {
        $this->cache = null;
    }
}
