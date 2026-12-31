<?php

declare(strict_types=1);

/*
| Makes the database of a pretend call: one person on the Pro plan with a paired computer, a project with its names, every
| switch a translated and checked call needs, and the keys. Reads a JSON object on standard input ({"relay_secret", "project",
| "names", "ears", "file", "trial", "model", "password"}) and prints one: what the app knows after it was paired. With a "file" the
| project knows what an earlier call agreed on. With a file, or with "model", a model checks and translates; the sentences at cards are our own.
| With "trial" the person has the kinds of check too that are off for customers by their number (config/madad.php, MX-43).
| "ears" are the engines that hear a line again. With a "password" the person can sign in from an app. All of it is invented.
*/

use App\Enums\SessionStatus;
use App\Enums\SourceApp;
use App\Enums\SourceDevice;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientFact;
use App\Models\ClientFactSource;
use App\Models\ClientRule;
use App\Models\ClientTopic;
use App\Models\Device;
use App\Models\Plan;
use App\Models\User;
use App\Services\Assist\RelaySecret;
use App\Services\CallRules;
use App\Services\CredentialVault;
use App\Services\Entitlements\Entitlements;
use App\Services\InterfaceFlags;
use App\Services\Madad\AiSteps;
use App\Services\Madad\CallKeys;
use App\Services\Madad\CallSwitch;
use App\Services\Madad\EngineKeys;
use App\Services\Madad\Engines;
use App\Services\Madad\EveryLine;
use App\Services\Madad\LanguageSwitch;
use App\Services\SettingsRepository;
use App\Services\Workspaces\Workspaces;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;

/** @var Application $app */
$app = require __DIR__.'/start.php';
$app->make(Kernel::class)->bootstrap();
$asked = json_decode((string) stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);

if (Artisan::call('migrate', ['--force' => true]) !== 0) {
    fwrite(STDERR, Artisan::output());
    exit(1);
}

$user = new User;
$user->forceFill(['name' => 'Omar Pretend', 'email' => 'omar@example.com', 'password' => $asked['password'] ?? bin2hex(random_bytes(16)),
    'email_verified_at' => now(), 'consent_seen_at' => now()])->save();
$workspace = app(Workspaces::class)->createFor($user, plan: Plan::query()->where('key', 'pro')->sole());
app(Entitlements::class)->forget();

$flags = app(InterfaceFlags::class);
foreach (['gt_captions', 'md_window', 'md_ear2', 'gt_doubt', 'md_check', 'md_agreed', ...(getenv('MADAD_STANDS') === '1' ? ['md_people'] : []),
    // A call that says `all_of_me`: the second ear hears every line of our user, as when the switch of the console is on.
    ...(getenv('MADAD_ALL_OF_ME') === '1' ? ['md_ear2_me'] : []),
    // MADAD_TRANSLATES names a model for every line: a person has it only with its own switch.
    ...(EveryLine::models() !== [] ? ['md_every_line'] : []),
    ...($asked['trial'] ? [InterfaceFlags::MADAD_TRIAL] : [])] as $flag) {
    $flags->set($flag, false, 0, [], [$user->id]);
}
// The owner tries the new version here as people will see it: its design is chosen, with the switches the pictures of the
// app are made with (desktop/scripts/newCustomerWalk.mjs), and the app's windows may be seen in a screenshot.
if (getenv('MADAD_STANDS') === '1') {
    $flags->setDesign($user, 'v2');
    foreach ([InterfaceFlags::LIVE_ASSIST, ...InterfaceFlags::V21, 'call_rules', 'projects_v2', 'row_menu_v2', 'labels_v2', 'md_page',
        'ca_card_v2', 'ca_prep_v2', 'ca_names', 'ca_tiers', 'ca_mic_prompt_v2', 'ca_privacy_v2'] as $flag) {
        $flags->set($flag, false, 0, [], [$user->id]);
    }
    app(CallRules::class)->updatePreferences($user, ['hide_live_words' => false, 'private_calls_migrated' => true]);
}

