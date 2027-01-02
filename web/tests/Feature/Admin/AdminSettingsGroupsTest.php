<?php

declare(strict_types=1);

use App\Enums\SttUseCase;
use App\Filament\Admin\Pages\Settings;
use App\Models\AuditEvent;
use App\Models\Setting;
use App\Services\CredentialVault;
use App\Services\SettingsRepository;
use App\Services\SettingsSearch;
use App\Services\SettingsTransfer;
use App\Services\Workspaces\ChangeSwitch;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Admin\Support\AdminTestHelpers;

uses(AdminTestHelpers::class);

beforeEach(function () {
    $this->provesOnSignIn = true; // admin changes ask Confirm it's you (AdminProofTest)
    Filament::setCurrentPanel('app');
});

function adminGroupsPage($test)
{
    return $test->panelComponent(Settings::class);
}

function adminSettingsFile(array $settings, string $format = SettingsTransfer::FORMAT): UploadedFile
{
    return UploadedFile::fake()->createWithContent('settings.json', json_encode(['format' => $format, 'version' => 1, 'settings' => $settings]));
}

// --- Groups and search (B19) -------------------------------------------------------------------------------------

it('names the groups like the desktop app and the phone', function () {
    expect(array_values(SettingsSearch::GROUPS))->toBe(['General', 'Recording', 'Captions', 'Dictation', 'Privacy & security', 'Devices', 'Storage', 'Game translate', 'Watch translate', 'Email', 'About']);
});

it('puts every section in a group and gives each group at least one section', function () {
    foreach (SettingsSearch::SECTIONS as [$group]) {
        expect(SettingsSearch::GROUPS)->toHaveKey($group);
    }
    foreach (array_keys(SettingsSearch::GROUPS) as $group) {
        expect(collect(SettingsSearch::SECTIONS)->contains(fn (array $section): bool => $section[0] === $group))->toBeTrue();
    }
});

it('shows the group tabs and opens on General', function () {
    $this->signInAsAdmin();

    $page = adminGroupsPage($this)->assertSet('activeTab', 'general')->assertSee('Search settings', false);
    foreach (SettingsSearch::GROUPS as $label) {
        $page->assertSee($label);
    }
});

it('shows one group at a time', function (string $group, string $see, string $dontSee) {
    $this->signInAsAdmin();

    adminGroupsPage($this)->set('activeTab', $group)->assertSee($see)->assertDontSee($dontSee);
})->with([
    'general' => ['general', 'Language & time', 'Monthly limit (minutes)'],
    'recording' => ['recording', 'Bookmark tags', 'Language & time'],
    'captions' => ['captions', 'Live caption channels', 'Bookmark tags'],
    'dictation' => ['dictation', 'Dictation', 'Live caption channels'],
    'privacy' => ['privacy', 'Server certificate pins', 'Dictation engine'],
    'devices' => ['devices', 'Open Devices', 'Server certificate pins'],
    'storage' => ['storage', 'Monthly limit (minutes)', 'Open Devices'],
    'email' => ['email', 'SMTP server', 'Monthly limit (minutes)'],
    'about' => ['about', 'never holds API keys', 'SMTP server'],
]);

it('matches a setting by its name, a keyword or its group', function () {
    expect(SettingsSearch::results('retention'))->toBe(['retention'])
        ->and(SettingsSearch::results('passkeys'))->toBe(['access'])
        ->and(SettingsSearch::results('USD budget'))->toBe(['limit'])
        ->and(SettingsSearch::results('captions'))->toBe(['captions'])
        ->and(SettingsSearch::results('devices'))->toBe(['devices'])
        ->and(SettingsSearch::results('  Time   ZONE '))->toBe(['language'])
        ->and(SettingsSearch::results('quota'))->toBe(['plan'])
        ->and(SettingsSearch::results('banana'))->toBe([])
        ->and(SettingsSearch::results('   '))->toBe([])
        ->and(SettingsSearch::matches('', 'limit'))->toBeTrue()
        ->and(SettingsSearch::matches(null, 'limit'))->toBeTrue()
        ->and(SettingsSearch::matches('banana', 'limit'))->toBeFalse();
});

