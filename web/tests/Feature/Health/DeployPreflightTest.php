<?php

declare(strict_types=1);

use App\Services\CredentialVault;
use App\Services\Documents\PdfTool;
use App\Services\Health\DeployPreflight;
use App\Services\Health\Uptime;
use App\Services\SettingsRepository;
use App\Services\Usage\StreamingStarts;
use App\Stt\Audio\AudioPrep;
use Composer\InstalledVersions;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Cache;

/*
 * The deploy's check before it turns flags on (`php artisan echoledger:preflight`): one plain line per check, OK or what
 * is missing, exit 1 when anything is, and never a key. Every outside tool is a fake here.
 */

const PREFLIGHT_SONIOX_KEY = 'snx-preflight-secret-0123456789';

/** A qpdf that answers [$version], or none. */
function preflightQpdf(?string $version): void
{
    app()->instance(PdfTool::class, new class($version) extends PdfTool
    {
        public function __construct(private readonly ?string $answer) {}

        public function version(): ?string
        {
            return $this->answer;
        }
    });
}

/** An ffmpeg at [$path], or none. */
function preflightFfmpeg(?string $path): void
{
    app()->instance(AudioPrep::class, new class(app(SettingsRepository::class), $path) extends AudioPrep
    {
        public function __construct(SettingsRepository $settings, private readonly ?string $path)
        {
            parent::__construct($settings);
        }

        public function ffmpeg(): ?string
        {
            return $this->path;
        }
    });
}

/** A prompt pack folder of [$version], copied from the shipped one. */
function preflightPack(string $version): string
{
    $dir = test()->tmp.'/pack-'.$version;
    (new Filesystem)->copyDirectory(resource_path('prompts/assist'), $dir);
    $manifest = json_decode((string) file_get_contents($dir.'/manifest.json'), true);
    file_put_contents($dir.'/manifest.json', json_encode([...$manifest, 'version' => $version]));

    return $dir;
}

/** @return array<string, array{check: string, ok: bool, line: string}> the checks by name */
function preflightChecks(): array
{
    return collect(app(DeployPreflight::class)->checks())->keyBy('check')->all();
}

beforeEach(function () {
    $this->freezeTime();
    $this->tmp = sys_get_temp_dir().'/el-preflight-'.bin2hex(random_bytes(6));
    mkdir($this->tmp);
    // Everything a deploy needs, as on a ready server.
    preflightQpdf('qpdf version 12.4.3');
    preflightFfmpeg('/usr/bin/ffmpeg');
    app(CredentialVault::class)->put('soniox', 'api_key', PREFLIGHT_SONIOX_KEY);
    app(SettingsRepository::class)->set(StreamingStarts::SETTING, 5);
    config(['echoledger.preflight.relay_pack_dir' => preflightPack('2.2.0'), 'echoledger.preflight.relay_env_file' => $this->tmp.'/relay.env',
        'queue.default' => 'database']);
    Uptime::forgetWorkerBeats();
    Cache::put(Uptime::HEARTBEAT, now()->subSeconds(40)->getTimestamp());
    foreach (['default', ...DeployPreflight::OWN_QUEUES] as $queue) {
        event(new Looping('database', $queue));
    }
});

afterEach(function () {
    (new Filesystem)->deleteDirectory($this->tmp);
});

it('says OK on every line and exits 0 on a ready server, naming no key', function () {
    $this->artisan('echoledger:preflight')
        ->expectsOutputToContain('OK       PDF reader (qpdf): qpdf version 12.4.3')
        ->expectsOutputToContain('OK       Relay prompt pack (RELAY_PACK_DIR): pack 2.2.0.')
        ->expectsOutputToContain('OK       Voice notes and voice words: ffmpeg found; heard by Soniox.')
        ->expectsOutputToContain('OK       Soniox key (the captions fallback): set.')
        ->expectsOutputToContain('OK       AssemblyAI new live sessions per minute: 5, as the AssemblyAI plan allows.')
        ->expectsOutputToContain('OK       Database migrations: none pending.')
        ->expectsOutputToContain('OK       Scheduler: last heartbeat 40 seconds ago.')
        ->expectsOutputToContain('OK       Queue worker (assist-prep): last heartbeat 0 seconds ago.')
        ->expectsOutputToContain('OK       mpdf/mpdf: '.InstalledVersions::getPrettyVersion('mpdf/mpdf').', as composer.lock.')
        ->expectsOutputToContain('OK       filament/filament: '.InstalledVersions::getPrettyVersion('filament/filament').', as composer.lock.')
        ->expectsOutputToContain('Ready: every check passed.')
        ->doesntExpectOutputToContain(PREFLIGHT_SONIOX_KEY)
        ->doesntExpectOutputToContain('MISSING')
        ->assertExitCode(0);
    expect(preflightChecks())->toHaveCount(13);
});

