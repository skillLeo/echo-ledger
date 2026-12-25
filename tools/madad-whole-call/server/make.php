<?php

declare(strict_types=1);

/*
| Makes the database of a pretend call: one person on the Pro plan with a paired computer, a project with its names, every
| switch a translated and checked call needs, and the keys. Reads a JSON object on standard input ({"relay_secret", "project",
| "names", "file", "ear2"}) and prints one: what the app knows after it was paired. With a "file" the checks are open too, and the
| project knows what an earlier call agreed on. "ear2" names the only engine that hears a line again; without it there are
| Groq and Microsoft. All of it is invented.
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
use App\Services\CredentialVault;
use App\Services\Entitlements\Entitlements;
use App\Services\InterfaceFlags;
use App\Services\Madad\AiSteps;
use App\Services\Madad\CallKeys;
use App\Services\Madad\CallSwitch;
use App\Services\Madad\EngineKeys;
use App\Services\Madad\Engines;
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
$user->forceFill(['name' => 'Omar Pretend', 'email' => 'omar@example.com', 'password' => bin2hex(random_bytes(16)),
    'email_verified_at' => now(), 'consent_seen_at' => now()])->save();
$workspace = app(Workspaces::class)->createFor($user, plan: Plan::query()->where('key', 'pro')->sole());
app(Entitlements::class)->forget();

$flags = app(InterfaceFlags::class);
foreach (['gt_captions', 'md_window', 'md_ear2', 'gt_doubt', 'md_check', 'md_agreed'] as $flag) {
    $flags->set($flag, false, 0, [], [$user->id]);
}

app(CredentialVault::class)->put('soniox', 'api_key', 'pretend-soniox-account-key');
$companies = app(EngineKeys::class);
$engines = app(Engines::class);
if (($asked['ear2'] ?? null) === 'assemblyai-sync') {
    $companies->saveKey('assemblyai', 'pretend-assemblyai-key-for-calls', null);
    $engines->setTrainingOff('assemblyai', today()->toDateString(), $user->id);
    $engines->set('assemblyai-sync', true, 4_000, $user->id);
} else {
    $companies->saveKey('groq', 'pretend-groq-key-for-calls', null);
    $companies->saveKey('azure_mai', 'pretend-azure-key-for-calls', null);
    $companies->savePlace('azure_mai', 'westeurope', null);
    $engines->set('groq-whisper', true, 4_000, $user->id);
}
app(CallSwitch::class)->set(true, $user->id);
app(SettingsRepository::class)->set('relay.url', RELAY_HOST);
app(RelaySecret::class)->rotate($asked['relay_secret']);
app(CallKeys::class)->rotate();

$device = new Device;
$device->forceFill(['workspace_id' => $workspace->id, 'user_id' => $user->id, 'name' => 'Pretend computer', 'platform' => 'macos', 'app_version' => '2.3.0'])->save();
$project = Client::query()->create(['workspace_id' => $workspace->id, 'user_id' => $user->id, 'name' => $asked['project']]);
$project->keyterms()->createMany(array_map(static fn (string $name): array => ['term' => $name], $asked['names']));

$file = $asked['file'] ?? null;
if ($file !== null) {
    $companies->saveKey('anthropic', 'pretend-anthropic-key-for-calls', null);
    $engines->set('claude-haiku-5-5', true, 1_200, $user->id);
    app(AiSteps::class)->set('first_look', true, 1_200, 1_000, 15, $user->id);

    // A call of three weeks ago, in which both sides said yes to a price, and the person said "Right" to it later.
    $then = now()->subWeeks(3);
    $of = ['workspace_id' => $workspace->id, 'user_id' => $user->id, 'client_id' => $project->id];
    $project->update(['kind' => 'client']);
    $before = CaptureSession::query()->create([...$of, 'client_ref' => (string) Str::uuid(), 'source_device' => SourceDevice::Desktop, 'source_app' => SourceApp::Zoom,
        'started_at' => $then, 'ended_at' => $then->copy()->addMinutes(30), 'duration_ms' => 1_800_000, 'status' => SessionStatus::Completed]);
    $agreed = $file['agreed'];
    $words = $before->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'groq', 'status' => TranscriptStatus::Completed, 'language' => 'en', 'text' => $agreed['quote'], 'segments' => [
        ['channel' => 2, 'speaker' => 'Client', 'start_ms' => $agreed['at_ms'], 'end_ms' => $agreed['at_ms'] + 3_000, 'text' => $agreed['quote']],
        ['channel' => 1, 'speaker' => 'Me', 'start_ms' => $agreed['at_ms'] + 4_000, 'end_ms' => $agreed['at_ms'] + 5_500, 'text' => 'Yes, agreed.'],
    ]]);
    ClientFactSource::query()->create([...$of, 'source_type' => 'call', 'capture_session_id' => $before->id, 'transcript_id' => $words->id, 'state' => 'read', 'happened_at' => $then, 'read_at' => now()]);
    $topics = [];
    foreach ($file['topics'] as $topic) {
        $topics[$topic['slug']] = ClientTopic::query()->create([...$of, ...$topic, 'made_by' => 'ai'])->id;
    }
    ClientFact::query()->create([...$of, 'topic_id' => $topics[$agreed['topic']], 'kind' => 'price', 'status' => 'agreed', 'closed_by' => 'user', 'verdict' => 'right', 'confirmed_at' => $then->copy()->addHour(),
        'value' => ['kind' => 'amount', 'value' => $agreed['value'], 'unit' => $agreed['unit']], 'said_by' => 'them', 'speaker' => 'Client', 'source_type' => 'call', 'capture_session_id' => $before->id,
        'transcript_id' => $words->id, 'segment_index' => 0, 'start_ms' => $agreed['at_ms'], 'end_ms' => $agreed['at_ms'] + 3_000, 'quote' => $agreed['quote'], 'language' => 'en',
        'answer' => ['segment_index' => 1, 'said_by' => 'me', 'quote' => 'Yes, agreed.', 'start_ms' => $agreed['at_ms'] + 4_000, 'end_ms' => $agreed['at_ms'] + 5_500],
        'happened_at' => $then->copy()->addMilliseconds($agreed['at_ms']), 'made_by' => 'after_call']);
    $rule = $file['rule'];
    ClientRule::query()->create([...$of, 'topic_id' => $topics[$rule['topic']], 'kind' => 'price', 'op' => 'at_least', 'value' => ['kind' => 'amount', 'value' => $rule['value'], 'unit' => $rule['unit']], 'text' => $rule['text']]);
}

echo json_encode(['before' => isset($before) ? $before->id : null, 'token' => $device->createToken('device', Device::ABILITIES, now()->addDay())->plainTextToken, 'project' => $project->id], JSON_THROW_ON_ERROR), "\n";