it('counts the matches per group for the tab badges', function () {
    // The engine, the engine-per-language list (Groq Whisper), Groq (Whisper large-v3, since v1.5) and whisper.cpp.
    expect(SettingsSearch::count('whisper', 'recording'))->toBe(4)
        ->and(SettingsSearch::count('whisper', 'general'))->toBe(0)
        ->and(SettingsSearch::count('', 'recording'))->toBe(0)
        ->and(SettingsSearch::firstGroup('limit'))->toBe('storage')
        ->and(SettingsSearch::firstGroup('banana'))->toBeNull();
});

it('jumps to the first group with a match while typing in the search box', function (string $query, string $group) {
    $this->signInAsAdmin();

    adminGroupsPage($this)->set('data.settings_search', $query)->assertSet('activeTab', $group);
})->with([
    ['passkeys', 'privacy'],
    ['monthly budget', 'storage'],
    ['bookmark tags', 'recording'],
    ['export', 'about'],
    ['voice typing', 'dictation'],
]);

it('stays where it is when nothing matches', function () {
    $this->signInAsAdmin();

    adminGroupsPage($this)->set('activeTab', 'storage')->set('data.settings_search', 'banana')->assertSet('activeTab', 'storage');
});

it('hides the sections that do not match the search and shows the ones that do', function () {
    $this->signInAsAdmin();

    $hiddenSections = fn (string $html): int => preg_match_all('/<div hidden="hidden" style="display: none;"[^>]*class="fi-sc-section"/', $html);

    $page = adminGroupsPage($this);
    expect($hiddenSections($page->html()))->toBe(0);

    $page->set('data.settings_search', 'time zone');
    $html = $page->html();
    // General's other sections (Vocabulary, Live Assist connection) hide.
    expect($hiddenSections($html))->toBe(2)
        ->and($html)->toContain('Language &amp; time');

    $page->set('data.settings_search', '');
    expect($hiddenSections($page->html()))->toBe(0);
});

it('does not save the search words and does not lose settings while searching', function () {
    $this->signInAsAdmin();

    adminGroupsPage($this)->set('data.settings_search', 'time zone')->set('data.display_timezone', 'Asia/Karachi')->call('save')->assertHasNoFormErrors();

    expect(app(SettingsRepository::class)->displayTimezone())->toBe('Asia/Karachi')
        ->and(Setting::query()->where('key', 'like', '%search%')->exists())->toBeFalse()
        ->and(Setting::query()->where('key', 'retention_days')->exists())->toBeTrue();
});

it('links to the pages that own the access and device settings', function () {
    $this->signInAsAdmin();

    adminGroupsPage($this)->set('activeTab', 'privacy')->assertSee('Open Security')
        ->set('activeTab', 'devices')->assertSee('/app/devices');
});

// --- Export and import (B19) -------------------------------------------------------------------------------------

it('exports the settings as a download', function () {
    $this->signInAsAdmin();

    adminGroupsPage($this)->callAction('exportSettings')->assertFileDownloaded('EchoLedger console settings '.now()->format('Y-m-d').'.json');
});

it('exports only the non-secret settings and never the credentials', function () {
    $this->signInAsAdmin();
    $vault = app(CredentialVault::class);
    $vault->put('assemblyai', 'api_key', 'aai-secret-key-1234567890');
    $vault->put('assemblyai', 'webhook_secret', 'aai-hook-secret-abcdef');
    $vault->put('whispercpp', 'bearer_token', 'whisper-bearer-abcdef123456');
    app(SettingsRepository::class)->set('retention_days', 45);

    $document = app(SettingsTransfer::class)->export();
    $json = json_encode($document);

    expect($document['format'])->toBe('echoledger-console-settings')
        ->and($document['version'])->toBe(1)
        ->and(array_keys($document['settings']))->toBe(SettingsTransfer::PORTABLE)
        ->and($document['settings']['retention_days'])->toBe(45)
        ->and($json)->not->toContain('aai-secret-key-1234567890')
        ->not->toContain('aai-hook-secret-abcdef')
        ->not->toContain('whisper-bearer-abcdef123456')
        ->not->toContain('api_key')
        ->not->toContain('bearer_token')
        ->not->toContain('onboarding');
});