it('exits 1 and says what is missing, still naming no key', function () {
    app(CredentialVault::class)->forget('soniox', 'api_key');
    app(CredentialVault::class)->put('groq', 'api_key', 'gsk-preflight-secret-0123456789');

    $this->artisan('echoledger:preflight')
        ->expectsOutputToContain('MISSING  Soniox key (the captions fallback): not set: Admin › API Credentials › Soniox.')
        ->expectsOutputToContain('OK       Voice notes and voice words: ffmpeg found; heard by')
        ->expectsOutputToContain('Not ready: fix what is missing')
        ->doesntExpectOutputToContain('gsk-preflight-secret')
        ->assertExitCode(1);
});

it('finds qpdf, or says to install it or fix ASSIST_QPDF_BINARY', function () {
    preflightQpdf(null);
    expect(preflightChecks()['PDF reader (qpdf)'])->toMatchArray(['ok' => false,
        'line' => 'MISSING  PDF reader (qpdf): not found. Install qpdf, or set ASSIST_QPDF_BINARY to where it is.']);

    config(['assist_prep.qpdf' => '/opt/qpdf/bin/qpdf']);
    expect(preflightChecks()['PDF reader (qpdf)']['line'])->toBe('MISSING  PDF reader (qpdf): ASSIST_QPDF_BINARY is set, but qpdf does not run there.');
});

it('needs RELAY_PACK_DIR on a 2.x pack, from here or the relay\'s environment file', function () {
    $line = fn (): string => preflightChecks()['Relay prompt pack (RELAY_PACK_DIR)']['line'];

    config(['echoledger.preflight.relay_pack_dir' => null]);
    expect($line())->toStartWith('MISSING  Relay prompt pack (RELAY_PACK_DIR): not set');
    // The relay's own file (no secret in it) is read when this environment has none.
    file_put_contents($this->tmp.'/relay.env', "RELAY_BIND=127.0.0.1:8787\nRELAY_PACK_DIR=\"".preflightPack('2.3.0')."\"\n");
    expect($line())->toBe('OK       Relay prompt pack (RELAY_PACK_DIR): pack 2.3.0.');

    config(['echoledger.preflight.relay_pack_dir' => preflightPack('1.2.0')]);
    expect($line())->toBe('MISSING  Relay prompt pack (RELAY_PACK_DIR): pack 1.2.0; the relay needs a 2.x pack.');
    config(['echoledger.preflight.relay_pack_dir' => $this->tmp.'/nowhere']);
    expect($line())->toBe('MISSING  Relay prompt pack (RELAY_PACK_DIR): set, but the folder is not there.');
    mkdir($this->tmp.'/empty');
    config(['echoledger.preflight.relay_pack_dir' => $this->tmp.'/empty']);
    expect($line())->toBe('MISSING  Relay prompt pack (RELAY_PACK_DIR): set, but the folder holds no readable pack (manifest.json).');
    // A 2.x pack with a template missing is not a pack the relay can use.
    $broken = preflightPack('2.4.0');
    unlink($broken.'/'.json_decode((string) file_get_contents($broken.'/manifest.json'), true)['templates']['boss']['file']);
    config(['echoledger.preflight.relay_pack_dir' => $broken]);
    expect($line())->toStartWith('MISSING  Relay prompt pack (RELAY_PACK_DIR): pack 2.4.0 has ');
});

it('needs ffmpeg and an engine that hears a clip with its key, for voice notes and voice words', function () {
    $line = fn (): string => preflightChecks()['Voice notes and voice words']['line'];

    preflightFfmpeg(null);
    expect($line())->toBe('MISSING  Voice notes and voice words: ffmpeg not found. Install it, or set FFMPEG_PATH to where it is.');
    preflightFfmpeg('/usr/bin/ffmpeg');
    app(CredentialVault::class)->forget('soniox', 'api_key');
    expect($line())->toStartWith('MISSING  Voice notes and voice words: ffmpeg found, but no engine that hears a clip has its key');
});

