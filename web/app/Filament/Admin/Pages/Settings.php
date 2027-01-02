<?php

declare(strict_types=1);

namespace App\Filament\Admin\Pages;

use App\Enums\SttProviderKey;
use App\Enums\SttUseCase;
use App\Filament\Admin\AiRestBanner;
use App\Filament\Admin\SttRefusalBanner;
use App\Filament\Concerns\AsksBeforeLeavingEurope;
use App\Filament\Pages\Security;
use App\Filament\Resources\Devices\DeviceResource;
use App\Filament\Support\ConfirmItsYou;
use App\Filament\Support\Notice as Notification;
use App\Filament\Support\NoticeTargets;
use App\Filament\Support\StaffDownload;
use App\Mail\MailServerChangedMail;
use App\Mail\TestMail;
use App\Models\User;
use App\Rules\CertificatePin;
use App\Rules\ProviderEndpoint;
use App\Services\Accounts\WebProof;
use App\Services\ActivityFeed;
use App\Services\Assist\AssistTransport;
use App\Services\Assist\HedgeTiming;
use App\Services\Assist\RelayHealth;
use App\Services\Assist\RelayToken;
use App\Services\AuditLog;
use App\Services\CredentialVault;
use App\Services\EngineWait;
use App\Services\Entitlements\UnusualUsage;
use App\Services\Health\MailWatch;
use App\Services\Help\SupportMessages;
use App\Services\MailSettings;
use App\Services\NumberChecks;
use App\Services\RetentionPolicy;
use App\Services\Screens\ScreenDescriptions;
use App\Services\SessionMarkers;
use App\Services\SettingsRepository;
use App\Services\SettingsSearch;
use App\Services\SettingsTransfer;
use App\Services\Staff\StaffAccess;
use App\Services\TextReplacements;
use App\Services\Usage\AiOff;
use App\Services\Usage\EngineRoom;
use App\Services\Usage\LiveTokenAnswers;
use App\Services\Usage\StreamingStarts;
use App\Services\Usage\SttGrants;
use App\Services\Views\TranscriptViews;
use App\Services\Workspaces\ChangeSwitch;
use App\Services\Workspaces\CurrentWorkspace;
use App\Services\Workspaces\PlanLimits;
use App\Services\Workspaces\TestWorkspaces;
use App\Stt\DialectHint;
use App\Stt\Drivers\AssemblyAiDriver;
use App\Stt\Drivers\GeminiDriver;
use App\Stt\EngineNames;
use App\Stt\GroqPacer;
use App\Stt\KeytermPolicy;
use App\Stt\LanguageChoice;
use App\Stt\LanguageRouter;
use App\Stt\ProviderEndpoints;
use App\Stt\SonioxFirst;
use App\Support\Brand;
use App\Support\Limits;
use App\Support\SonioxFirstOnSite;
use App\Support\UnsureMarkers;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Throwable;
use UnitEnum;

/**
 * Non-secret settings, grouped like the desktop app and the phone (plan B19): General, Recording, Captions, Dictation,
 * Privacy & security, Devices, Storage and About. A search box finds a setting by name or keyword; the settings can be
 * exported to, and imported from, a JSON file (never the API credentials).
 *
 * @property-read Schema $form
 */
class Settings extends Page
{
    use AsksBeforeLeavingEurope;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCog6Tooth;

    protected static string|BackedEnum|null $activeNavigationIcon = Heroicon::Cog6Tooth;

    protected static string|UnitEnum|null $navigationGroup = 'System';

    protected static ?int $navigationSort = 2;

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    /** The open group (a key of SettingsSearch::GROUPS); a search jumps to the first group with a match. */
    public string $activeTab = 'general';

    /** A test mail went out with values of the page that are not saved: the page says so until they are (sendTestEmail()). */
    public bool $testedNotSaved = false;

    public static function canAccess(): bool
    {
        return StaffAccess::can('settings.manage');
    }

    /** Languages Live Translate hears and writes (the phone offers the same list). */
    private const LIVE_TRANSLATE_LANGUAGES = [
        'en' => 'English', 'ur' => 'Urdu', 'ar' => 'Arabic', 'hi' => 'Hindi', 'fa' => 'Persian', 'tr' => 'Turkish',
        'ru' => 'Russian', 'es' => 'Spanish', 'fr' => 'French', 'de' => 'German', 'pt' => 'Portuguese', 'id' => 'Indonesian',
    ];

    private const LIVE_TRANSLATE_SPEEDS = ['fastest' => 'Fastest', 'balanced' => 'Balanced', 'accurate' => 'Accurate'];

    /** The Claude models offered for Show as. */
    private const CLAUDE_MODELS = [
        'claude-opus-5-5' => 'Claude Opus 5.5 (best)',
        'claude-sonnet-5-5' => 'Claude Sonnet 5.5 (cheaper)',
        'claude-haiku-5-5' => 'Claude Haiku 5.5 (cheapest)',
    ];

    public function mount(SettingsRepository $settings): void
    {
        $this->form->fill([...self::formState($settings->all()), ...self::planState()]);
        // A link can open a group: ?tab=email, from the red line about the mail.
        $tab = request()->query('tab');
        if (is_string($tab) && isset(SettingsSearch::GROUPS[$tab])) {
            $this->activeTab = $tab;
        }
    }

    /**
     * The form values for a set of settings (the stored ones, or the stored ones with an import on top).
     *
     * @param  array<string, mixed>  $all
     * @return array<string, mixed>
     */
    public static function formState(array $all): array
    {
        $zone = $all['display.timezone'] ?? 'UTC';

        return [
            'retention_days' => $all['retention_days'],
            'trash_keep_hours' => (int) ($all['trash.keep_hours'] ?? SettingsRepository::TRASH_HOURS_DEFAULT),
            'retention_dry_run' => ($all['retention.dry_run'] ?? true) !== false,
            'retention_preset' => in_array((int) $all['retention_days'], RetentionPolicy::PRESETS, true) ? (string) $all['retention_days'] : 'custom',
            'provider_live_captions' => SettingsRepository::engine(SttUseCase::LiveCaptions, $all['provider.live_captions'])->value,
            'provider_dictation' => SettingsRepository::engine(SttUseCase::Dictation, $all['provider.dictation'])->value,
            'provider_final_transcript' => $all['provider.final_transcript'],
            'provider_voice_note' => $all['provider.voice_note'],
            ...self::routingFormState($all['routing.final'] ?? null),
            'urdu_wait_hours' => EngineWait::clampHours($all['routing.urdu_wait_hours'] ?? null),
            'in_person_speakers' => ($all['routing.in_person_speakers'] ?? true) !== false,
            'arabic_premium' => in_array('ar', self::openPremiumLanguages($all), true),
            'captions_channels' => $all['captions.channels'],
            'default_language' => LanguageChoice::normalize($all['default_language']) ?? '',
            'languages_auto_more' => array_values(array_intersect(array_keys(LanguageChoice::MORE), (array) ($all['languages.auto_more'] ?? []))),
            'languages_auto_fallback' => LanguageChoice::fallback(),
            'double_check' => (bool) ($all['accuracy.double_check'] ?? false),
            'double_check_clients' => (bool) ($all['accuracy.double_check_clients'] ?? true),
            'double_check_short' => (bool) ($all['accuracy.double_check_short'] ?? true),
            'arabic_dialect' => is_string($all['arabic.dialect'] ?? null) ? $all['arabic.dialect'] : null,
            'client_ai_monthly_usd' => (float) ($all['client_ai.monthly_usd'] ?? 5.0),
            'claude_model' => (string) ($all['claude.model'] ?? 'claude-sonnet-5-5'),
            'views_short_model' => is_string($all['views.short_model'] ?? null) ? $all['views.short_model'] : null,
            'views_monthly_usd' => array_key_exists('views.monthly_usd', $all)
                ? (is_numeric($all['views.monthly_usd']) && (float) $all['views.monthly_usd'] > 0 ? (float) $all['views.monthly_usd'] : null)
                : TranscriptViews::DEFAULT_MONTHLY_USD,
            'views_max_chars' => is_numeric($all['views.max_chars'] ?? null) && (int) $all['views.max_chars'] >= 1000 ? (int) $all['views.max_chars'] : TranscriptViews::DEFAULT_MAX_CHARS,
            'views_edit_wait_seconds' => is_numeric($all['views.edit_wait_seconds'] ?? null)
                ? max(0, min(TranscriptViews::MAX_EDIT_WAIT_SECONDS, (int) $all['views.edit_wait_seconds'])) : TranscriptViews::DEFAULT_EDIT_WAIT_SECONDS,
            'screens_describe' => (bool) ($all['screens.describe'] ?? true),
            'screens_describe_monthly' => is_numeric($all[ScreenDescriptions::MONTHLY_SETTING] ?? null) && (int) $all[ScreenDescriptions::MONTHLY_SETTING] > 0
                ? (int) $all[ScreenDescriptions::MONTHLY_SETTING] : null,
            'live_translate_game_target' => (string) ($all['live_translate.game_target'] ?? 'en'),
            'live_translate_game_spoken' => array_values(array_intersect(array_keys(self::LIVE_TRANSLATE_LANGUAGES), (array) ($all['live_translate.game_spoken'] ?? ['ar', 'en']))),
            'live_translate_game_speed' => (string) ($all['live_translate.game_speed'] ?? 'fastest'),
            'live_translate_monthly_usd' => $all['live_translate.monthly_usd'] ?? 10.0,
            'live_translate_watch_target' => (string) ($all['live_translate.watch_target'] ?? 'ur'),
            'live_translate_watch_speed' => (string) ($all['live_translate.watch_speed'] ?? 'balanced'),
            'views_default_ur' => (string) ($all['views.default_ur'] ?? 'roman'),
            'views_default_en' => (string) ($all['views.default_en'] ?? 'original'),
            'views_default_ar' => (string) ($all['views.default_ar'] ?? 'original'),
            'unsure_style' => (string) ($all['unsure.style'] ?? 'brackets'),
            'unsure_threshold' => (float) ($all['unsure.threshold'] ?? 0.5),
            'unsure_note' => (bool) ($all['unsure.note'] ?? true),
            'vocabulary_keyterms' => KeytermPolicy::sanitize((array) ($all['vocabulary.keyterms'] ?? [])),
            'vocabulary_replacements' => TextReplacements::rules($all['vocabulary.replacements'] ?? []),
            'display_timezone' => is_string($zone) && in_array($zone, timezone_identifiers_list(), true) ? $zone : 'UTC',
            'abuse_hours_per_day' => app(UnusualUsage::class)->hoursPerDay(),
            'console_members' => (bool) ($all['console.members'] ?? true),
            'mail_host' => $all['mail.host'] ?? null,
            'mail_port' => (int) ($all['mail.port'] ?? 587) ?: 587,
            'mail_encryption' => isset(MailSettings::ENCRYPTIONS[$all['mail.encryption'] ?? '']) ? $all['mail.encryption'] : 'tls',
            'mail_username' => $all['mail.username'] ?? null,
            'mail_from_address' => $all['mail.from_address'] ?? null,
            // Only a name saved here (the product's name is the placeholder), so saving the form never stores it.
            'mail_from_name' => $all['mail.from_name'] ?? null,
            'support_email' => $all['support.email'] ?? null,
            'marker_tags' => SessionMarkers::presets($all['markers.tags'] ?? SessionMarkers::DEFAULT_TAGS),
            'assemblyai_region' => $all['assemblyai.region'],
            'assemblyai_streaming_model' => AssemblyAiDriver::storedStreamingModel($all['assemblyai.streaming_model'] ?? null),
            'assemblyai_fast_english' => (bool) ($all['assemblyai.fast_english'] ?? false),
            'assemblyai_streaming_mode' => $all['assemblyai.streaming_mode'],
            'assemblyai_fastest_min_silence_ms' => AssemblyAiDriver::fastestMinSilence($all['assemblyai.fastest_min_silence_ms'] ?? null),
            'assemblyai_async_models' => EngineNames::currentList($all['assemblyai.async_models']),
            'assemblyai_streaming_starts_per_minute' => StreamingStarts::limitFrom($all[StreamingStarts::SETTING] ?? null),
            'groq_plan' => isset(GroqPacer::PLANS[$all['groq.plan'] ?? '']) ? $all['groq.plan'] : GroqPacer::DEFAULT_PLAN,
            'gemini_hears' => app(SettingsRepository::class)->mayHear(SttProviderKey::Gemini),
            'gemini_model' => GeminiDriver::modelOr($all['gemini.model'] ?? null),
            ...collect(ChangeSwitch::CHANGES)->mapWithKeys(fn (array $row, string $change): array => [ChangeSwitch::field($change) => ChangeSwitch::choice($all[$change] ?? null)])->all(),
            'elevenlabs_hears' => app(SettingsRepository::class)->mayHear(SttProviderKey::ElevenLabs),
            'elevenlabs_base_url' => $all['elevenlabs.base_url'],
            'elevenlabs_model_id' => $all['elevenlabs.model_id'],
            'azure_region' => $all['azure.region'],
            'azure_endpoint' => $all['azure.endpoint'],
            'azure_model' => $all['azure.model'],
            'whisper_base_url' => $all['whisper.base_url'],
            'whisper_chunk_seconds' => $all['whisper.chunk_seconds'],
            'whisper_vad' => (bool) $all['whisper.vad'],
            'app_pins' => $all['app.pins'],
            'assist_connection' => isset(AssistTransport::CHOICES[$all['assist.connection'] ?? '']) ? $all['assist.connection'] : AssistTransport::DEFAULT,
            'relay_url' => is_string($all['relay.url'] ?? null) ? $all['relay.url'] : null,
            'hedge_after_ms' => app(HedgeTiming::class)->override(),
            ...self::budgetFormState($all),
        ];
    }