it('exports exactly the settings that the page saves, and the Sign-up page\'s', function () {
    $this->signInAsAdmin();
    adminGroupsPage($this)->call('save')->assertHasNoFormErrors();

    // Since v1.6 who can sign up, the domains and the network limit are saved on the admin panel's Sign-up page alone.
    $saved = [...Setting::query()->pluck('key')->all(), 'signup.allowed_domains', 'signup.mode', 'signup.per_ip_day'];
    // Since STO-A the retention dry run stays out of a settings file: an imported file never turns it off. Since launch
    // (2.3) Turn off now too: an emergency stop is this server's, never copied to another or put back by an old file. And
    // since MX-70 whether ElevenLabs may hear customers, since MX-89 Google Gemini: a file never turns it on. The changes that start with our test
    // account (ChangeSwitch) neither: an old file would open one for customers.
    $saved = array_values(array_diff($saved, ['retention.dry_run', 'ai.off', 'elevenlabs.hears_customers', 'gemini.hears_customers', ...array_keys(ChangeSwitch::CHANGES)]));
    sort($saved);
    $portable = SettingsTransfer::PORTABLE;
    sort($portable);

    expect($saved)->toBe($portable);
});

it('imports a settings file and keeps everything that is not in it', function () {
    $this->signInAsAdmin();
    $settings = app(SettingsRepository::class);
    $settings->set('retention_days', 14);

    adminGroupsPage($this)->callAction('importSettings', ['file' => adminSettingsFile([
        'retention_days' => 90,
        'captions.channels' => 'client_only',
        'default_language' => 'en+ur',
        'display.timezone' => 'Asia/Karachi',
        'markers.tags' => ['Follow-up', 'Decision'],
    ])])->assertNotified('Settings imported');

    $settings->flush();
    expect($settings->retentionDays())->toBe(90)
        ->and($settings->captionChannels())->toBe('client_only')
        ->and($settings->get('default_language'))->toBe('ur') // a v1.1 file: the mixed choice reads as Urdu
        ->and($settings->displayTimezone())->toBe('Asia/Karachi')
        ->and($settings->markerTags())->toBe(['Follow-up', 'Decision'])
        ->and($settings->providerFor(SttUseCase::LiveCaptions)->value)->toBe('assemblyai');
});