app(CredentialVault::class)->put('soniox', 'api_key', 'pretend-soniox-account-key');
$companies = app(EngineKeys::class);
$engines = app(Engines::class);
if (in_array('assemblyai-sync', $asked['ears'], true)) {
    $companies->saveKey('assemblyai', 'pretend-assemblyai-key-for-calls', null);
    $engines->setTrainingOff('assemblyai', today()->toDateString(), $user->id);
} else {
    $companies->saveKey('azure_mai', 'pretend-azure-key-for-calls', null);
    $companies->savePlace('azure_mai', 'westeurope', null);
}
if (! in_array('assemblyai-sync', $asked['ears'], true) || in_array('gpt-transcribe', $asked['ears'], true)) {
    $companies->saveKey('openai', 'pretend-openai-key-for-calls', null);
}
// Also when the call does not name it: then nobody asks it, and its key is no reason to.
if ($asked['ears'] !== ['assemblyai-sync']) {
    $companies->saveKey('groq', 'pretend-groq-key-for-calls', null);
    $engines->set('groq-whisper', true, 4_000, $user->id);
}
foreach ($asked['ears'] as $engine) {
    $engines->set($engine, true, 4_000, $user->id);
}
app(CallSwitch::class)->set(true, $user->id);
// Our invented person is a customer: a call gets its ticket only in a language that is open for customers.
foreach (array_keys(LanguageSwitch::KINDS) as $kind) {
    app(LanguageSwitch::class)->set($kind, true);
}
app(SettingsRepository::class)->set('relay.url', getenv('MADAD_STANDS') === '1' ? 'ws://127.0.0.1:'.getenv('RELAY_PORT') : RELAY_HOST);
app(RelaySecret::class)->rotate($asked['relay_secret']);
app(CallKeys::class)->rotate();

$device = new Device;
$device->forceFill(['workspace_id' => $workspace->id, 'user_id' => $user->id, 'name' => 'Pretend computer', 'platform' => 'macos', 'app_version' => '2.3.0'])->save();
$project = Client::query()->create(['workspace_id' => $workspace->id, 'user_id' => $user->id, 'name' => $asked['project']]);
$project->keyterms()->createMany(array_map(static fn (string $name): array => ['term' => $name], $asked['names']));