    /**
     * One price input per (provider, use case) pair of the default table: field name => [provider, use case, label].
     *
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function priceFields(): array
    {
        $providers = ['assemblyai' => 'AssemblyAI', 'elevenlabs' => 'ElevenLabs', 'azure_mai' => 'Azure MAI', 'soniox' => 'Soniox', 'groq' => 'Groq Whisper', 'gemini' => 'Gemini'];
        $useCases = ['live_captions' => 'Live captions', 'dictation' => 'Dictation', 'final_transcript' => 'Final transcript', 'voice_note' => 'Voice notes', 'game_translate' => 'Game translate', 'watch_translate' => 'Watch translate'];
        $fields = [];
        foreach (SettingsRepository::DEFAULTS['budget.prices'] as $provider => $pairs) {
            foreach (array_keys($pairs) as $useCase) {
                $fields["price__{$provider}__{$useCase}"] = [$provider, $useCase, $providers[$provider].' · '.$useCases[$useCase]];
            }
        }

        return $fields;
    }

    /**
     * Form state for the monthly limit section; stored values that are not usable fall back to the defaults.
     *
     * @param  array<string, mixed>  $all
     * @return array<string, mixed>
     */
    private static function budgetFormState(array $all): array
    {
        $minutes = $all['budget.monthly_minutes'] ?? null;
        $usd = $all['budget.monthly_usd'] ?? null;
        $warn = $all['budget.warn_percent'] ?? null;
        $aiStop = $all['budget.ai_stop_percent'] ?? null;
        $state = [
            'monthly_minutes' => is_int($minutes) && $minutes >= 1 ? $minutes : null,
            'monthly_usd' => (is_int($usd) || is_float($usd)) && $usd >= 0.01 ? $usd : null,
            'warn_percent' => is_int($warn) && $warn >= 1 && $warn <= 100 ? $warn : 80,
            'ai_stop_percent' => is_int($aiStop) && $aiStop >= 1 && $aiStop <= 100 ? $aiStop : 90,
            'open_live_sessions' => is_numeric($all[SttGrants::SETTING] ?? null)
                ? max(SttGrants::MIN_OPEN, min(SttGrants::MAX_OPEN, (int) $all[SttGrants::SETTING])) : SttGrants::DEFAULT_OPEN,
            'charge_unreported' => (bool) ($all[SttGrants::CHARGE_SETTING] ?? true),
            'short_grants' => (bool) ($all[SttGrants::SHORT_SETTING] ?? false),
            'require_reports_all' => (bool) ($all[SttGrants::REPORTS_SETTING] ?? false),
            'grants_per_hour_free' => self::perHourValue($all[SttGrants::HOUR_SETTING_FREE] ?? null, SttGrants::DEFAULT_HOUR_FREE),
            'grants_per_hour_paid' => self::perHourValue($all[SttGrants::HOUR_SETTING_PAID] ?? null, SttGrants::DEFAULT_HOUR_PAID),
            'count_open_streams' => (bool) ($all[EngineRoom::SETTING] ?? false),
            'open_streams_assemblyai' => EngineRoom::whole($all[EngineRoom::setting('assemblyai')] ?? null, EngineRoom::MIN),
            'open_streams_soniox' => EngineRoom::whole($all[EngineRoom::setting('soniox')] ?? null, EngineRoom::MIN) ?? EngineRoom::DEFAULTS['soniox'],
            'open_streams_reserve' => EngineRoom::whole($all[EngineRoom::RESERVE_SETTING] ?? null, 0) ?? EngineRoom::DEFAULT_RESERVE,
            'ai_off' => AiOff::off(),
        ];
        $stored = is_array($all['budget.prices'] ?? null) ? $all['budget.prices'] : [];
        foreach (self::priceFields() as $field => [$provider, $useCase]) {
            $value = is_array($stored[$provider] ?? null) ? ($stored[$provider][$useCase] ?? null) : null;
            $state[$field] = (is_int($value) || is_float($value)) && $value >= 0 && $value <= 100
                ? $value
                : SettingsRepository::DEFAULTS['budget.prices'][$provider][$useCase];
        }

        return $state;
    }

    /** A settings section that hides itself when the search box has words that it does not match. */
    private function section(string $id): Section
    {
        return Section::make(SettingsSearch::SECTIONS[$id][1])
            ->extraAttributes(
                fn (Get $get): array => SettingsSearch::matches($get('settings_search'), $id) ? [] : ['hidden' => true, 'style' => 'display: none'],
                merge: true,
            );
    }

    /** @param  list<Section|Callout>  $sections */
    private function tab(string $group, array $sections): Tab
    {
        return Tab::make(SettingsSearch::GROUPS[$group])
            ->badge(fn (Get $get): ?int => SettingsSearch::count($get('settings_search'), $group) ?: null)
            ->schema($sections);
    }