it('imports every value of a settings file', function () {
    Mail::fake(); // the super admins hear of another mail server
    $this->signInAsAdmin();
    $file = [
        'retention_days' => 45,
        'trash.keep_hours' => 72,
        'provider.live_captions' => 'azure_mai',
        'provider.dictation' => 'azure_mai',
        'provider.final_transcript' => 'groq',
        'provider.voice_note' => 'groq',
        'routing.final' => array_map(array_reverse(...), SettingsRepository::DEFAULTS['routing.final']),
        'routing.urdu_wait_hours' => 3,
        'routing.in_person_speakers' => false,
        'routing.open_premium_for' => ['ar'],
        'captions.channels' => 'client_only',
        'default_language' => 'ur',
        'languages.auto_more' => ['fr', 'de'],
        'languages.auto_fallback' => 'en',
        'accuracy.double_check' => true,
        'accuracy.double_check_clients' => false,
        'accuracy.double_check_short' => false,
        'arabic.dialect' => 'gulf',
        'client_ai.monthly_usd' => 7.5,
        'claude.model' => 'claude-opus-5-5',
        'views.short_model' => 'claude-haiku-5-5',
        'screens.describe' => false,
        'screens.describe_monthly' => 500,
        'views.default_ur' => 'urdu',
        'views.default_en' => 'urdu',
        'views.default_ar' => 'english',
        'views.monthly_usd' => 20.5,
        'views.max_chars' => 50000,
        'views.edit_wait_seconds' => 60,
        'unsure.style' => 'suffix',
        'unsure.threshold' => 0.6,
        'unsure.note' => false,
        'display.timezone' => 'Asia/Karachi',
        'signup.mode' => 'invited',
        'signup.allowed_domains' => ['company.test'],
        'signup.per_ip_day' => 3,
        'abuse.hours_per_day' => 12,
        'console.members' => false,
        'mail.host' => 'smtp.example.com',
        'mail.port' => 465,
        'mail.encryption' => 'ssl',
        'mail.username' => 'mailer',
        'mail.from_address' => 'hello@example.com',
        'support.email' => 'help@example.com',
        'mail.from_name' => 'The EchoLedger team',
        'vocabulary.keyterms' => ['Karachi'],
        'vocabulary.replacements' => [['from' => 'echo ledger', 'to' => 'EchoLedger', 'match_case' => false, 'whole_word' => true]],
        'markers.tags' => ['Follow up'],
        'assemblyai.region' => 'eu',
        'assemblyai.streaming_model' => 'universal-3-6-pro',
        'assemblyai.streaming_mode' => 'balanced',
        'assemblyai.fastest_min_silence_ms' => 120,
        'assemblyai.fast_english' => true,
        'assemblyai.async_models' => ['universal-2'],
        'assemblyai.streaming_starts_per_minute' => 40,
        'groq.plan' => 'developer',
        'gemini.model' => 'gemini-3.6-flash',
        'elevenlabs.base_url' => 'https://api.eu.elevenlabs.io',
        'elevenlabs.model_id' => 'scribe_v2_medical',
        'azure.region' => 'centralindia',
        'azure.endpoint' => 'https://speech.cognitiveservices.azure.com',
        'azure.model' => 'standard',
        'whisper.base_url' => 'https://whisper.example.com',
        'whisper.chunk_seconds' => 300,
        'whisper.vad' => false,
        'app.pins' => ['sha256/'.base64_encode(str_repeat('a', 32))],
        'budget.monthly_minutes' => 5000,
        'budget.monthly_usd' => 120.5,
        'budget.warn_percent' => 70,
        'budget.ai_stop_percent' => 85,
        'streaming.open_grants' => 4,
        'streaming.charge_unreported' => false,
        'streaming.short_grants' => true,
        'streaming.require_reports_all' => true,
        'streaming.grants_per_hour_free' => 30,
        'streaming.grants_per_hour_paid' => 90,
        'streaming.count_open_streams' => true,
        'streaming.open_streams.assemblyai' => 80,
        'streaming.open_streams.soniox' => 50,
        'streaming.open_streams_reserve' => 6,
        'budget.prices' => array_map(fn (array $prices): array => array_map(fn (float $usd): float => round($usd + 0.01, 4), $prices), SettingsRepository::DEFAULTS['budget.prices']),
        'live_translate.game_target' => 'ar',
        'live_translate.game_spoken' => ['ur', 'tr'],
        'live_translate.game_speed' => 'accurate',
        'live_translate.monthly_usd' => 25.5,
        'live_translate.watch_target' => 'en',
        'live_translate.watch_speed' => 'fastest',
        'assist.connection' => 'automatic',
        'relay.url' => 'relay.example.com',
        'assist.hedge_after_ms' => 900,
    ];
    $differ = fn (array $settings): array => array_keys(array_filter($file, fn (mixed $value, string $key): bool => is_bool($value)
        ? ($settings[$key] ?? null) !== $value : ($settings[$key] ?? null) != $value, ARRAY_FILTER_USE_BOTH));
    // Every setting a file has, each with a value a new server does not have (the streaming model has one choice only, and a
    // file never leads away from Europe: DataRegionTest).
    expect(array_keys($file))->toEqualCanonicalizing(SettingsTransfer::PORTABLE)
        ->and(array_values(array_diff(array_keys($file), $differ(SettingsRepository::DEFAULTS))))->toBe(['assemblyai.region', 'assemblyai.streaming_model']);
    app(SettingsRepository::class)->set('assemblyai.region', 'us');

    adminGroupsPage($this)->callAction('importSettings', ['file' => adminSettingsFile($file)])->assertNotified('Settings imported');

    // The ones that are not as in the file: none. The activity log names every one that changed.
    expect($differ((new SettingsRepository)->all()))->toBe([])
        ->and(AuditEvent::query()->where('event', 'settings_changed')->latest('id')->firstOrFail()->meta['keys'] ?? [])
        ->toEqualCanonicalizing(array_values(array_diff(array_keys($file), ['assemblyai.streaming_model'])));
});