$file = $asked['file'] ?? null;
if ($file !== null || ($asked['model'] ?? false)) {
    // What a call asks a model for, each with the models and the numbers that its row begins with (config/madad.php), as it is
    // set for real calls (docs/runbooks/MADAD_OPEN.md, section 4). No model writes the sentence at a card. "answer" asks nobody
    // while the web is off in the relay, but without it the window hides "Say it another way" and "What did I miss?".
    $companies->saveKey('anthropic', 'pretend-anthropic-key-for-calls', null);
    $steps = app(AiSteps::class);
    // MADAD_ALL_ON: the owner's own trial, with everything that is not good enough for customers too.
    $kinds = ['first_look', 'translation', 'answer', 'missed', 'keep_warm', ...(getenv('MADAD_ALL_ON') === '1' ? ['sentence', 'short_reply', 'after_call'] : [])];
    foreach ($kinds as $kind) {
        ['timeout_ms' => $time, 'most_asks' => $asks, 'most_cents' => $cents] = $steps->usual($kind);
        foreach ($steps->row($kind)['models'] as $model) {
            $engines->set($model, true, min($time, 6_000), $user->id); // the row of a model has a shorter end than a reading after a call
        }
        $steps->set($kind, true, $time, $asks, $cents, $user->id, in_array($kind, AiSteps::FAST, true));
    }
    if (($every = EveryLine::models()) !== []) {
        $companies->saveKey('openai', 'pretend-openai-key-for-calls', null);
        foreach ($every as $model) {
            $engines->set($model, true, 4_000, $user->id);
        }
        if (count($steps->everyLine()[EveryLine::ID]['models'] ?? []) !== count($every)) {
            fwrite(STDERR, 'a model for every line cannot be asked: '.json_encode(array_map($engines->missing(...), $every)));
            exit(1);
        }
    }
    $missing = array_filter(array_combine($kinds, array_map($steps->missing(...), $kinds)));
    $slow = array_filter(array_intersect(AiSteps::FAST, $kinds), static fn (string $kind): bool => ! $steps->row($kind)['fast']);
    if ($missing || $slow) {
        fwrite(STDERR, 'a model cannot be asked as in a real call: '.json_encode(['missing' => $missing, 'slow' => $slow]));
        exit(1);
    }
}
if ($file !== null) {
    // A call of three weeks ago, or of the day that is named, in which both sides said yes to each price, and the person said
    // "Right" to it later.
    $then = isset($file['on']) ? now()->setDateTimeFrom($file['on'].' 10:00') : now()->subWeeks(3);
    $of = ['workspace_id' => $workspace->id, 'user_id' => $user->id, 'client_id' => $project->id];
    $project->update(['kind' => 'client']);
    $before = CaptureSession::query()->create([...$of, 'client_ref' => (string) Str::uuid(), 'source_device' => SourceDevice::Desktop, 'source_app' => SourceApp::Zoom,
        'started_at' => $then, 'ended_at' => $then->copy()->addMinutes(30), 'duration_ms' => 1_800_000, 'status' => SessionStatus::Completed]);
    $deals = [$file['agreed'], ...($file['also'] ?? [])];
    $words = $before->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'groq', 'status' => TranscriptStatus::Completed, 'language' => 'en', 'text' => implode(' ', array_column($deals, 'quote')), 'segments' => array_merge(...array_map(static fn (array $agreed): array => [
        ['channel' => 2, 'speaker' => 'Client', 'start_ms' => $agreed['at_ms'], 'end_ms' => $agreed['at_ms'] + 3_000, 'text' => $agreed['quote']],
        ['channel' => 1, 'speaker' => 'Me', 'start_ms' => $agreed['at_ms'] + 4_000, 'end_ms' => $agreed['at_ms'] + 5_500, 'text' => 'Yes, agreed.'],
    ], $deals))]);
    ClientFactSource::query()->create([...$of, 'source_type' => 'call', 'capture_session_id' => $before->id, 'transcript_id' => $words->id, 'state' => 'read', 'happened_at' => $then, 'read_at' => now()]);
    $topics = [];
    foreach ($file['topics'] as $topic) {
        $topics[$topic['slug']] = ClientTopic::query()->create([...$of, ...$topic, 'made_by' => 'ai'])->id;
    }
    foreach ($deals as $n => $agreed) {
        ClientFact::query()->create([...$of, 'topic_id' => $topics[$agreed['topic']], 'kind' => 'price', 'status' => 'agreed', 'closed_by' => 'user', 'verdict' => 'right', 'confirmed_at' => $then->copy()->addHour(),
            'value' => ['kind' => 'amount', 'value' => $agreed['value'], 'unit' => $agreed['unit']], 'said_by' => 'them', 'speaker' => 'Client', 'source_type' => 'call', 'capture_session_id' => $before->id,
            'transcript_id' => $words->id, 'segment_index' => 2 * $n, 'start_ms' => $agreed['at_ms'], 'end_ms' => $agreed['at_ms'] + 3_000, 'quote' => $agreed['quote'], 'language' => 'en',
            'answer' => ['segment_index' => 2 * $n + 1, 'said_by' => 'me', 'quote' => 'Yes, agreed.', 'start_ms' => $agreed['at_ms'] + 4_000, 'end_ms' => $agreed['at_ms'] + 5_500],
            'happened_at' => $then->copy()->addMilliseconds($agreed['at_ms']), 'made_by' => 'after_call']);
    }
    if ($rule = $file['rule'] ?? null) {
        ClientRule::query()->create([...$of, 'topic_id' => $topics[$rule['topic']], 'kind' => 'price', 'op' => 'at_least', 'value' => ['kind' => 'amount', 'value' => $rule['value'], 'unit' => $rule['unit']], 'text' => $rule['text']]);
    }
}

// What this person has recorded before (server/library.php).
if (getenv('MADAD_STANDS') === '1' && ($library = (string) getenv('MADAD_LIBRARY')) !== '') {
    (require __DIR__.'/library.php')($library, $user, $workspace);
}

echo json_encode(['email' => $user->email, 'before' => isset($before) ? $before->id : null, 'token' => $device->createToken('device', Device::ABILITIES, now()->addDay())->plainTextToken, 'project' => $project->id], JSON_THROW_ON_ERROR), "\n";