    public function form(Schema $schema): Schema
    {
        $streaming = [
            SttProviderKey::AssemblyAi->value => SttProviderKey::AssemblyAi->getLabel(),
            SttProviderKey::AzureMai->value => SttProviderKey::AzureMai->getLabel(),
        ];
        $final = SttProviderKey::class;

        return $schema->statePath('data')->components([
            TextInput::make('settings_search')->hiddenLabel()->placeholder('Search settings')
                ->prefixIcon(Heroicon::OutlinedMagnifyingGlass)->extraInputAttributes(['aria-label' => 'Search settings'])
                ->live(debounce: 250)->dehydrated(false)
                ->afterStateUpdated(function (?string $state): void {
                    $group = SettingsSearch::firstGroup($state);
                    if ($group !== null) {
                        $this->activeTab = $group;
                    }
                }),
            Tabs::make('Settings')->livewireProperty('activeTab')->tabs([
                'general' => $this->tab('general', [
                    $this->section('language')->columns(2)->schema([
                        Select::make('default_language')->label('Default language')->options(LanguageChoice::selectOptions())->selectablePlaceholder(false)
                            ->helperText('Auto picks English, Urdu or Arabic. Urdu and Arabic always allow English words inside. A project or recording can choose its own.'),
                        CheckboxList::make('languages_auto_more')->label('Auto may also pick')->options(LanguageChoice::MORE)->columns(4)
                            ->helperText('English, Urdu and Arabic are always detected. Tick a language only if your calls use it.'),
                        Select::make('languages_auto_fallback')->label('When Auto hears another language, use')
                            ->options(array_diff_key(LanguageChoice::OFFERED, ['' => true]))->selectablePlaceholder(false)
                            ->helperText('The recording is transcribed again in this language (Hindi is always read as Urdu).'),
                        Select::make('display_timezone')->label('Time zone')
                            ->options(array_combine(timezone_identifiers_list(), timezone_identifiers_list()))
                            ->searchable()->required()
                            ->helperText('The site\'s zone: people who have not set their own (Settings → Profile) see times in it, in 12-hour AM/PM format, and plan months count in it. Recordings are stored in UTC.'),
                    ]),
                    $this->section('vocabulary')
                        ->description('Words the engines should know, and corrections made to every new final transcript. Each project can add its own on its page.')
                        ->schema([
                            TagsInput::make('vocabulary_keyterms')->label('Keyterms for every recording')
                                ->placeholder('Add a name, product or term')
                                ->helperText('Up to 200 terms of at most 50 characters and 5 words. The project’s own keyterms come first; each engine takes as many as it accepts.'
                                    .(NumberChecks::on() ? ' Numbers are never suggested to an engine: of “Studio 54” it gets “Studio”.' : ''))
                                ->nestedRecursiveRules(['string', 'max:50', fn () => function (string $attribute, mixed $value, \Closure $fail): void {
                                    if (($message = KeytermPolicy::validate((string) $value)) !== null) {
                                        $fail($message);
                                    }
                                }])
                                ->rules(['array', 'max:200']),
                            Repeater::make('vocabulary_replacements')->label('Always write')
                                ->schema([
                                    TextInput::make('from')->label('When the transcript says')->required()->maxLength(TextReplacements::MAX_CHARS),
                                    TextInput::make('to')->label('Write instead')->maxLength(TextReplacements::MAX_CHARS),
                                    Toggle::make('whole_word')->label('Whole words only')->default(true)->inline(false),
                                    Toggle::make('match_case')->label('Match case')->inline(false),
                                ])
                                ->columns(4)->defaultItems(0)->maxItems(TextReplacements::MAX_RULES)->addActionLabel('Add a correction')
                                ->helperText('Applied to every new final transcript; the original stays in the transcript history and can be restored.'),
                            ...self::changeFields(array_values(array_diff(array_keys(ChangeSwitch::CHANGES), ChangeSwitch::LIVE))),
                        ]),
                    $this->section('assist_connection')
                        ->description('How the apps reach Call Assistant during a call. A dedicated relay runs on a VPS (its secret and certificate pins are on API Credentials). Shared hosting (emergency only) needs nothing more. Each session keeps the connection it started with.')
                        ->columns(2)->schema([
                            Select::make('assist_connection')->label('Call Assistant connection')->options(AssistTransport::CHOICES)->selectablePlaceholder(false)->required()->live()
                                ->helperText(fn (Get $get): string => $get('assist_connection') === AssistTransport::SHARED ? AssistTransport::SHARED_HELP
                                    : 'Dedicated relay (the default) always uses the relay on the VPS and says so when it is down, so the apps can try again. Automatic does the same whenever a relay is set up, and uses this server only while none is. Shared hosting is for emergencies only.'),
                            TextInput::make('relay_url')->label('Relay address')->placeholder('relay.example.com')->maxLength(253)
                                ->rule(fn () => function (string $attribute, mixed $value, \Closure $fail): void {
                                    if (filled($value) && RelayToken::url((string) $value) === null) {
                                        $fail('Enter the relay\'s host name, such as relay.example.com.');
                                    }
                                })
                                ->helperText(fn (?string $state): string => RelayToken::url($state) !== null
                                    ? 'The apps connect to '.RelayToken::url($state).'. Empty: no relay.'
                                    : 'The relay\'s host name; the apps connect to wss://<host>/v1/assist. Empty: no relay.'),
                            TextInput::make('hedge_after_ms')->label('Ask the backup model after (ms)')->integer()->minValue(0)->maxValue(HedgeTiming::OVERRIDE_MAX_MS)
                                ->placeholder('Automatic')
                                ->helperText('When the answer model has said nothing after this long, the backup model is asked too and the first to answer is used; both are paid for. Empty: worked out each hour so about 1 answer in 20 asks both (800 to 2,200 ms; 1,200 until 200 answers are counted). 0: never. Call Assistant stats shows the value in use.'),
                            Actions::make([
                                Action::make('checkRelay')->label('Check relay')->icon(Heroicon::OutlinedSignal)->action(fn () => $this->checkRelay()),
                            ])->columnSpanFull(),
                        ]),
                ]),
                'recording' => $this->tab('recording', [
                    $this->section('engine')->description('Accuracy first. Keys live on API Credentials. ElevenLabs and Google Gemini work only while they may hear customers (their sections below); until then AssemblyAI takes their place.')->columns(2)->schema([
                        Select::make('provider_final_transcript')->label(SttUseCase::FinalTranscript->getLabel())->options($final)->required(),
                        Select::make('provider_voice_note')->label(SttUseCase::VoiceNote->getLabel())->options($final)->required(),
                    ]),
                    $this->section('routing')
                        ->description('Which engine writes each language, in order: the first one with a key on API Credentials is used, the next ones are the fallback. Other covers the More languages; Auto is for recordings whose language is not chosen. Run “Compare engines” on a recording to choose.')
                        ->collapsible()->columns(self::ROUTE_SLOTS)->schema([
                            ...self::routingFields(),
                            TextInput::make('urdu_wait_hours')->label('Urdu waits for its best engine up to (hours)')->numeric()
                                ->minValue(0)->maxValue(EngineWait::MAX_HOURS)->step(0.5)->required()->columnSpan(2)
                                ->helperText('When the first engine of the Urdu or Auto list is busy (rate limited) or down, the recording waits for it and it is tried again (after 2, 4, 8, 16, then every 30 minutes) instead of going to a weaker engine. After this long the next engine writes it, marked "Backup engine". 0 hands it on at once, like the other languages. Default 6.'),
                            Toggle::make('in_person_speakers')->label('Record now (in person): prefer an engine that tells speakers apart')->default(true)->columnSpanFull()
                                ->helperText('On by default. A recording of several people in one room goes to the first engine on its language\'s list that tells speakers apart (AssemblyAI or Soniox, and ElevenLabs while it may hear customers), so its transcript says Speaker 1, Speaker 2, …; Whisper on Groq only when none of them has a key. Off: the list\'s order as for any recording, which costs less but writes one Speaker.'),
                            Toggle::make('arabic_premium')->label('Arabic recordings: ElevenLabs on every paid plan and the free trial')->columnSpanFull()
                                ->helperText('Off by default. On: after a call, Arabic goes to ElevenLabs, which hears it better than Whisper, also on plans without premium engines. ElevenLabs must be switched on in its own section below and be first on the Arabic list above, with its key on API Credentials. It costs more, at our list prices about US$0.27 instead of US$0.11 for an hour of one side, and uses more of a person\'s minutes, because it counts silences too. The Free plan stays on Whisper.'),
                            Toggle::make('double_check')->label('Double-check unsure lines with a second engine')->columnSpanFull()
                                ->helperText('Whisper on Groq (or Soniox when Whisper wrote the transcript) listens again to up to 12 lines the first engine was not sure of. When they disagree, both are shown; the transcript is never changed. Each line is billed (Groq: at least 10 seconds).'),
                            Toggle::make('double_check_clients')->label('Always double-check recordings filed under a project')->columnSpan(2)
                                ->helperText('On by default: calls in a project are the ones you rely on, so their unsure lines get a second listen even with the switch above off.'),
                            Toggle::make('double_check_short')->label('Double-check short notes')->columnSpan(2)
                                ->helperText('On by default. A recording of up to 3 minutes is heard by a second engine too, the cheapest other one with a key (Whisper on Groq, Soniox). Words they disagree on are marked unsure and show both versions; a third engine breaks the tie only then: Gemini when it may hear customers and its key is set, else the next engine with a key. A minute of note costs about US$0.002 more; Usage shows it per language.'),
                            Select::make('arabic_dialect')->label('Arabic dialect')->options(DialectHint::OPTIONS)->placeholder('Not set')->columnSpan(2)
                                ->helperText('A hint for the engines that take one (Whisper, Soniox, Gemini): it helps them spell dialect words. ElevenLabs Scribe takes no hint.'),
                            TextInput::make('client_ai_monthly_usd')->label('AI budget for projects (US$ a month)')->numeric()->minValue(0)->maxValue(1000)->step(0.5)->required()->columnSpan(2)
                                ->helperText('Call notes, briefs, file reading and Ask stop for the month when this is used up. Default $5.'),
                            Select::make('claude_model')->label('Show as (Roman Urdu, اردو and English views)')->options(self::CLAUDE_MODELS)->required()->columnSpan(2)
                                ->helperText('The Claude model that writes the views (key on API Credentials → Anthropic). An hour of Urdu call costs about US$0.50 with Sonnet, about US$1 with Opus.'),
                            Select::make('views_short_model')->label('Views of short notes (3 minutes or less)')->options(self::CLAUDE_MODELS)->placeholder('Same as above')->columnSpan(2)
                                ->helperText('A cheaper model for the views of voice notes and short calls, for example Claude Haiku 5.5. Pick it only when it is as good on your own notes.'),
                            // Since launch (2.3): the views' own limits (TranscriptViews), side by side on a row of their own.
                            Grid::make(3)->columnSpanFull()->schema([
                                TextInput::make('views_monthly_usd')->label('Views budget per workspace (US$ a month)')->numeric()->minValue(0.5)->maxValue(1000)->step(0.5)->nullable()
                                    ->helperText('A workspace\'s views stop for the month when they cost this much, and start again next month. Leave empty for no limit. Default $15.'),
                                TextInput::make('views_max_chars')->label('Longest transcript for views (characters)')->integer()->minValue(1000)->maxValue(1_000_000)->required()
                                    ->helperText('A longer transcript is read in its own words only. 120,000 by default, about two hours of call, which fits in one run.'),
                                TextInput::make('views_edit_wait_seconds')->label('Wait after an edit (seconds)')->integer()->minValue(0)->maxValue(TranscriptViews::MAX_EDIT_WAIT_SECONDS)->required()
                                    ->helperText('The views are made again once the transcript has not been edited for this long, so many edits in a row make them once. 0 makes them after every edit. Default 120.'),
                            ]),
                            Select::make('views_default_ur')->label('Open Urdu calls as')->required()
                                ->options(['original' => 'Original (as transcribed)', 'roman' => 'Roman Urdu', 'urdu' => 'اردو', 'english' => 'English'])
                                ->helperText('Roman Urdu is made as soon as the transcript is ready; the original is always one tap away.'),
                            Select::make('views_default_en')->label('Open English calls as')->required()
                                ->options(['original' => 'Original (as transcribed)', 'urdu' => 'اردو (Urdu translation)']),
                            Select::make('views_default_ar')->label('Open Arabic calls as')->required()
                                ->options(['original' => 'Original (as transcribed)', 'english' => 'English', 'urdu' => 'اردو']),
                            Select::make('unsure_style')->label('Unsure words in copies and exports')->required()
                                ->options(['brackets' => '[?word]', 'suffix' => 'word(?)', 'off' => 'Off (plain text)'])
                                ->helperText('On screen they stay underlined. Applies to Copy, Copy for AI, exports and share links, in every view.'),
                            TextInput::make('unsure_threshold')->label('Unsure below confidence')->numeric()->minValue(0.05)->maxValue(0.95)->step(0.05)->required()
                                ->helperText('A word the engine scored lower than this is marked (0.5 by default).'),
                            Toggle::make('unsure_note')->label('Add the note line to copies and exports')
                                ->helperText('"Note: [?word] = the transcription is unsure about this word; [unclear] = inaudible audio." Copy for AI always adds it.'),
                        ]),
                    $this->section('bookmarks')
                        ->description('One-tap tags offered while recording a call (on the desktop pill and the phone notification).')
                        ->schema([
                            TagsInput::make('marker_tags')->label('Bookmark tags')
                                ->placeholder('Add a tag')
                                ->helperText('Up to 12 tags of at most 40 characters. Leave empty for the defaults.')
                                ->nestedRecursiveRules(['string', 'max:40'])
                                ->rules(['array', 'max:12']),
                        ]),
                    // Since v1.5: what the desktop keeps of a shared screen during a meeting.
                    $this->section('screens')
                        ->description('The desktop keeps what was on the shared screen at each moment of a meeting, encrypted with the recording and erased with it. A project can turn them off on its Settings.')
                        ->schema([
                            Toggle::make('screens_describe')->label('Describe screens')
                                ->helperText('Claude Haiku reads the text on each screen and writes one line about it (key on API Credentials → Anthropic), so screens are found by search and placed in Copy for AI and the meeting pack. Billed to AI usage: well under a tenth of a US cent a screen. Off: screens keep only the text the person\'s Mac or Windows computer read on them (no Claude, no cost).'),
                            // Since launch (2.3): a spend limit (ScreenDescriptions::MONTHLY_SETTING), empty by default.
                            TextInput::make('screens_describe_monthly')->label('Screens described per workspace (a month)')->integer()->minValue(1)->maxValue(1_000_000)->nullable()
                                ->helperText('After this many in a month, a workspace\'s new screens keep only the text the computer read on them until next month. Leave empty for no limit (the default).'),
                        ]),
                    $this->section('assemblyai')->collapsible()->columns(2)->schema([
                        ...self::regionFields(),
                        Select::make('assemblyai_streaming_model')->label('Streaming model')->options([
                            AssemblyAiDriver::STREAMING_MODEL => 'Universal-3.6 Pro (Urdu, English and 30 more)',
                        ])->required()->selectablePlaceholder(false),
                        Toggle::make('assemblyai_fast_english')->label('Fast English captions')->inline(false)
                            ->helperText('English-only recordings use AssemblyAI-STT-3.7 Realtime: words appear sooner. Urdu, mixed and Automatic stay on Universal-3.6 Pro.'),
                        Select::make('assemblyai_streaming_mode')->label('Caption speed')->options([
                            'min_latency' => 'Fastest (default)',
                            'balanced' => 'Balanced',
                            'max_accuracy' => 'Most accurate, slower',
                        ])->required()->selectablePlaceholder(false)
                            ->live()->helperText('How soon live captions end a line. Fastest ends it after 0.64 s of quiet, Balanced after 1.28 s, Most accurate after 2.56 s. Applies to captions started after saving.'),
                        TextInput::make('assemblyai_fastest_min_silence_ms')->label('Fastest: quiet before a line may end (ms)')
                            ->integer()->required()->minValue(AssemblyAiDriver::FASTEST_MIN_SILENCE_FLOOR)->maxValue(AssemblyAiDriver::FASTEST_MIN_SILENCE_CEILING)
                            ->visible(fn (Get $get): bool => $get('assemblyai_streaming_mode') === 'min_latency')
                            ->helperText('How soon AssemblyAI checks whether a line has ended, so its words show sooner. 80 by default; 50 to 600. Applies to captions started after saving.'),
                        TextInput::make('assemblyai_streaming_starts_per_minute')->label('New live sessions per minute')
                            ->integer()->required()->minValue(StreamingStarts::ACCOUNT_MIN)->maxValue(StreamingStarts::ACCOUNT_MAX)
                            ->helperText('How many live sessions your AssemblyAI account may start in a minute (Free: 5, Paid: 200 or what your account shows). Live captions open one session for each side of a call. Starts past it run on Soniox in the newer apps (with a Soniox key), or wait their turn here instead of failing.'),
                        TagsInput::make('assemblyai_async_models')->label('Final transcript models (priority order)')->columnSpanFull(),
                    ]),
                    $this->section('groq')->collapsible()->collapsed()->columns(2)->schema([
                        Select::make('groq_plan')->label('Groq plan')->options(GroqPacer::PLAN_LABELS)->required()->selectablePlaceholder(false)
                            ->helperText('Requests to Groq are paced under the plan\'s limits (Free: 10 requests a minute and 100 a day, 30 minutes of audio an hour, 2 hours a day). The limits Groq reports in its answers always win. API Credentials → Groq shows this hour\'s and today\'s use.'),
                    ]),
                    $this->section('gemini')->collapsible()->collapsed()->columns(2)->schema([
                        Toggle::make('gemini_hears')->label('Google Gemini may hear customers')->columnSpanFull()
                            ->helperText('Off by default. Off: no recording, no clip and no line of a call goes to Google, also with its key saved and its name on a list; the next engine takes its place. The privacy page does not name Google: before you switch this on, it has to.'),
                        TextInput::make('gemini_model')->label('Gemini model')->required()->maxLength(80)
                            ->regex(GeminiDriver::MODEL_PATTERN)->datalist(GeminiDriver::SUGGESTED_MODELS)
                            ->helperText('Writes final transcripts word for word (Urdu in Urdu letters, English in English) when it is on an engine list or chosen in Compare engines. Key on API Credentials → Google Gemini.'),
                    ]),
                    $this->section('elevenlabs')->collapsible()->collapsed()->columns(2)->schema([
                        Toggle::make('elevenlabs_hears')->label('ElevenLabs may hear customers')->columnSpanFull()
                            ->helperText('Off by default. Off: no recording and no clip goes to ElevenLabs, also with its key saved and its name on a list; the next engine takes its place, and no plan names it. On: it works where it stands on a list above, and in Compare engines.'),
                        TextInput::make('elevenlabs_base_url')->label('API base URL')->url()->required()->rule(new ProviderEndpoint('elevenlabs')),
                        Select::make('elevenlabs_model_id')->label('Batch model')->options(['scribe_v2' => 'Scribe v2', 'scribe_v2_medical' => 'Scribe v2 Medical'])->required(),
                    ]),
                    $this->section('azure')->collapsible()->collapsed()->columns(2)->schema([
                        TextInput::make('azure_region')->label('Region')->placeholder('centralindia')
                            ->regex(ProviderEndpoints::AZURE_REGION_PATTERN)
                            ->validationMessages(['regex' => ProviderEndpoints::AZURE_REGION_MESSAGE]),
                        TextInput::make('azure_endpoint')->label('Resource endpoint')->url()->rule(new ProviderEndpoint('azure'))
                            ->placeholder('https://<resource>.cognitiveservices.azure.com'),
                        Select::make('azure_model')->label('Model')->options([
                            'MAI-Transcribe-2' => 'MAI-Transcribe-2 (per-channel WAV/FLAC)',
                            'standard' => 'Standard fast transcription (stereo, Opus OK)',
                        ])->required(),
                    ]),
                    $this->section('whisper')->collapsible()->collapsed()->columns(3)->schema([
                        TextInput::make('whisper_base_url')->label('whisper-server URL (HTTPS, behind auth proxy)')->url()
                            ->rule(new ProviderEndpoint('whisper'))->columnSpan(2),
                        TextInput::make('whisper_chunk_seconds')->label('Slice length (s)')->numeric()->minValue(60)->maxValue(1800),
                        Toggle::make('whisper_vad')->label('Server-side VAD'),
                    ]),
                ]),
                'captions' => $this->tab('captions', [
                    $this->section('captions')->columns(2)->schema([
                        Select::make('provider_live_captions')->label(SttUseCase::LiveCaptions->getLabel())->options($streaming)->required(),
                        Select::make('captions_channels')->label('Live caption channels')->options([
                            'both' => 'Both (Me + Client)',
                            'client_only' => 'Client only (half the streaming cost)',
                            'off' => 'Off',
                        ])->required(),
                        // Since 2.0.0-dd: a chosen language that Soniox hears first (App\Stt\SonioxFirst), off until somebody opens it.
                        ...self::changeFields(ChangeSwitch::LIVE),
                        Text::make(fn (): string => 'For somebody who chose the language in the app, on the recording or on its project; never for Auto, dictation, practice or a call with Call Assistant. '
                            .'When Soniox is full, slow or down, AssemblyAI takes over by itself, and the newer apps lose no word. Older apps stay with AssemblyAI. A change counts from the next live session on.'.self::liveMissing())->columnSpanFull(),
                        Actions::make([
                            Action::make('liveBack')->label('Back to today’s engine')->icon(Heroicon::OutlinedArrowUturnLeft)->color('gray')->action(fn () => $this->liveBack()),
                        ])->columnSpanFull()->visible(fn (): bool => self::liveChanged()),
                    ]),
                ]),
                'dictation' => $this->tab('dictation', [
                    $this->section('dictation')->schema([
                        Select::make('provider_dictation')->label(SttUseCase::Dictation->getLabel())->options($streaming)->required(),
                    ]),
                ]),
                'privacy' => $this->tab('privacy', [
                    $this->section('access')->description('Two-factor sign-in, passkeys, signed-in browsers and the audit log.')->schema([
                        Actions::make([Action::make('openSecurity')->label('Open Security')->color('gray')->url(fn (): string => Security::getUrl(panel: 'app'))]),
                    ]),
                    // Since v1.6 who can sign up, the allowed domains, accounts a day per network and the anti-bot
                    // check are on the admin panel's Sign-up page alone; this section keeps the members and the alert.
                    $this->section('signup')->description('Who can sign up, the allowed email domains, new accounts a day from one network and the anti-bot check are on the Sign-up page.')->schema([
                        Actions::make([Action::make('openSignUp')->label('Open Sign-up')->color('gray')->icon(Heroicon::OutlinedUserPlus)->url(fn (): string => SignUpSettings::getUrl(panel: 'admin'))]),
                        TextInput::make('abuse_hours_per_day')->label('Tell me when one person records more than (hours a day)')->integer()->minValue(1)->maxValue(168)->required()
                            ->helperText('An email and a notification, at most once a day per person. Default 6.'),
                        Toggle::make('console_members')->label('Members can use the console')
                            ->helperText('On: members and viewers open their own library, Shared with me, their profile and devices here, to read. Off: the console shows them the apps instead. Owners and admins always have it.'),
                    ]),
                    $this->section('pins')->schema([
                        TagsInput::make('app_pins')->label('Server certificate pins (SPKI SHA-256)')
                            ->placeholder('sha256/base64…')
                            ->nestedRecursiveRule(new CertificatePin)
                            ->helperText('Current + backup key pins sent to devices at sign-in. Leave empty only for local development.'),
                    ]),
                ]),
                'devices' => $this->tab('devices', [
                    $this->section('devices')->description('Sign in a phone or computer, see when it was last seen and revoke it.')->schema([
                        Actions::make([Action::make('openDevices')->label('Open Devices')->color('gray')->url(fn (): string => DeviceResource::getUrl(panel: 'app'))]),
                    ]),
                ]),
                'storage' => $this->tab('storage', [
                    $this->section('retention')->columns(2)->schema([
                        Select::make('retention_preset')->label('Delete recordings & transcripts after')->live()->dehydrated(false)->selectablePlaceholder(false)
                            ->options(['7' => '7 days', '14' => '14 days', '30' => '30 days', 'custom' => 'Custom'])
                            ->afterStateUpdated(fn (?string $state, Set $set) => is_numeric($state) ? $set('retention_days', (int) $state) : null),
                        TextInput::make('retention_days')->label('Days')
                            ->numeric()->minValue(1)->maxValue(365)->required()
                            ->helperText('For plans without their own default (Plans › Keep recordings), which new plans copy. Older recordings go to Trash, then are erased. Kept recordings and projects with their own setting are exempt.'),
                        // Since v2.0 (owner's decision 2026-11-17): Trash's time, the same the apps read (trash.keep_hours).
                        TextInput::make('trash_keep_hours')->label('Keep deleted recordings in Trash (hours)')
                            ->integer()->minValue(SettingsRepository::TRASH_HOURS_MIN)->maxValue(SettingsRepository::TRASH_HOURS_MAX)->required()
                            ->helperText('A deleted recording can be restored for this long, then its audio and transcript are erased for good. 1 to 720 hours (30 days).'),
                        // Since STO-A: the daily run only logs what it would move until this is turned off (the owner approves).
                        Toggle::make('retention_dry_run')->label('Retention dry run')->columnSpanFull()
                            ->helperText('On: the daily clean-up at 03:00 only logs how many recordings it would move to Trash (counts and ids, never content) and moves nothing. Turn off only when real deletion is approved; take a backup first.'),
                    ]),
                    $this->section('limit')
                        ->description('For the whole server, per calendar month in the time zone above. At the limit, devices show "Monthly transcription limit reached" and new transcripts wait. Leave a limit empty for none.')
                        ->columns(3)->schema([
                            TextInput::make('monthly_minutes')->label('Monthly limit (minutes)')
                                ->integer()->minValue(1)->nullable()
                                ->helperText('Billable provider minutes: audio minutes × channels.'),
                            TextInput::make('monthly_usd')->label('Monthly limit (US$)')
                                ->numeric()->minValue(0.01)->step(0.01)->nullable(),
                            TextInput::make('warn_percent')->label('Warn at (%)')
                                ->integer()->minValue(1)->maxValue(100)->default(80)->required(),
                            // Since launch (2.3): the AI features stop first, so the end of the month is kept for transcription.
                            TextInput::make('ai_stop_percent')->label('AI stops at (% of the US$ limit)')
                                ->integer()->minValue(1)->maxValue(100)->default(90)->required()
                                ->helperText('Views, screen descriptions, project AI, Live Assist and Live Translate pause for everyone when this month\'s cost reaches this share of the limit in US$; recording and transcription go on until the limit itself. 100: they stop with transcription. Default 90.'),
                            // Since launch (2.3): an admin's stop for the paid features without a switch of their own (AiOff).
                            CheckboxList::make('ai_off')->label('Turn off now')->columnSpanFull()->columns(2)
                                ->options(array_map(fn (array $feature): string => $feature[0], AiOff::FEATURES))
                                ->helperText('Stops new paid work at once for everyone, whatever the limits say; what is already on its way finishes. People see that it is turned off for now. Recording goes on, and own API keys are not affected. The Call Assistant, screen help, live captions and screen descriptions have their own switches.'),
                            // Since launch (2.3): live sessions whose usage has not come yet (SttGrants).
                            TextInput::make('open_live_sessions')->label('Live sessions open per person')
                                ->integer()->minValue(SttGrants::MIN_OPEN)->maxValue(SttGrants::MAX_OPEN)->default(SttGrants::DEFAULT_OPEN)->required()
                                ->helperText('Captions, dictation and Live Translate one person may have started whose usage has not come yet. A device\'s first two of one kind count as one (a start and a retry); each one more counts. One more waits until one ends. Default 6.'),
                            // Since 2.0.0-bx: live sessions one person may start in any hour, across their devices (SttGrants).
                            TextInput::make('grants_per_hour_free')->label('Live sessions started per hour, free plan')
                                ->integer()->minValue(SttGrants::MIN_HOUR)->maxValue(SttGrants::MAX_HOUR)->default(SttGrants::DEFAULT_HOUR_FREE)->required()
                                ->helperText('Captions, dictation, a practice and Live Translate started by one person in any hour, on all their devices. One more waits until an hour has passed. You are told when someone reaches 80% of it. Default 20.'),
                            TextInput::make('grants_per_hour_paid')->label('Live sessions started per hour, paid plans')
                                ->integer()->minValue(SttGrants::MIN_HOUR)->maxValue(SttGrants::MAX_HOUR)->default(SttGrants::DEFAULT_HOUR_PAID)->required()
                                ->helperText('The same for people on a paid plan. Default 60.'),
                            // How many live streams an engine takes at the same time, everybody together (EngineRoom).
                            Toggle::make('count_open_streams')->label('Move on before a speech engine is full')->columnSpanFull()
                                ->helperText('Off (the default): a live session goes to its engine also when that engine has no room left, and is refused there. On: this server counts the live sessions that are open, and a new one goes to the next engine before that.'),
                            TextInput::make('open_streams_soniox')->label('Soniox: live sessions at the same time')
                                ->integer()->minValue(EngineRoom::MIN)->maxValue(EngineRoom::MAX)->default(EngineRoom::DEFAULTS['soniox'])->required()
                                ->helperText('How many of your Soniox account this server may use, for everyone together. The account has 100 since 28 December 2026, and 30 of them are for our own tests on another server. Default 70. A call uses one for each side.'),
                            TextInput::make('open_streams_assemblyai')->label('AssemblyAI: live sessions at the same time')
                                ->integer()->minValue(EngineRoom::MIN)->maxValue(EngineRoom::MAX)
                                ->helperText('Leave it empty when your AssemblyAI account has no such limit. How many it starts in a minute is set under AssemblyAI.'),
                            TextInput::make('open_streams_reserve')->label('Kept for calls that are on')
                                ->integer()->minValue(0)->maxValue(EngineRoom::MAX)->default(EngineRoom::DEFAULT_RESERVE)->required()
                                ->helperText('So many of these sessions are never given to a new call, so a call that is on always finds room for its next session. Default 2.'),
                            Toggle::make('charge_unreported')->label('Count a live session that never sends its usage')->columnSpanFull()
                                ->helperText('On (the default): once such a session has run out, it counts as at most 10 minutes on each channel (less if it could last less). Only apps that send the usage of every session, also one that never connected or was cut short by a crash, are counted this way; older apps never are. Off: only the usage the apps send counts.'),
                            // Since 2.0.0-bz: the 15-minute sessions of 2.0.0-by, off until the apps that move on without a pause are out (SttGrants).
                            Toggle::make('short_grants')->label('End each live session after 15 minutes')->columnSpanFull()
                                ->helperText('Off (the default): a live session lasts up to 3 hours, or what the person has left. On: at most 15 minutes, and the apps go on in a new session. Apps from before the release that switches without a pause stop their captions for a few seconds every 15 minutes, so turn it on with that release.'),
                            // Since 2.0.0-ca: only apps that report every live session get one (SttGrants::reportsRequired).
                            Toggle::make('require_reports_all')->label('Only apps that report every live session')->columnSpanFull()
                                ->helperText('Off (the default): every app gets live captions, dictation and Live Translate. On: only apps that send the usage of every session do; older apps are asked to update. Turn it on with "End each live session after 15 minutes", once that release is out.'),
                            // Since 2.0.0-ca: what the apps were answered when they asked for a live session (LiveTokenAnswers), so a
                            // release-day switch that turns people away shows within minutes. Read-only, counts only.
                            Section::make(__('Live sessions given and refused'))
                                ->description(__('Each time an app asked to start captions, dictation, a practice or Live Translate. Counts only, no names. Refreshes when the page is opened.'))
                                ->columnSpanFull()
                                ->schema([View::make('filament.admin.live-token-answers')->viewData(fn (): array => app(LiveTokenAnswers::class)->summary())]),
                            Section::make('Prices (US$ per audio hour per channel)')
                                ->description('Defaults follow the providers\' list prices. Edit them when you change model or plan.')
                                ->collapsible()->collapsed()->columns(2)->columnSpanFull()
                                ->schema(array_map(
                                    fn (string $field, array $pair): TextInput => TextInput::make($field)->label($pair[2])
                                        ->numeric()->minValue(0)->maxValue(100)->step(0.0001)->required()
                                        ->helperText($pair[0] === 'gemini' ? 'At 0.23 every Gemini model is counted at Google\'s own price for its tokens and the day. Another price counts as you type it, for every model.' : null),
                                    array_keys(self::priceFields()),
                                    self::priceFields(),
                                )),
                        ]),
                    $this->section('plan')
                        ->description(fn (): string => self::planDescription())
                        ->columns(3)->schema([
                            TextInput::make('plan_monthly_minutes')->label('Minutes per month')
                                ->integer()->minValue(1)->maxValue(10_000_000)->nullable()
                                ->helperText('Billable minutes of this workspace. Streaming tokens and new transcripts stop at the limit.'),
                            TextInput::make('plan_storage_gb')->label('Storage (GB)')
                                ->integer()->minValue(1)->maxValue(1_000_000)->nullable()
                                ->helperText('Encrypted recordings, the undo bin included. New uploads stop at the limit.'),
                            TextInput::make('plan_max_devices')->label('Signed-in devices')
                                ->integer()->minValue(1)->maxValue(10_000)->nullable()
                                ->helperText('New sign-ins stop at the limit.'),
                        ]),
                ]),
                // Since v1.3 (Phase B): the phone's Game and Watch translate panels start from these; the phone
                // streams to Soniox itself with a 10-minute key, so no audio reaches this server.
                'game' => $this->tab('game', [
                    $this->section('game')->columns(2)->schema([
                        Select::make('live_translate_game_target')->label('Translate game voice chat to')
                            ->options(self::LIVE_TRANSLATE_LANGUAGES)->required(),
                        CheckboxList::make('live_translate_game_spoken')->label('Teammates speak')
                            ->options(self::LIVE_TRANSLATE_LANGUAGES)->columns(3)
                            ->helperText('None ticked: any language.'),
                        Select::make('live_translate_game_speed')->label('Speed')->options(self::LIVE_TRANSLATE_SPEEDS)->required()
                            ->helperText('Fastest shows words soonest; Accurate waits a little longer for whole sentences.'),
                        TextInput::make('live_translate_monthly_usd')->label('Monthly Live Translate budget (US$)')->numeric()->minValue(0)->step(1)
                            ->helperText('Game and Watch translate together, about $0.18 an hour. The phone warns at 80 % and pauses at 100 %. Empty: no budget.'),
                    ]),
                ]),
                'watch' => $this->tab('watch', [
                    $this->section('watch')->columns(2)->schema([
                        Select::make('live_translate_watch_target')->label('Subtitles in')
                            ->options(self::LIVE_TRANSLATE_LANGUAGES)->required(),
                        Select::make('live_translate_watch_speed')->label('Speed')->options(self::LIVE_TRANSLATE_SPEEDS)->required(),
                    ]),
                ]),
                // Since v1.5: the SMTP server of every email (sign-up, password resets, invitations, sign-in alerts).
                'email' => $this->tab('email', [
                    // Since 2.4.1: what is wrong while the site cannot send mail, and what to do. For super admins, as the red line.
                    Callout::make(fn (): ?string => self::mailReason())->danger()->icon(Heroicon::OutlinedExclamationTriangle)
                        ->visible(fn (): bool => self::mailReason() !== null)->extraAttributes(['data-mail-reason' => true]),
                    $this->section('email')->columns(2)
                        ->description('Every email goes through this server: confirmations, password resets, invitations, sign-in alerts, exports. Empty server: the mailer of the server\'s .env file. The DNS records that keep these emails out of spam are in docs/EMAIL_DNS.md.')
                        ->schema([
                            // The server and its password: staff who may change provider keys only (the stored password goes
                            // there, and so does every sign-in code), with "Confirm it's you" first (persist()).
                            TextInput::make('mail_host')->label('SMTP server')->placeholder('smtp.example.com')->maxLength(255)
                                ->regex('/^[A-Za-z0-9]([A-Za-z0-9.-]*[A-Za-z0-9])?$/')->validationMessages(['regex' => 'Enter a host name such as smtp.example.com.'])
                                ->disabled(fn (): bool => ! self::mayChangeMailServer())
                                ->helperText(fn (): string => self::mayChangeMailServer()
                                    ? 'Changing the server, its password or the From address asks you to confirm it\'s you, and every super admin hears of it.'
                                    : 'Only staff who may change provider keys can change the server, its password and the From address.'),
                            TextInput::make('mail_port')->label('Port')->integer()->minValue(1)->maxValue(65535)->required()
                                ->disabled(fn (): bool => ! self::mayChangeMailServer()),
                            Select::make('mail_encryption')->label('Encryption')->options(MailSettings::ENCRYPTIONS)->selectablePlaceholder(false)->required()
                                ->disabled(fn (): bool => ! self::mayChangeMailServer()),
                            TextInput::make('mail_username')->label('User')->maxLength(255)->autocomplete('off')
                                ->disabled(fn (): bool => ! self::mayChangeMailServer()),
                            TextInput::make('mail_password')->label('Password')->password()->maxLength(500)->autocomplete('new-password')
                                ->placeholder('Leave empty to keep it')
                                ->disabled(fn (): bool => ! self::mayChangeMailServer())
                                ->helperText(fn (): string => 'Stored encrypted like the API credentials, never shown again. Now: '.app(CredentialVault::class)->describe(...MailSettings::VAULT).'.'),
                            Toggle::make('mail_password_forget')->label('Remove the stored password')->default(false)
                                ->disabled(fn (): bool => ! self::mayChangeMailServer())
                                ->visible(fn (): bool => app(CredentialVault::class)->has(...MailSettings::VAULT)),
                            TextInput::make('mail_from_address')->label('From address')->email()->maxLength(255)->placeholder('echoledger@example.com')
                                ->disabled(fn (): bool => ! self::mayChangeMailServer())
                                ->helperText('Use an address of a domain whose DNS records allow this server (SPF, DKIM, DMARC).'),
                            TextInput::make('mail_from_name')->label('From name')->maxLength(100)->placeholder(Brand::name()),
                            // Since v1.8 P6.4: the apps' and the console's Contact support.
                            TextInput::make('support_email')->label('Support address')->email()->maxLength(255)
                                ->placeholder(fn (): string => app(SupportMessages::class)->address())
                                ->helperText('Contact support in the apps and the console writes here. Empty: '.app(SupportMessages::class)->address().'.'),
                            Actions::make([
                                Action::make('sendTestEmail')->label('Send a test email')->icon(Heroicon::OutlinedPaperAirplane)->color('gray')
                                    ->modalHeading('Send a test email')
                                    ->modalDescription('Sent at once with the values on this page, saved or not.')
                                    ->modalSubmitActionLabel('Send')
                                    ->schema([
                                        TextInput::make('to')->label('Send to')->email()->required()->maxLength(255)
                                            ->default(fn (): ?string => auth()->user()?->email),
                                    ])
                                    ->action(fn (array $data) => $this->sendTestEmail((string) ($data['to'] ?? ''))),
                                Action::make('confirmMailServer')->label('Confirm it\'s you')->icon(Heroicon::OutlinedShieldCheck)->color('gray')
                                    ->visible(fn (): bool => self::mayChangeMailServer() && ! ConfirmItsYou::done())
                                    ->modalHeading('Confirm it\'s you')
                                    ->modalDescription(fn (): string => 'Needed to change the mail server, its password or the From address, for 10 minutes. '.ConfirmItsYou::line())
                                    ->modalSubmitActionLabel('Confirm')
                                    ->beforeFormFilled(fn () => ConfirmItsYou::sendCode())
                                    ->schema(fn (): array => [ConfirmItsYou::field()])
                                    ->action(function (array $data, Schema $schema): void {
                                        ConfirmItsYou::confirm($data, $schema);
                                        Notification::make()->title('Confirmed')->body('Save within 10 minutes to change the mail server.')->success()->send();
                                    }),
                            ])->key('smtp-actions')->columnSpanFull(),
                            // Since 2.4.1: a test mail that arrives looks like the end of the work, and the site still has the old values.
                            // Its last words are the page's Save: on a small screen the button is far below.
                            Callout::make(new HtmlString('This is not saved yet. Click <button type="submit" class="fi-link" style="display:inline;text-decoration:underline">Save settings</button>.'))
                                ->warning()->icon(Heroicon::OutlinedExclamationTriangle)
                                ->visible(fn (): bool => $this->testedNotSaved)
                                ->extraAttributes(['data-mail-not-saved' => true, 'role' => 'status'])->columnSpanFull(),
                        ]),
                ]),
                'about' => $this->tab('about', [
                    $this->section('about')
                        ->description('Export these settings to a file, or load them from one with Import settings at the top of the page. The file never holds API keys, webhook secrets or passwords.')
                        ->schema([]),
                ]),
            ]),
        ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            // ADM-01: AssemblyAI refused live sessions for no credit or a bad key in the last 24 hours.
            ...SttRefusalBanner::components(),
            ...AiRestBanner::components(),
            Form::make([EmbeddedSchema::make('form')])
                ->id('form')
                ->livewireSubmitHandler('save')
                ->footer([Actions::make([Action::make('save')->label('Save settings')->submit('save')->keyBindings(['mod+s'])])]),
        ]);
    }