it('needs the AssemblyAI new live sessions a minute stored as the plan allows', function () {
    app(SettingsRepository::class)->set(StreamingStarts::SETTING, 200);

    expect(preflightChecks()['AssemblyAI new live sessions per minute'])->toMatchArray(['ok' => false,
        'line' => 'MISSING  AssemblyAI new live sessions per minute: 200 stored, the AssemblyAI plan allows 5: set it in Admin › Settings › New live sessions per minute.']);
    config(['echoledger.preflight.assemblyai_starts_per_minute' => 200]);
    expect(preflightChecks()['AssemblyAI new live sessions per minute']['ok'])->toBeTrue();
});

it('names a pending migration', function () {
    mkdir($this->tmp.'/migrations');
    file_put_contents($this->tmp.'/migrations/2099_01_01_000000_preflight_probe.php',
        "<?php\nreturn new class extends Illuminate\\Database\\Migrations\\Migration { public function up(): void {} public function down(): void {} };\n");
    app('migrator')->path($this->tmp.'/migrations');

    expect(preflightChecks()['Database migrations']['line'])
        ->toBe('MISSING  Database migrations: 1 pending (the first: 2099_01_01_000000_preflight_probe): run php artisan migrate --force.');
});

it('needs a scheduler and each queue\'s worker that beat in the last 10 minutes', function () {
    Cache::put(Uptime::HEARTBEAT, now()->subMinutes(12)->getTimestamp());
    Cache::forget(Uptime::WORKER.'assist-prep');

    $checks = preflightChecks();
    expect($checks['Scheduler']['line'])->toBe('MISSING  Scheduler: last heartbeat 12 minutes ago. Check that the cron entry runs php artisan schedule:run every minute.')
        ->and($checks['Queue worker (assist-prep)']['line'])->toStartWith('MISSING  Queue worker (assist-prep): no heartbeat yet.')
        ->and($checks['Queue worker (default)']['ok'])->toBeTrue();
    // Jobs run in the request: no worker to ask about.
    config(['queue.default' => 'sync']);
    expect(preflightChecks())->toHaveKey('Queue workers')->not->toHaveKey('Queue worker (default)');
});

it('checks only workers a server set up as docs/DEPLOY_VPS.md runs, and the scheduler runs each on shared hosting', function () {
    $vps = (string) file_get_contents(dirname(base_path()).'/docs/DEPLOY_VPS.md');
    $schedule = (string) file_get_contents(base_path('routes/console.php'));

    expect($vps)->toContain('artisan queue:work redis ');
    foreach (DeployPreflight::OWN_QUEUES as $queue) {
        expect($vps)->toContain("[program:echoledger-{$queue}]")
            ->toContain("artisan queue:work {$queue} --queue={$queue} ")
            ->and($schedule)->toContain("queue:work {$queue} --queue={$queue} ");
    }
});

it('marks a worker alive as it waits for jobs, each of its queues, at most every 30 seconds', function () {
    Uptime::forgetWorkerBeats();
    Cache::forget(Uptime::WORKER.'default');

    event(new Looping('redis', 'high, default'));
    $first = now()->getTimestamp();
    expect(Cache::get(Uptime::WORKER.'high'))->toBe($first)->and(Cache::get(Uptime::WORKER.'default'))->toBe($first);
    $this->travel(20)->seconds();
    event(new Looping('redis', 'default'));
    expect(Cache::get(Uptime::WORKER.'default'))->toBe($first, 'not written again within 30 seconds');
    $this->travel(10)->seconds();
    event(new Looping('redis', 'default'));
    expect(Cache::get(Uptime::WORKER.'default'))->toBe(now()->getTimestamp());
});

it('needs mPDF and Filament installed as composer.lock names them', function () {
    $lock = json_decode((string) file_get_contents(base_path('composer.lock')), true);
    $lock['packages'] = array_map(fn (array $p): array => $p['name'] === 'filament/filament' ? [...$p, 'version' => 'v5.10.3'] : $p, $lock['packages']);
    $lock['packages'] = array_values(array_filter($lock['packages'], fn (array $p): bool => $p['name'] !== 'mpdf/mpdf'));
    file_put_contents($this->tmp.'/composer.lock', json_encode($lock));
    config(['echoledger.preflight.composer_lock' => $this->tmp.'/composer.lock']);

    $checks = preflightChecks();
    expect($checks['filament/filament']['line'])
        ->toBe('MISSING  filament/filament: '.InstalledVersions::getPrettyVersion('filament/filament').' installed, composer.lock has v5.10.3: run composer install --no-dev.')
        ->and($checks['mpdf/mpdf']['line'])->toBe('MISSING  mpdf/mpdf: not in composer.lock (is composer.lock deployed?).');
});
