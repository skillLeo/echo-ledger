<?php

declare(strict_types=1);

/*
| Makes the database of a pretend call: one person on the Pro plan with a paired computer, a project with its names, every
| switch a translated and checked call needs, and the keys. Reads a JSON object on standard input ({"relay_secret", "project",
| "names"}) and prints one: what the app knows after it was paired. All of it is invented.
*/

use App\Models\Client;
use App\Models\Device;
use App\Models\Plan;
use App\Models\User;
use App\Services\Assist\RelaySecret;
use App\Services\CredentialVault;
use App\Services\Entitlements\Entitlements;
use App\Services\InterfaceFlags;
use App\Services\Madad\CallKeys;
use App\Services\Madad\EngineKeys;
use App\Services\Madad\Engines;
use App\Services\SettingsRepository;
use App\Services\Workspaces\Workspaces;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Artisan;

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
$companies->saveKey('groq', 'pretend-groq-key-for-calls', null);
$companies->saveKey('azure_mai', 'pretend-azure-key-for-calls', null);
$companies->savePlace('azure_mai', 'westeurope', null);
app(Engines::class)->set('groq-whisper', true, 4_000, $user->id);
app(SettingsRepository::class)->set('relay.url', RELAY_HOST);
app(RelaySecret::class)->rotate($asked['relay_secret']);
app(CallKeys::class)->rotate();

$device = new Device;
$device->forceFill(['workspace_id' => $workspace->id, 'user_id' => $user->id, 'name' => 'Pretend computer', 'platform' => 'macos', 'app_version' => '2.3.0'])->save();
$project = Client::query()->create(['workspace_id' => $workspace->id, 'user_id' => $user->id, 'name' => $asked['project']]);
$project->keyterms()->createMany(array_map(static fn (string $name): array => ['term' => $name], $asked['names']));

echo json_encode(['token' => $device->createToken('device', Device::ABILITIES, now()->addDay())->plainTextToken, 'project' => $project->id], JSON_THROW_ON_ERROR), "\n";