    /** @return list<Action> */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('exportSettings')->label('Export settings')->icon(Heroicon::OutlinedArrowDownTray)->color('gray')
                ->action(fn (): StreamedResponse => $this->exportSettings()),
            Action::make('importSettings')->label('Import settings')->icon(Heroicon::OutlinedArrowUpTray)->color('gray')
                ->modalHeading('Import settings')
                ->modalDescription('The values are checked like a normal save. If any is not allowed, nothing changes.')
                ->modalSubmitActionLabel('Import')
                ->schema([
                    FileUpload::make('file')->label('Settings file')->required()->storeFiles(false)
                        ->acceptedFileTypes(['application/json', 'text/json', 'text/plain'])->maxSize(256)
                        ->rule(fn (): \Closure => function (string $attribute, mixed $file, \Closure $fail): void {
                            $wrong = self::signUpIn($file)['wrong'];
                            if ($wrong !== null) {
                                $fail($wrong);
                            }
                        }),
                    // Who can sign up is not on this page: what the file changes there is named before the button.
                    Group::make(fn (Get $get): array => array_map(Text::make(...), self::signUpIn($get('file'))['changes']))
                        ->visible(fn (Get $get): bool => self::signUpIn($get('file'))['changes'] !== []),
                    ConfirmItsYou::field(),
                ])
                ->action(function (array $data, Schema $schema): void {
                    ConfirmItsYou::confirm($data, $schema);
                    $this->importSettings($data['file'] ?? null);
                }),
        ];
    }

    public function exportSettings(): StreamedResponse
    {
        $document = app(SettingsTransfer::class)->export();
        StaffDownload::note('Settings');

        return response()->streamDownload(
            function () use ($document): void {
                echo json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";
            },
            Brand::name().' console settings '.now()->format('Y-m-d').'.json',
            ['Content-Type' => 'application/json'],
        );
    }

    /**
     * Settings → Email → "Send a test email": sent at once through the SMTP values on the page (saved or not), so the
     * answer says whether they work. The SMTP server's own error is shown, without the password; 5 a minute. When it went out
     * with others than the saved ones, the page says that they are not saved yet; with the saved ones it is a mail of the site
     * like any other (MailWatch).
     */
    public function sendTestEmail(string $to): void
    {
        if (! Limits::take('test-email:'.auth()->id(), 5, 60)) {
            Notification::make()->title('Too many test emails')->body('Wait a minute, then try again.')->danger()->send();

            return;
        }
        $state = $this->form->getRawState();
        $saved = app(SettingsRepository::class)->all();
        // Staff who may not change the server test the saved one, whatever the page holds.
        $may = self::mayChangeMailServer();
        $values = [
            'mail.host' => $may ? $state['mail_host'] ?? null : $saved['mail.host'] ?? null,
            'mail.port' => $may ? $state['mail_port'] ?? null : $saved['mail.port'] ?? null,
            'mail.encryption' => $may ? $state['mail_encryption'] ?? null : $saved['mail.encryption'] ?? null,
            'mail.username' => $may ? $state['mail_username'] ?? null : $saved['mail.username'] ?? null,
            'mail.from_address' => $may ? $state['mail_from_address'] ?? null : $saved['mail.from_address'] ?? null,
            'mail.from_name' => $state['mail_from_name'] ?? null,
        ];
        $host = trim((string) $values['mail.host']);
        if ($host === '' || preg_match('/^[A-Za-z0-9]([A-Za-z0-9.-]*[A-Za-z0-9])?$/', $host) !== 1 || filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
            Notification::make()->title('Enter the SMTP server and an address first')->danger()->send();

            return;
        }
        if (MailSettings::server($values) !== MailSettings::server($saved) && ! self::encryptionAllowed($values)) {
            Notification::make()->title(self::PLAIN_SMTP_REFUSED)->danger()->send();

            return;
        }
        $stored = app(CredentialVault::class)->get(...MailSettings::VAULT);
        $password = match (true) {
            ! $may => $stored,
            filled($state['mail_password'] ?? null) => (string) $state['mail_password'],
            (bool) ($state['mail_password_forget'] ?? false) => null,
            default => $stored,
        };
        $same = fn (string $key): bool => trim((string) $values[$key]) === trim((string) ($saved[$key] ?? ''));
        $isSaved = MailSettings::server($values) === MailSettings::server($saved) && $password === $stored && $same('mail.from_address') && $same('mail.from_name');
        $this->testedNotSaved = false;
        $mailer = (array) MailSettings::mailerConfig($values, $password);
        config(['mail.mailers.'.MailSettings::TEST_MAILER => $mailer]);
        $from = MailSettings::from($values, app(MailSettings::class)->envFrom());
        $mail = new TestMail($host);
        if (filled($from['address'])) {
            $mail->from((string) $from['address'], filled($from['name']) ? (string) $from['name'] : null);
        }
        try {
            Mail::mailer(MailSettings::TEST_MAILER)->to($to)->send($mail);
            $isSaved ? app(MailWatch::class)->went(MailSettings::mailbox($mailer)) : $this->testedNotSaved = true;
            app(AuditLog::class)->record('test_email_sent', (int) auth()->id(), null, "Test email sent through {$host}", ['host' => $host]);
            Notification::make()->title('Test email sent')
                ->body("Sent to {$to} through {$host}. If it does not arrive, look in the spam folder and check the DNS records in docs/EMAIL_DNS.md.")
                ->success()->send();
        } catch (Throwable $e) {
            if ($isSaved && $e instanceof TransportExceptionInterface) {
                app(MailWatch::class)->failed($e, MailSettings::mailbox($mailer), [$to]);
            }
            $message = $e->getMessage();
            if (filled($password)) {
                $message = str_replace([$password, base64_encode($password)], '••••', $message);
            }
            Notification::make()->title('The test email was not sent')->body(Str::limit($message, 300, '…'))->danger()->persistent()->send();
        } finally {
            Mail::purge(MailSettings::TEST_MAILER);
            config(['mail.mailers.'.MailSettings::TEST_MAILER => null]);
        }
    }

    /**
     * The settings in an uploaded settings file.
     *
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException with a message that is safe to show
     */
    private static function settingsIn(mixed $file): array
    {
        $path = $file instanceof TemporaryUploadedFile ? $file->getRealPath() : false;
        $json = is_string($path) && is_file($path) ? file_get_contents($path) : false;
        if ($json === false) {
            throw new InvalidArgumentException('The file could not be read.');
        }

        return app(SettingsTransfer::class)->read($json);
    }

    /**
     * What the chosen settings file does to the Sign-up page, for the import's window: its changes, a line each, or the
     * value that is not allowed. Nothing for a file that cannot be read, as the import says what is wrong with it.
     *
     * @return array{changes: list<string>, wrong: string|null}
     */
    private static function signUpIn(mixed $chosen): array
    {
        try {
            $settings = self::settingsIn(is_array($chosen) ? reset($chosen) : $chosen);
        } catch (InvalidArgumentException) {
            return ['changes' => [], 'wrong' => null];
        }
        try {
            return ['changes' => SettingsTransfer::signUpChanges($settings), 'wrong' => null];
        } catch (InvalidArgumentException $e) {
            return ['changes' => [], 'wrong' => $e->getMessage()];
        }
    }

    /** Applies a settings file: its values are put in the form and saved only if the whole form is valid. */
    public function importSettings(mixed $file): void
    {
        $settings = app(SettingsRepository::class);
        try {
            $incoming = self::settingsIn($file);
            $signUp = SettingsTransfer::signUp($incoming);
            $stays = $this->keepsEurope($incoming);
        } catch (InvalidArgumentException $e) {
            Notification::make()->title($e->getMessage())->url(NoticeTargets::forError($e))->danger()->send();

            return;
        }

        $previous = $this->form->getRawState();
        $state = self::formState(array_merge($settings->all(), $incoming));
        // These show as the server reads what it has stored: one that is no longer valid as its default. From a file they
        // come as they are, so the form refuses one that is not allowed.
        foreach (['display.timezone' => 'display_timezone', 'languages.auto_fallback' => 'languages_auto_fallback',
            'abuse.hours_per_day' => 'abuse_hours_per_day', HedgeTiming::SETTING => 'hedge_after_ms'] as $key => $field) {
            if (array_key_exists($key, $incoming)) {
                $state[$field] = $incoming[$key];
            }
        }
        $this->form->fill([...$state, ...self::planState(), 'settings_search' => null]);
        try {
            $saved = $this->persist($settings, $signUp);
        } catch (ValidationException) {
            $saved = false;
        }
        if (! $saved) {
            $this->form->fill($previous);
            $this->resetErrorBag();
            Notification::make()->title('Nothing was imported')->body('The file has values this server does not accept.')->danger()->send();

            return;
        }

        Notification::make()->title('Settings imported')->body($stays ? self::STAYS_IN_EUROPE : null)->success()->send();
    }

    /**
     * The languages whose recordings use ElevenLabs on every paid plan (`routing.open_premium_for`), as
     * Entitlements::opensPremiumFor reads them.
     *
     * @param  array<string, mixed>  $all
     * @return list<string>
     */
    private static function openPremiumLanguages(array $all): array
    {
        $open = $all['routing.open_premium_for'] ?? null;

        return is_array($open) ? array_values(array_unique(array_filter(array_map(fn (mixed $code): ?string => LanguageChoice::normalize($code), $open)))) : [];
    }

    /** The languages that have an engine list, and their form field prefix. */
    private const ROUTED = ['en' => 'en', 'ur' => 'ur', 'ar' => 'ar', LanguageRouter::OTHER => 'other', LanguageRouter::AUTO => 'auto'];

    /** Engines per language in the form: room for every cloud engine (five since Gemini, v1.5). */
    private const ROUTE_SLOTS = 5;

    /**
     * One row for each of [$changes] that start with our test account (ChangeSwitch).
     *
     * @param  list<string>  $changes
     * @return list<Select>
     */
    private static function changeFields(array $changes): array
    {
        return array_map(fn (string $change): Select => Select::make(ChangeSwitch::field($change))->label(ChangeSwitch::CHANGES[$change][0])->options(ChangeSwitch::CHOICES)
            ->selectablePlaceholder(false)->required()
            ->helperText(fn (): string => ChangeSwitch::CHANGES[$change][1].(TestWorkspaces::ids() === [] ? ' No account is marked as a test account yet.' : '')), $changes);
    }

    /** Whether a language is heard by Soniox first for anybody now, as it is saved. */
    private static function liveChanged(): bool
    {
        return array_any(ChangeSwitch::LIVE, fn (string $change): bool => ChangeSwitch::choice(app(SettingsRepository::class)->get($change)) !== ChangeSwitch::OFF);
    }

    /** What the two rows still need before they do anything; nothing when all is there. */
    private static function liveMissing(): string
    {
        $missing = app(SonioxFirst::class)->missing();

        return $missing === [] ? '' : ' These two do nothing yet: '.implode(' ', $missing);
    }

    /** Today's engine is first again for every language, at once: it asks for no save and leaves alone what else was typed. */
    public function liveBack(): void
    {
        $settings = app(SettingsRepository::class);
        $on = array_values(array_filter(ChangeSwitch::LIVE, fn (string $change): bool => ChangeSwitch::choice($settings->get($change)) !== ChangeSwitch::OFF));
        $said = SonioxFirstOnSite::languages();
        $settings->setMany(array_fill_keys(ChangeSwitch::LIVE, ChangeSwitch::OFF));
        SonioxFirstOnSite::remember($said);
        foreach (ChangeSwitch::LIVE as $change) {
            $this->data[ChangeSwitch::field($change)] = ChangeSwitch::OFF;
        }
        if ($on !== []) {
            app(AuditLog::class)->record('settings_changed', (int) auth()->id(), null, 'Settings changed: '.implode(', ', $on), ['keys' => $on]);
        }
        Notification::make()->title('Today’s engine is first again')->body('For new calls at once, for a call that is on from its next live session.')->success()->send();
    }

    /** @return list<Select> the engines of each language, in order */
    private static function routingFields(): array
    {
        $engines = collect(SttProviderKey::cases())->reject(fn (SttProviderKey $k): bool => $k === SttProviderKey::ParakeetLocal)
            // A stored list may still name an engine that is switched off: it stays on the list and is passed over.
            ->mapWithKeys(fn (SttProviderKey $k): array => [$k->value => $k->getLabel().(app(SettingsRepository::class)->mayHear($k) ? '' : ' (switched off)')])->all();
        $fields = [];
        foreach (self::ROUTED as $language => $slug) {
            foreach ([1 => '1st', 2 => '2nd', 3 => '3rd', 4 => '4th', 5 => '5th'] as $n => $order) {
                $field = Select::make("route_{$slug}_{$n}")->label(LanguageRouter::routeLabel($language).' · '.$order)->options($engines)->placeholder('—');
                $fields[] = $n === 1 ? $field->required() : $field;
            }
        }

        return $fields;
    }

    /** @return array<string, string|null> */
    private static function routingFormState(mixed $stored): array
    {
        $routes = LanguageRouter::merge($stored, LanguageRouter::DEFAULT_FINAL_ROUTES);
        $state = [];
        foreach (self::ROUTED as $language => $slug) {
            foreach (range(1, self::ROUTE_SLOTS) as $n) {
                $state["route_{$slug}_{$n}"] = $routes[$language][$n - 1] ?? null;
            }
        }

        return $state;
    }

    /**
     * @param  array<string, mixed>  $state
     * @return array<string, list<string>>
     */
    private static function routingFromState(array $state): array
    {
        $routes = [];
        foreach (self::ROUTED as $language => $slug) {
            $list = [];
            foreach (range(1, self::ROUTE_SLOTS) as $n) {
                $value = $state["route_{$slug}_{$n}"] ?? null;
                if (is_string($value) && SttProviderKey::tryFrom($value) !== null && ! in_array($value, $list, true)) {
                    $list[] = $value;
                }
            }
            $routes[$language] = $list !== [] ? $list : LanguageRouter::defaultsFor($language);
        }

        return $routes;
    }

    /**
     * "Check relay": asks the relay at the address in the form (saved or not) and shows how it answered. Guarded like
     * every relay check (RelayHealth::probe: public addresses only, pinned, no redirects) and limited to 6 a minute.
     */
    public function checkRelay(): void
    {
        $key = 'check-relay:'.auth()->id();
        if (! Limits::take($key, 6, 60)) {
            Notification::make()->title('Wait a moment')->body('Check the relay again in '.RateLimiter::availableIn($key).' seconds.')->warning()->send();

            return;
        }
        $typed = trim((string) ($this->data['relay_url'] ?? ''));
        $url = RelayToken::url($typed);
        if ($url === null) {
            Notification::make()->title('No relay to check')->body($typed === '' ? 'Enter the relay\'s address first.' : 'Enter the relay\'s host name, such as relay.example.com.')->warning()->send();

            return;
        }
        $host = (string) parse_url($url, PHP_URL_HOST);
        // The check is remembered for the saved address only: a typed one is asked, not remembered.
        $result = app(SettingsRepository::class)->get('relay.url') === $host ? app(RelayHealth::class)->check() : RelayHealth::probe($host);
        if ($result['ok']) {
            Notification::make()->title('The relay is up')->body("{$host} answered in {$result['ms']} ms".($result['version'] !== null ? " (version {$result['version']})." : '.'))->success()->send();
        } else {
            Notification::make()->title('The relay is down')->body("{$host}: ".($result['error'] ?? 'no answer.').' Call Assistant sessions are refused until it answers again (the apps say so); Shared hosting is for emergencies only.')->danger()->send();
        }
    }

    /** How long a save waits at most for the mails about a changed mail server, all of them together. */
    private const TELL_SECONDS = 5;

    /** What a save of a mail server without encryption on a public host answers. */
    private const PLAIN_SMTP_REFUSED = 'Without encryption only for a server on this machine or a private network: localhost, a private IP address such as 10.0.0.5, or a name without dots.';

    /** What a save that changes the mail server answers without a recent "Confirm it's you". */
    private const MAIL_PROOF_NEEDED = 'Press "Confirm it\'s you" under the email settings, then save again: changing the mail server, its password or the From address needs it.';

    /** What is wrong with the mail and what to do, while the site cannot send any (MailWatch), for a super admin. */
    private static function mailReason(): ?string
    {
        $user = auth()->user();

        return $user instanceof User && $user->is_super_admin ? match (app(MailWatch::class)->why()) {
            MailWatch::SIGN_IN => 'The mail server refuses the password. Type the new password, then press Save settings.',
            MailWatch::AWAY => 'The mail server does not answer. Look at the server name and the port.',
            MailWatch::ENCRYPTION => 'The encryption does not fit the mail server. Look at the port and the encryption.',
            MailWatch::EVERYBODY => 'The mail server lets us in, but refuses every mail. Ask the mail provider whether the mailbox is blocked or over its limit, then send a test email.',
            MailWatch::SENDER => 'The mail server does not accept the From address. Type the address of this mailbox, then press Save settings.',
            default => null,
        } : null;
    }

    /**
     * Whether the signed-in staff member may change the mail server and its password (SW-23): the stored password goes
     * to that server, and so does every sign-in code, so it takes the provider keys permission, not only settings.
     */
    private static function mayChangeMailServer(): bool
    {
        return StaffAccess::can('credentials.manage');
    }

    /**
     * Whether the server of [$values] may be used: with encryption, or without it only on this machine or a private
     * network (plain AUTH sends the password in clear).
     *
     * @param  array<string, mixed>  $values
     */
    private static function encryptionAllowed(array $values): bool
    {
        [$host, , , $encryption] = MailSettings::server($values);

        return $encryption !== 'none' || $host === '' || MailSettings::isPrivateHost($host);
    }

    /**
     * What a save does to the mail server: null for staff who may not change it (its fields are locked, and an imported
     * file cannot change it either), else its values, a new password or none, whether the stored one goes, and whether
     * any of that changes the server. A change needs encryption (except on a private network), else nothing is saved, and a
     * "Confirm it's you" from the last 10 minutes (persist()).
     *
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $before
     * @return array{values: array<string, mixed>, password: ?string, forget: bool, changed: bool}|null
     */
    private function mailServerChange(array $state, array $before): ?array
    {
        if (! self::mayChangeMailServer()) {
            return null;
        }
        $values = [
            'mail.host' => filled($state['mail_host'] ?? null) ? mb_strtolower(trim((string) $state['mail_host'])) : null,
            'mail.port' => (int) ($state['mail_port'] ?? 587) ?: 587,
            'mail.encryption' => isset(MailSettings::ENCRYPTIONS[$state['mail_encryption'] ?? '']) ? $state['mail_encryption'] : 'tls',
            'mail.username' => filled($state['mail_username'] ?? null) ? trim((string) $state['mail_username']) : null,
            'mail.from_address' => filled($state['mail_from_address'] ?? null) ? trim((string) $state['mail_from_address']) : null,
        ];
        $password = filled($state['mail_password'] ?? null) ? (string) $state['mail_password'] : null;
        $forget = $password === null && (bool) ($state['mail_password_forget'] ?? false) && app(CredentialVault::class)->has(...MailSettings::VAULT);
        $changed = MailSettings::server($values) !== MailSettings::server($before) || $password !== null || $forget
            || $values['mail.from_address'] !== ($before['mail.from_address'] ?? null);
        if ($changed && ! self::encryptionAllowed($values)) {
            throw ValidationException::withMessages(['data.mail_encryption' => self::PLAIN_SMTP_REFUSED]);
        }

        return ['values' => $values, 'password' => $password, 'forget' => $forget, 'changed' => $changed];
    }

    /**
     * Saves [$change] (mailServerChange()): the server's values and its password in the credential vault (its change is
     * in the audit log there). The super admins were told before anything was saved (persist()).
     *
     * @param  array{values: array<string, mixed>, password: ?string, forget: bool, changed: bool}|null  $change
     */
    private function saveMailServer(SettingsRepository $settings, ?array $change): void
    {
        if ($change === null) {
            return;
        }
        $settings->setMany($change['values']);
        $vault = app(CredentialVault::class);
        [$provider, $key] = MailSettings::VAULT;
        if ($change['password'] !== null) {
            $vault->put($provider, $key, $change['password'], (int) auth()->id());
        } elseif ($change['forget']) {
            $vault->forget($provider, $key);
        }
    }

    /**
     * The email to every super admin about a mail server change, sent at once through the server and sender it was
     * before, as nothing new is saved yet (a server that cannot send does not stop the save); the same in their bell,
     * which needs no mail server; and the change in the audit log. The save does not ask a mail server that is known to be
     * away or to refuse our sign-in (MailWatch), and waits for any other at most TELL_SECONDS: this is often the very save that
     * puts it right.
     *
     * @param  array<string, mixed>  $before
     * @param  array{values: array<string, mixed>, password: ?string, forget: bool, changed: bool}  $change
     */
    private function tellSuperAdmins(array $before, array $change): void
    {
        $user = auth()->user();
        $by = $user instanceof User ? "{$user->name} ({$user->email})" : 'Someone';
        $name = function (array $settings): string {
            [$host, $port, $user, $encryption] = MailSettings::server($settings);

            return $host === '' ? 'the server\'s own mailer (its .env file)' : "{$host}:{$port} (".($user === '' ? 'no user' : "user {$user}").", {$encryption})";
        };
        [$from, $to] = [$name($before), $name($change['values'])];
        $at = now()->utc()->format('j M Y, H:i').' UTC';
        // Every part that changed is named: a new password must not hide a new sender, or the other way round.
        $sender = fn (array $settings): string => filled($settings['mail.from_address'] ?? null) ? (string) $settings['mail.from_address'] : 'the server\'s own (its .env file)';
        [$senderBefore, $senderAfter] = [$sender($before), $sender($change['values'])];
        $parts = array_values(array_filter([
            MailSettings::server($before) !== MailSettings::server($change['values']) ? "the mail server (it was {$from}; it is now {$to})" : null,
            $change['password'] !== null ? 'the password of the mail server' : null,
            $change['forget'] ? 'the stored password of the mail server (there is none now)' : null,
            $senderBefore !== $senderAfter ? "the sender of every email (it was {$senderBefore}; it is now {$senderAfter})" : null,
        ]));
        $line = "{$by} changed ".implode(', and ', $parts)." on {$at}. The mail server is {$to}.";
        app(AuditLog::class)->record('mail_server_changed', (int) auth()->id(), null, Str::limit("Mail server: {$from} → {$to}; sender: {$senderBefore} → {$senderAfter}", 250, '…'),
            ['from' => $from, 'to' => $to, 'sender_before' => $senderBefore, 'sender_after' => $senderAfter, 'password_changed' => $change['password'] !== null, 'password_removed' => $change['forget']]);
        $mail = new MailServerChangedMail($line, self::getUrl(['tab' => 'email'], panel: 'admin'));
        $admins = User::query()->where('is_super_admin', true)->get();
        foreach ($admins as $admin) {
            app(ActivityFeed::class)->post($admin, ActivityFeed::SERVER_PROBLEM, 'The mail server was changed', $line, null, 'heroicon-o-shield-exclamation', url: $mail->url, actor: $user instanceof User ? $user : null);
        }
        app(MailSettings::class)->apply(); // the server it was, still saved
        app(MailSettings::class)->within(self::TELL_SECONDS, static function () use ($admins, $mail): void {
            foreach ($admins as $admin) {
                // Only then: whatever else is wrong, the warning is tried, so that nobody can keep it back.
                if (in_array(app(MailWatch::class)->why(), [MailWatch::SIGN_IN, MailWatch::AWAY], true)) {
                    Log::warning('Mail server change email not sent: the site cannot send mail');

                    break;
                }
                try {
                    Mail::to($admin->email)->sendNow(clone $mail);
                } catch (Throwable $e) {
                    Log::warning('Mail server change email not sent', ['admin' => $admin->id, 'error' => $e::class]);
                    if ($e->getCode() === 0) {
                        break; // No answer in time: the next one would wait for the same.
                    }
                }
            }
        });
    }

    /** "Confirm it's you" before a save that needs it (needsProof()): after the proof, the page saves. */
    public function confirmItsYouAction(): Action
    {
        return Action::make('confirmItsYou')->modalHeading('Confirm it\'s you')
            ->modalDescription(fn (): string => 'Needed to change these settings, for 10 minutes. '.ConfirmItsYou::line())
            ->modalSubmitActionLabel('Save')->modalWidth('md')
            ->beforeFormFilled(fn () => ConfirmItsYou::sendCode())
            ->schema([ConfirmItsYou::field()])
            ->action(function (array $data, Schema $schema): void {
                ConfirmItsYou::confirm($data, $schema);
                $this->save(app(SettingsRepository::class));
            });
    }

    /**
     * The spend limits as [$state] would save them: the server's monthly limits and when AI stops, the live sessions
     * one person may have open and whether one that never reports counts, the prices the US$ limit counts with, the
     * monthly AI budgets, the dearer engine for Arabic and the plan's limits. A change needs a "Confirm it's you" from the
     * last 10 minutes: with someone else's staff session, emptying a limit or setting a price to 0 would open spending
     * without a limit.
     *
     * @param  array<string, mixed>  $state
     * @return array<string, int|float|bool|null>
     */
    private static function spendLimits(array $state): array
    {
        $int = fn (string $key): ?int => filled($state[$key] ?? null) ? (int) $state[$key] : null;
        $prices = self::pricesFromState($state);
        $limits = [];
        foreach (self::priceFields() as $field => [$provider, $useCase]) {
            $limits[$field] = $prices[$provider][$useCase];
        }

        return [...$limits,
            'monthly_minutes' => $int('monthly_minutes'),
            'monthly_usd' => filled($state['monthly_usd'] ?? null) ? round((float) $state['monthly_usd'], 2) : null,
            'ai_stop_percent' => filled($state['ai_stop_percent'] ?? null) ? max(1, min(100, (int) $state['ai_stop_percent'])) : 90,
            'open_live_sessions' => filled($state['open_live_sessions'] ?? null)
                ? max(SttGrants::MIN_OPEN, min(SttGrants::MAX_OPEN, (int) $state['open_live_sessions'])) : SttGrants::DEFAULT_OPEN,
            'charge_unreported' => (bool) ($state['charge_unreported'] ?? true),
            'short_grants' => (bool) ($state['short_grants'] ?? false),
            'require_reports_all' => (bool) ($state['require_reports_all'] ?? false),
            'grants_per_hour_free' => self::perHourValue($state['grants_per_hour_free'] ?? null, SttGrants::DEFAULT_HOUR_FREE),
            'grants_per_hour_paid' => self::perHourValue($state['grants_per_hour_paid'] ?? null, SttGrants::DEFAULT_HOUR_PAID),
            'count_open_streams' => (bool) ($state['count_open_streams'] ?? false),
            'open_streams_assemblyai' => EngineRoom::whole($state['open_streams_assemblyai'] ?? null, EngineRoom::MIN),
            'open_streams_soniox' => EngineRoom::whole($state['open_streams_soniox'] ?? null, EngineRoom::MIN) ?? EngineRoom::DEFAULTS['soniox'],
            'open_streams_reserve' => EngineRoom::whole($state['open_streams_reserve'] ?? null, 0) ?? EngineRoom::DEFAULT_RESERVE,
            'client_ai_monthly_usd' => max(0.0, min(1000.0, (float) ($state['client_ai_monthly_usd'] ?? 5.0))),
            'views_monthly_usd' => filled($state['views_monthly_usd'] ?? null) ? max(0.5, min(1000.0, round((float) $state['views_monthly_usd'], 2))) : null,
            'screens_describe_monthly' => filled($state['screens_describe_monthly'] ?? null) ? max(1, min(1_000_000, (int) $state['screens_describe_monthly'])) : null,
            'arabic_premium' => (bool) ($state['arabic_premium'] ?? false),
            'live_translate_monthly_usd' => filled($state['live_translate_monthly_usd'] ?? null) ? max(0.0, round((float) $state['live_translate_monthly_usd'], 2)) : null,
            'plan_monthly_minutes' => $int('plan_monthly_minutes'),
            'plan_storage_gb' => $int('plan_storage_gb'),
            'plan_max_devices' => $int('plan_max_devices'),
        ];
    }

    /**
     * The first spend limit [$state] changes from the stored settings [$before] and the plan, or null for none.
     *
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $before
     */
    private function spendChange(array $state, array $before): ?string
    {
        $now = self::spendLimits([...self::formState($before), ...self::planState()]);
        foreach (self::spendLimits($state) as $field => $value) {
            if ($value !== $now[$field]) {
                return $field;
            }
        }
        // A feature turned off now (AiOff) comes back on only after the same proof, as spending again; turning one off
        // needs none, so a stop is quick.
        $off = array_intersect(array_keys(AiOff::FEATURES), is_array($before[AiOff::SETTING] ?? null) ? $before[AiOff::SETTING] : []);
        if (array_diff($off, (array) ($state['ai_off'] ?? [])) !== []) {
            return 'ai_off';
        }

        return null;
    }

    /**
     * The settings that change without "Confirm it's you": the wording (the sender's name, the bookmark tags, how unsure
     * words are marked), and the features turned off, as a stop never waits (spendChange() asks for one turned back on).
     * Every other setting asks, one added later too until it is named here.
     */
    private const NO_PROOF = ['mail.from_name', 'markers.tags', 'unsure.style', 'unsure.threshold', 'unsure.note', AiOff::SETTING];

    /**
     * Whether saving [$state] needs a "Confirm it's you" from the last 10 minutes: it changes a spend limit
     * (spendChange()) or a setting that is not in NO_PROOF. The settings are compared as they are saved, so a value an
     * older version stored in another form is no change.
     *
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $before
     */
    private function needsProof(array $state, array $before): bool
    {
        if ($this->spendChange($state, $before) !== null) {
            return true;
        }
        $now = $this->values(self::formState($before), $before);
        foreach ($this->values($state, $before) as $key => $value) {
            if (! in_array($key, self::NO_PROOF, true) && json_encode($value) !== json_encode($now[$key])) {
                return true;
            }
        }

        return false;
    }

    public function save(SettingsRepository $settings): void
    {
        // The privacy page says Europe: another place is asked about first, in a window that takes the code too.
        if ($this->leavesEurope($this->form->getState()['assemblyai_region'])) {
            $this->mountAction('otherRegion');

            return;
        }
        // Nothing is saved yet when the change needs "Confirm it's you": the window asks for it, then saves.
        if (! $this->persist($settings)) {
            $this->mountAction('confirmItsYou');

            return;
        }

        Notification::make()->title('Settings saved')->success()->send();
    }

    /**
     * The settings as [$state] saves them, by their keys (the mail server's own: mailServerChange()).
     *
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $before
     * @return array<string, mixed>
     */
    private function values(array $state, array $before): array
    {
        $spend = self::spendLimits($state);

        return [
            'retention_days' => (int) $state['retention_days'],
            'trash.keep_hours' => (int) $state['trash_keep_hours'],
            'retention.dry_run' => (bool) ($state['retention_dry_run'] ?? true),
            'provider.live_captions' => $state['provider_live_captions'],
            'provider.dictation' => $state['provider_dictation'],
            'provider.final_transcript' => $state['provider_final_transcript'],
            'provider.voice_note' => $state['provider_voice_note'],
            'captions.channels' => $state['captions_channels'],
            'default_language' => LanguageChoice::normalize($state['default_language'] ?? null),
            'languages.auto_more' => array_values(array_intersect(array_keys(LanguageChoice::MORE), (array) ($state['languages_auto_more'] ?? []))),
            'languages.auto_fallback' => LanguageChoice::normalize($state['languages_auto_fallback'] ?? null) ?? 'ur',
            'accuracy.double_check' => (bool) ($state['double_check'] ?? false),
            'accuracy.double_check_clients' => (bool) ($state['double_check_clients'] ?? true),
            'accuracy.double_check_short' => (bool) ($state['double_check_short'] ?? true),
            'arabic.dialect' => array_key_exists((string) ($state['arabic_dialect'] ?? ''), DialectHint::OPTIONS) ? $state['arabic_dialect'] : null,
            'client_ai.monthly_usd' => $spend['client_ai_monthly_usd'],
            'claude.model' => in_array($state['claude_model'] ?? null, array_keys(self::CLAUDE_MODELS), true) ? $state['claude_model'] : 'claude-sonnet-5-5',
            'views.short_model' => in_array($state['views_short_model'] ?? null, array_keys(self::CLAUDE_MODELS), true) ? $state['views_short_model'] : null,
            'views.monthly_usd' => $spend['views_monthly_usd'],
            'views.max_chars' => filled($state['views_max_chars'] ?? null) ? max(1000, min(1_000_000, (int) $state['views_max_chars'])) : TranscriptViews::DEFAULT_MAX_CHARS,
            'views.edit_wait_seconds' => filled($state['views_edit_wait_seconds'] ?? null) ? max(0, min(TranscriptViews::MAX_EDIT_WAIT_SECONDS, (int) $state['views_edit_wait_seconds'])) : TranscriptViews::DEFAULT_EDIT_WAIT_SECONDS,
            'screens.describe' => (bool) ($state['screens_describe'] ?? true),
            ScreenDescriptions::MONTHLY_SETTING => $spend['screens_describe_monthly'],
            'views.default_ur' => in_array($state['views_default_ur'] ?? null, ['original', 'roman', 'urdu', 'english'], true) ? $state['views_default_ur'] : 'roman',
            'views.default_en' => in_array($state['views_default_en'] ?? null, ['original', 'urdu'], true) ? $state['views_default_en'] : 'original',
            'views.default_ar' => in_array($state['views_default_ar'] ?? null, ['original', 'english', 'urdu'], true) ? $state['views_default_ar'] : 'original',
            'unsure.style' => in_array($state['unsure_style'] ?? null, UnsureMarkers::STYLES, true) ? $state['unsure_style'] : 'brackets',
            'unsure.threshold' => is_numeric($state['unsure_threshold'] ?? null) ? max(0.05, min(0.95, (float) $state['unsure_threshold'])) : 0.5,
            'unsure.note' => (bool) ($state['unsure_note'] ?? true),
            'vocabulary.keyterms' => KeytermPolicy::sanitize((array) ($state['vocabulary_keyterms'] ?? [])),
            'vocabulary.replacements' => TextReplacements::rules(array_values((array) ($state['vocabulary_replacements'] ?? []))),
            'display.timezone' => in_array($state['display_timezone'] ?? null, timezone_identifiers_list(), true) ? $state['display_timezone'] : 'UTC',
            'abuse.hours_per_day' => max(1, min(168, (int) ($state['abuse_hours_per_day'] ?? UnusualUsage::DEFAULT_HOURS))),
            'console.members' => (bool) ($state['console_members'] ?? true),
            'mail.from_name' => filled($state['mail_from_name'] ?? null) ? trim((string) $state['mail_from_name']) : null,
            'support.email' => filled($state['support_email'] ?? null) ? mb_strtolower(trim((string) $state['support_email'])) : null,
            'assemblyai.region' => $this->regionToSave($state['assemblyai_region']),
            'assemblyai.streaming_model' => AssemblyAiDriver::storedStreamingModel($state['assemblyai_streaming_model'] ?? null),
            'assemblyai.fast_english' => (bool) ($state['assemblyai_fast_english'] ?? false),
            'assemblyai.streaming_mode' => $state['assemblyai_streaming_mode'],
            // Hidden under Balanced and Most accurate, the field is not in getState(): keep the value the form holds
            // (the stored one, or an imported file's), else the stored one, never the default.
            'assemblyai.fastest_min_silence_ms' => AssemblyAiDriver::fastestMinSilence($state['assemblyai_fastest_min_silence_ms']
                ?? $this->form->getRawState()['assemblyai_fastest_min_silence_ms'] ?? $before['assemblyai.fastest_min_silence_ms'] ?? null),
            'assemblyai.async_models' => EngineNames::currentList($state['assemblyai_async_models'] ?? []) ?: SettingsRepository::DEFAULTS['assemblyai.async_models'],
            StreamingStarts::SETTING => (int) ($state['assemblyai_streaming_starts_per_minute'] ?? StreamingStarts::ACCOUNT_DEFAULT),
            'groq.plan' => isset(GroqPacer::PLANS[$state['groq_plan'] ?? '']) ? $state['groq_plan'] : GroqPacer::DEFAULT_PLAN,
            SettingsRepository::GEMINI_HEARS => (bool) ($state['gemini_hears'] ?? false),
            'gemini.model' => GeminiDriver::modelOr($state['gemini_model'] ?? null),
            ...collect(ChangeSwitch::CHANGES)->map(fn (array $row, string $change): string => ChangeSwitch::choice($state[ChangeSwitch::field($change)] ?? $before[$change] ?? null))->all(),
            SettingsRepository::ELEVENLABS_HEARS => (bool) ($state['elevenlabs_hears'] ?? false),
            'elevenlabs.base_url' => rtrim((string) $state['elevenlabs_base_url'], '/'),
            'elevenlabs.model_id' => $state['elevenlabs_model_id'],
            'azure.region' => $state['azure_region'] ?: null,
            'azure.endpoint' => filled($state['azure_endpoint'] ?? null) ? rtrim((string) $state['azure_endpoint'], '/') : null,
            'azure.model' => $state['azure_model'],
            'whisper.base_url' => filled($state['whisper_base_url'] ?? null) ? rtrim((string) $state['whisper_base_url'], '/') : null,
            'whisper.chunk_seconds' => (int) ($state['whisper_chunk_seconds'] ?: 600),
            'whisper.vad' => (bool) ($state['whisper_vad'] ?? true),
            'app.pins' => array_values(array_filter((array) ($state['app_pins'] ?? []))),
            'budget.monthly_minutes' => $spend['monthly_minutes'],
            'budget.monthly_usd' => $spend['monthly_usd'],
            'budget.warn_percent' => filled($state['warn_percent'] ?? null) ? (int) $state['warn_percent'] : 80,
            'budget.ai_stop_percent' => $spend['ai_stop_percent'],
            AiOff::SETTING => array_values(array_intersect(array_keys(AiOff::FEATURES), (array) ($state['ai_off'] ?? []))),
            SttGrants::SETTING => $spend['open_live_sessions'],
            SttGrants::CHARGE_SETTING => $spend['charge_unreported'],
            SttGrants::SHORT_SETTING => $spend['short_grants'],
            SttGrants::REPORTS_SETTING => $spend['require_reports_all'],
            SttGrants::HOUR_SETTING_FREE => $spend['grants_per_hour_free'],
            SttGrants::HOUR_SETTING_PAID => $spend['grants_per_hour_paid'],
            EngineRoom::SETTING => $spend['count_open_streams'],
            EngineRoom::setting('assemblyai') => $spend['open_streams_assemblyai'],
            EngineRoom::setting('soniox') => $spend['open_streams_soniox'],
            EngineRoom::RESERVE_SETTING => $spend['open_streams_reserve'],
            'budget.prices' => self::pricesFromState($state),
            'markers.tags' => SessionMarkers::presets($state['marker_tags'] ?? []),
            'live_translate.game_target' => array_key_exists($state['live_translate_game_target'] ?? '', self::LIVE_TRANSLATE_LANGUAGES) ? $state['live_translate_game_target'] : 'en',
            'live_translate.game_spoken' => array_values(array_intersect(array_keys(self::LIVE_TRANSLATE_LANGUAGES), (array) ($state['live_translate_game_spoken'] ?? []))),
            'live_translate.game_speed' => array_key_exists($state['live_translate_game_speed'] ?? '', self::LIVE_TRANSLATE_SPEEDS) ? $state['live_translate_game_speed'] : 'fastest',
            'live_translate.monthly_usd' => $spend['live_translate_monthly_usd'],
            'live_translate.watch_target' => array_key_exists($state['live_translate_watch_target'] ?? '', self::LIVE_TRANSLATE_LANGUAGES) ? $state['live_translate_watch_target'] : 'ur',
            'live_translate.watch_speed' => array_key_exists($state['live_translate_watch_speed'] ?? '', self::LIVE_TRANSLATE_SPEEDS) ? $state['live_translate_watch_speed'] : 'balanced',
            'routing.final' => self::routingFromState($state),
            'routing.urdu_wait_hours' => EngineWait::clampHours($state['urdu_wait_hours'] ?? null),
            'routing.in_person_speakers' => (bool) ($state['in_person_speakers'] ?? true),
            // Only Arabic has a switch: any other language stored there stays.
            'routing.open_premium_for' => [...($spend['arabic_premium'] ? ['ar'] : []), ...array_values(array_diff(self::openPremiumLanguages($before), ['ar']))],
            'assist.connection' => isset(AssistTransport::CHOICES[$state['assist_connection'] ?? '']) ? $state['assist_connection'] : AssistTransport::DEFAULT,
            'assist.hedge_after_ms' => filled($state['hedge_after_ms'] ?? null) ? max(0, min(HedgeTiming::OVERRIDE_MAX_MS, (int) $state['hedge_after_ms'])) : null,
            'relay.url' => filled($state['relay_url'] ?? null) && RelayToken::url((string) $state['relay_url']) !== null
                ? (string) parse_url((string) RelayToken::url((string) $state['relay_url']), PHP_URL_HOST)
                : null,
        ];
    }

    /**
     * Saves the page, or an imported file put in it with the file's sign-up settings, which are not on the page
     * ([$signUp], SettingsTransfer::signUp()). False when the change needs "Confirm it's you" first (needsProof(), and the
     * mail server's: mailServerChange()): then nothing is saved, emailed or logged.
     *
     * @param  array<string, mixed>  $signUp
     */
    private function persist(SettingsRepository $settings, array $signUp = []): bool
    {
        $state = $this->form->getState();
        $before = $settings->all();
        // Checked before the code is asked for and before anything is saved: a change of the mail server may be refused.
        $mail = $this->mailServerChange($state, $before);
        $mailChanges = $mail !== null && $mail['changed'];
        if (! WebProof::fresh() && ($signUp !== [] || $mailChanges || $this->needsProof($state, $before))) {
            return false;
        }
        $spend = self::spendLimits($state);
        if ($mailChanges) {
            // The last guard, should the proof run out at this very moment.
            WebProof::fresh() || throw ValidationException::withMessages(['data.mail_host' => self::MAIL_PROOF_NEEDED]);
            // Told before anything is saved, so the email goes with the server and sender as they were.
            $this->tellSuperAdmins($before, $mail);
        }
        // Since 2026-11-18 the Universal-Streaming models are no longer offered (gone from AssemblyAI's docs): a server
        // that still stores one has been reading it as Universal-3.6 Pro; this save writes that down, and says so.
        $oldModel = $before['assemblyai.streaming_model'] ?? null;
        if (is_string($oldModel) && $oldModel !== AssemblyAiDriver::STREAMING_MODEL) {
            app(AuditLog::class)->record('settings_changed', (int) auth()->id(), null,
                Str::limit("AssemblyAI streaming model {$oldModel} is no longer offered: read as Universal-3.6 Pro", 250, '…'),
                ['keys' => ['assemblyai.streaming_model'], 'from' => $oldModel, 'to' => AssemblyAiDriver::STREAMING_MODEL]);
        }
        $said = SonioxFirstOnSite::languages();
        $settings->setMany([...$this->values($state, $before), ...$signUp]);
        // The Privacy Policy says it from this moment on, and shows today as its day.
        SonioxFirstOnSite::remember($said);
        $this->saveMailServer($settings, $mail);
        $this->data['mail_password'] = null;
        $this->data['mail_password_forget'] = false;
        $this->testedNotSaved = false;
        app(MailSettings::class)->apply();
        if ($mail !== null) {
            // Also when nothing of it was changed here: the password may have been put right at the provider.
            app(MailWatch::class)->settingsSaved();
        }
        // Plan limits live on the plan of the current workspace, not in settings (never exported).
        $gb = $spend['plan_storage_gb'];
        app(PlanLimits::class)->plan((int) CurrentWorkspace::id())->update([
            'monthly_minutes' => $spend['plan_monthly_minutes'],
            'storage_bytes' => $gb === null ? null : $gb * 1024 ** 3,
            'max_devices' => $spend['plan_max_devices'],
        ]);
        // Since v1.5 the audit log names what changed (the keys only: values stay in the settings).
        $after = $settings->all();
        // A list saved in another order (ticked languages) is the same setting.
        $same = function (mixed $value): string {
            if (is_array($value) && array_is_list($value) && array_filter($value, 'is_array') === []) {
                sort($value);
            }

            return (string) json_encode($value);
        };
        $changed = array_values(array_filter(array_keys($after), fn (string $key): bool => $same($before[$key] ?? null) !== $same($after[$key])));
        // Call Assistant's connection gets its own entry, naming the choice and the relay before and after.
        if (array_intersect($changed, ['assist.connection', 'relay.url']) !== []) {
            $describe = fn (array $all): string => (AssistTransport::CHOICES[$all['assist.connection'] ?? ''] ?? AssistTransport::CHOICES[AssistTransport::DEFAULT])
                .' ('.(is_string($all['relay.url'] ?? null) ? $all['relay.url'] : 'no relay').')';
            app(AuditLog::class)->record('assist_connection_changed', (int) auth()->id(), null, Str::limit('Call Assistant connection: '.$describe($before).' → '.$describe($after), 250, '…'), [
                'from' => ['connection' => $before['assist.connection'] ?? null, 'relay' => $before['relay.url'] ?? null],
                'to' => ['connection' => $after['assist.connection'], 'relay' => $after['relay.url']],
            ]);
        }
        if ($changed !== []) {
            app(AuditLog::class)->record('settings_changed', (int) auth()->id(), null, Str::limit('Settings changed: '.implode(', ', $changed), 250, '…'), ['keys' => $changed]);
        }

        return true;
    }

    /** @return array{plan_monthly_minutes: int|null, plan_storage_gb: int|null, plan_max_devices: int|null} */
    private static function planState(): array
    {
        $plan = app(PlanLimits::class)->plan((int) CurrentWorkspace::id());

        return [
            'plan_monthly_minutes' => $plan->monthly_minutes,
            'plan_storage_gb' => $plan->storage_bytes === null ? null : (int) round($plan->storage_bytes / 1024 ** 3),
            'plan_max_devices' => $plan->max_devices,
        ];
    }

    private static function planDescription(): string
    {
        $plan = app(PlanLimits::class)->plan((int) CurrentWorkspace::id());
        $count = TestWorkspaces::leaveOut($plan->workspaces(), 'id')->count();

        return "The \"{$plan->name}\" plan of this workspace".($count > 1 ? " (shared by {$count} workspaces)" : '').'. Leave a limit empty for none. No billing: this only caps use. Every plan, its features and which workspace is on it: System → Plans.';
    }

    /**
     * @param  array<string, mixed>  $state
     * @return array<string, array<string, float>>
     */
    private static function pricesFromState(array $state): array
    {
        $prices = [];
        foreach (self::priceFields() as $field => [$provider, $useCase]) {
            $prices[$provider][$useCase] = round((float) ($state[$field] ?? 0), 4);
        }

        return $prices;
    }

    /** An hourly live-session limit as stored: 10 to 500, [$default] when empty or not a number. */
    private static function perHourValue(mixed $value, int $default): int
    {
        return is_numeric($value) ? max(SttGrants::MIN_HOUR, min(SttGrants::MAX_HOUR, (int) $value)) : $default;
    }
}