it('round-trips an export', function () {
    $this->signInAsAdmin();
    $settings = app(SettingsRepository::class);
    $settings->set('retention_days', 21);
    $settings->set('captions.channels', 'off');
    $document = app(SettingsTransfer::class)->export();
    $settings->set('retention_days', 30);
    $settings->set('captions.channels', 'both');

    adminGroupsPage($this)->callAction('importSettings', ['file' => adminSettingsFile($document['settings'])])->assertNotified('Settings imported');

    $settings->flush();
    expect($settings->retentionDays())->toBe(21)->and($settings->captionChannels())->toBe('off');
});

it('ignores keys that are not settings of this page and never touches the credentials', function () {
    $this->signInAsAdmin();
    $vault = app(CredentialVault::class);
    $vault->put('assemblyai', 'api_key', 'aai-secret-key-1234567890');

    adminGroupsPage($this)->callAction('importSettings', ['file' => adminSettingsFile([
        'retention_days' => 60,
        'evil.key' => 'injected',
        'onboarding.dismissed' => true,
        'credentials' => ['assemblyai' => ['api_key' => 'stolen']],
        'api_key' => 'stolen',
    ])])->assertNotified('Settings imported');

    expect(Setting::query()->where('key', 'like', '%evil%')->exists())->toBeFalse()
        ->and(Setting::query()->where('key', 'onboarding.dismissed')->exists())->toBeFalse()
        ->and(app(CredentialVault::class)->get('assemblyai', 'api_key'))->toBe('aai-secret-key-1234567890')
        ->and(app(SettingsRepository::class)->retentionDays())->toBe(60);
});

it('changes nothing when a value in the file is not allowed', function (string $key, mixed $value) {
    $this->signInAsAdmin();

    adminGroupsPage($this)->callAction('importSettings', ['file' => adminSettingsFile(['retention_days' => 90, $key => $value])])
        ->assertNotified('Nothing was imported');

    expect(Setting::query()->count())->toBe(0);
})->with([
    'retention out of range' => ['retention_days', 9999],
    'unknown provider' => ['provider.final_transcript', 'skynet'],
    'plain http endpoint' => ['elevenlabs.base_url', 'http://api.elevenlabs.io'],
    'bad pin' => ['app.pins', ['please pin my certificate']],
    'bad time zone' => ['display.timezone', 'Mars/Phobos'],
    'a language Auto cannot fall back to' => ['languages.auto_fallback', 'xx'],
    'more hours than a week has' => ['abuse.hours_per_day', 169],
    'a wait for the backup model past the most' => ['assist.hedge_after_ms', 10001],
]);

it('names in the import window what a file changes in who can sign up', function () {
    $this->signInAsAdmin();
    app(SettingsRepository::class)->setMany(['signup.mode' => 'invited', 'signup.allowed_domains' => ['company.test', 'school.test'], 'signup.per_ip_day' => 5]);
    $window = fn (array $settings): string => html_entity_decode(strip_tags($this->modalHtml(
        adminGroupsPage($this)->mountAction('importSettings')->fillForm(['file' => adminSettingsFile(['retention_days' => 90, ...$settings])]))));

    expect($window(['signup.mode' => 'anyone', 'signup.allowed_domains' => [], 'signup.per_ip_day' => 20]))
        ->toContain('Who can sign up: Only people with an invitation → Anyone')
        ->toContain('Allowed email domains: company.test, school.test → any address')
        ->toContain('New accounts a day from one network: 5 → 20')
        // The one that differs only; the same domains written another way are no change.
        ->and($window(['signup.mode' => 'invited', 'signup.allowed_domains' => ['School.test', '@company.test'], 'signup.per_ip_day' => 6]))
        ->toContain('New accounts a day from one network: 5 → 6')->not->toContain('Who can sign up')->not->toContain('Allowed email domains')
        // A file without them says nothing.
        ->and($window([]))->toContain('Settings file')->not->toContain('→');
});

it('says under the file which sign-up value is not allowed, and imports nothing', function (string $key, mixed $value, string $message) {
    $this->signInAsAdmin();
    app(SettingsRepository::class)->set('signup.allowed_domains', ['company.test']);

    $page = adminGroupsPage($this)->callAction('importSettings', ['file' => adminSettingsFile(['retention_days' => 90, $key => $value])])
        ->assertHasActionErrors(['file']);

    expect($page->errors()->first('mountedActions.0.data.file'))->toBe($message)
        ->and(Setting::query()->pluck('value', 'key')->all())->toBe(['signup.allowed_domains' => ['company.test']]);
})->with([
    'an unknown way to sign up' => ['signup.mode', 'everyone', 'Who can sign up must be one of: nobody, anyone, invited.'],
    'a sign-up domain without its ending' => ['signup.allowed_domains', ['company'], 'Allowed email domains: "company" is not a domain. Write it like company.com.'],
    'a sign-up domain that is none beside a right one' => ['signup.allowed_domains', ['company.test', 'not a domain'], 'Allowed email domains: "not a domain" is not a domain. Write it like company.com.'],
    'a list in the sign-up domains' => ['signup.allowed_domains', [['company.test']], 'Allowed email domains: An entry is not a domain. Write it like company.com.'],
    'a word for the sign-up domains' => ['signup.allowed_domains', 'company.test', 'Allowed email domains must be a list of domains.'],
    'no new accounts a day' => ['signup.per_ip_day', 0, 'New accounts a day from one network must be a whole number from 1 to 1,000.'],
]);

it('refuses a file that is not a console settings file', function (string $content, string $message) {
    $this->signInAsAdmin();

    adminGroupsPage($this)->callAction('importSettings', ['file' => UploadedFile::fake()->createWithContent('settings.json', $content)])
        ->assertNotified($message);

    expect(Setting::query()->count())->toBe(0);
})->with([
    'not json' => ['hello', 'That is not an EchoLedger console settings file.'],
    'other format' => ['{"format":"echoledger-settings","settings":{}}', 'That is not an EchoLedger console settings file.'],
    'no settings' => ['{"format":"echoledger-console-settings"}', 'The file has no settings.'],
]);

it('reads only the known keys of a settings file', function () {
    $transfer = app(SettingsTransfer::class);

    expect($transfer->read(json_encode(['format' => SettingsTransfer::FORMAT, 'settings' => ['retention_days' => 7, 'x' => 1]])))->toBe(['retention_days' => 7])
        ->and(fn () => $transfer->read(str_repeat('a', SettingsTransfer::MAX_BYTES + 1)))->toThrow(InvalidArgumentException::class, 'too large');
});

it('keeps the import and export actions for super admins only', function () {
    $this->actingAs($this->makeRegularUser());

    $this->get('/admin/settings')->assertForbidden();
});
