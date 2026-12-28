<?php

declare(strict_types=1);

use App\Services\Accounts\Turnstile;
use App\Services\CredentialVault;
use App\Services\Documents\PdfTool;
use App\Services\Health\DeployPreflight;
use App\Services\Health\Uptime;
use App\Services\SettingsRepository;
use App\Services\Usage\StreamingStarts;
use App\Stt\Audio\AudioPrep;
use Carbon\CarbonInterval;
use Composer\InstalledVersions;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\MariaDbConnection;
use Illuminate\Database\QueryException;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;

require_once __DIR__.'/../../Support/alarm_mails.php';

/*
 * The deploy's check before it turns flags on (`php artisan echoledger:preflight`): one plain line per check, OK or what
 * is missing, exit 1 when anything is, and never a key. Every outside tool is a fake here.
 */

const PREFLIGHT_SONIOX_KEY = 'snx-preflight-secret-0123456789';

/** A name the relay's environment file could hold beside the pack: it must never reach the output. */
const PREFLIGHT_RELAY_SECRET = 'rls-preflight-secret-0123456789';

const PREFLIGHT_TURNSTILE_SECRET = '0x4AAAAAAApreflight-secret-0123456789';

/** config/session.php's `secure` as it reads with [$env] in the environment (null: not set); the environment comes back after. */
function preflightSessionSecure(array $env): mixed
{
    $saved = [];
    foreach ($env as $key => $value) {
        $saved[$key] = [$_ENV[$key] ?? null, $_SERVER[$key] ?? null, getenv($key)];
        if ($value === null) {
            unset($_ENV[$key], $_SERVER[$key]);
            putenv($key);
        } else {
            $_ENV[$key] = $_SERVER[$key] = $value;
            putenv($key.'='.$value);
        }
    }
    try {
        return (require config_path('session.php'))['secure'];
    } finally {
        foreach ($saved as $key => [$env, $server, $put]) {
            if ($env === null) {
                unset($_ENV[$key]);
            } else {
                $_ENV[$key] = $env;
            }
            if ($server === null) {
                unset($_SERVER[$key]);
            } else {
                $_SERVER[$key] = $server;
            }
            putenv($put === false ? $key : $key.'='.$put);
        }
    }
}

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
    // The web sign-up's anti-bot check has its keys (on by default), and the session cookie goes over HTTPS only.
    app(CredentialVault::class)->put('turnstile', 'site_key', '0x4AAAAAAApreflight-site');
    app(CredentialVault::class)->put('turnstile', 'secret_key', PREFLIGHT_TURNSTILE_SECRET);
    config(['session.secure' => true]);
    // The relay's environment file is not on this host until a test writes it; web/.env names a 2.x pack.
    config(['echoledger.preflight.relay_pack_dir' => preflightPack('2.2.0'), 'echoledger.preflight.relay_env_file' => $this->tmp.'/relay.env',
        'queue.default' => 'database', 'queue.connections.database.retry_after' => 960]);
    // qpdf on cron's PATH, where a worker the scheduler starts finds a bare name.
    mkdir($this->tmp.'/bin');
    file_put_contents($this->tmp.'/bin/qpdf', "#!/bin/sh\n");
    chmod($this->tmp.'/bin/qpdf', 0755);
    config(['echoledger.preflight.cron_path' => $this->tmp.'/bin:'.$this->tmp.'/nowhere']);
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
        ->expectsOutputToContain('OK       Database locks: ')
        ->expectsOutputToContain('OK       Anti-bot check (Turnstile): on.')
        ->expectsOutputToContain('OK       Session cookie (Secure): sent over HTTPS only.')
        ->expectsOutputToContain('OK       Debug mode (APP_DEBUG): off.')
        ->expectsOutputToContain('OK       Environment (APP_ENV): testing (on echoledger.test).')
        ->expectsOutputToContain('OK       Sessions in the database: array (production needs the database).')
        ->expectsOutputToContain('OK       Queue retry window (default): a job is given back after 960 s; the longest runs 900 s.')
        ->expectsOutputToContain('OK       Queue retry window (transcript-views): a job is given back after 1860 s; the longest runs 1800 s.')
        ->expectsOutputToContain('OK       Scheduler: last heartbeat 40 seconds ago.')
        ->expectsOutputToContain('OK       Queue worker (assist-prep): last heartbeat 0 seconds ago.')
        ->expectsOutputToContain('OK       Queue worker (transcript-views): last heartbeat 0 seconds ago.')
        ->expectsOutputToContain('OK       mpdf/mpdf: '.InstalledVersions::getPrettyVersion('mpdf/mpdf').', as composer.lock.')
        ->expectsOutputToContain('OK       filament/filament: '.InstalledVersions::getPrettyVersion('filament/filament').', as composer.lock.')
        ->expectsOutputToContain('Ready: every check passed.')
        ->doesntExpectOutputToContain(PREFLIGHT_SONIOX_KEY)
        ->doesntExpectOutputToContain(PREFLIGHT_TURNSTILE_SECRET)
        ->doesntExpectOutputToContain('MISSING')
        ->assertExitCode(0);
    expect(preflightChecks())->toHaveCount(25);
});

it('is red in production while the anti-bot check does not run, and says how to turn it on, never naming its keys', function () {
    app()->detectEnvironment(fn (): string => 'production');
    $check = fn (): array => preflightChecks()['Anti-bot check (Turnstile)'];
    expect($check())->toBe(['check' => 'Anti-bot check (Turnstile)', 'ok' => true, 'line' => 'OK       Anti-bot check (Turnstile): on.']);

    // Its keys are there, but staff switched it off on the Sign-up page.
    app(SettingsRepository::class)->set(Turnstile::SETTING, false);
    expect($check())->toMatchArray(['ok' => false, 'line' => 'MISSING  Anti-bot check (Turnstile): switched off: switch it on in Admin › Sign-up.']);
    $this->artisan('echoledger:preflight')
        ->expectsOutputToContain('MISSING  Anti-bot check (Turnstile): switched off')
        ->expectsOutputToContain('Not ready: fix what is missing')
        ->doesntExpectOutputToContain(PREFLIGHT_TURNSTILE_SECRET)
        ->assertExitCode(1);

    // No keys: the switch alone does nothing.
    app(SettingsRepository::class)->set(Turnstile::SETTING, true);
    app(CredentialVault::class)->forget('turnstile', 'secret_key');
    expect($check())->toMatchArray(['ok' => false,
        'line' => 'MISSING  Anti-bot check (Turnstile): not set: save its site key and secret in Admin › API Credentials › Turnstile.']);
    $this->artisan('echoledger:preflight')->doesntExpectOutputToContain('0x4AAAAAAApreflight')->assertExitCode(1);
});

it('lets a server that is not production go without the anti-bot check and the Secure cookie', function () {
    app(CredentialVault::class)->forget('turnstile', 'secret_key');
    config(['session.secure' => false]);

    expect(app()->isProduction())->toBeFalse()
        ->and(preflightChecks()['Anti-bot check (Turnstile)'])->toMatchArray(['ok' => true, 'line' => 'OK       Anti-bot check (Turnstile): off (production needs it on).'])
        ->and(preflightChecks()['Session cookie (Secure)'])->toMatchArray(['ok' => true, 'line' => 'OK       Session cookie (Secure): off (production needs it on).']);
});

it('is red in production when the session cookie may go over plain HTTP', function () {
    app()->detectEnvironment(fn (): string => 'production');
    config(['session.secure' => false]);

    expect(preflightChecks()['Session cookie (Secure)'])->toMatchArray(['ok' => false,
        'line' => 'MISSING  Session cookie (Secure): off: set SESSION_SECURE_COOKIE=true in .env, then php artisan config:cache.']);
    $this->artisan('echoledger:preflight')->expectsOutputToContain('MISSING  Session cookie (Secure)')->assertExitCode(1);
});

it('sends the session cookie over HTTPS only in production unless .env says otherwise, and the template says so', function () {
    // Production, or no APP_ENV at all (Laravel takes production then): Secure, unless SESSION_SECURE_COOKIE says no.
    expect(preflightSessionSecure(['APP_ENV' => 'production', 'SESSION_SECURE_COOKIE' => null]))->toBeTrue()
        ->and(preflightSessionSecure(['APP_ENV' => null, 'SESSION_SECURE_COOKIE' => null]))->toBeTrue()
        ->and(preflightSessionSecure(['APP_ENV' => 'production', 'SESSION_SECURE_COOKIE' => 'false']))->toBeFalse()
        // Elsewhere unset: Secure exactly when the request is HTTPS, so a copy on a laptop over plain http keeps its session.
        ->and(preflightSessionSecure(['APP_ENV' => 'local', 'SESSION_SECURE_COOKIE' => null]))->toBeNull()
        ->and(preflightSessionSecure(['APP_ENV' => 'testing', 'SESSION_SECURE_COOKIE' => null]))->toBeNull()
        ->and(preflightSessionSecure(['APP_ENV' => 'local', 'SESSION_SECURE_COOKIE' => 'true']))->toBeTrue()
        ->and((string) file_get_contents(base_path('.env.example')))->toMatch('/^SESSION_SECURE_COOKIE=true$/m');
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
        'line' => 'MISSING  PDF reader (qpdf): not found. Install qpdf, or set ASSIST_QPDF_BINARY to its full path.']);

    config(['assist_prep.qpdf' => '/opt/qpdf/bin/qpdf']);
    expect(preflightChecks()['PDF reader (qpdf)']['line'])->toBe('MISSING  PDF reader (qpdf): ASSIST_QPDF_BINARY is set, but qpdf does not run there.');
});

it('counts a bare qpdf only when cron\'s PATH has it, and a full path wherever it is', function () {
    // It runs from this shell (a PATH with /usr/local/bin, say), but a worker cron starts looks in /usr/bin:/bin only.
    unlink($this->tmp.'/bin/qpdf');
    expect(preflightChecks()['PDF reader (qpdf)'])->toMatchArray(['ok' => false,
        'line' => 'MISSING  PDF reader (qpdf): qpdf version 12.4.3 runs here, but not from cron\'s PATH ('.$this->tmp.'/bin:'.$this->tmp.'/nowhere), where the workers look: set ASSIST_QPDF_BINARY to its full path.']);

    config(['assist_prep.qpdf' => '/usr/local/bin/qpdf']);
    expect(preflightChecks()['PDF reader (qpdf)']['line'])->toBe('OK       PDF reader (qpdf): qpdf version 12.4.3.');
});

it('takes an unset RELAY_PACK_DIR as the relay\'s own pack', function () {
    $check = fn (): array => preflightChecks()['Relay prompt pack (RELAY_PACK_DIR)'];

    config(['echoledger.preflight.relay_pack_dir' => null]);
    expect($check())->toMatchArray(['ok' => true,
        'line' => 'OK       Relay prompt pack (RELAY_PACK_DIR): not set: the relay uses its own pack (its environment file is not on this host).']);
    // On the relay's host its file decides: no line there is the pack it carries, whatever web/.env says.
    config(['echoledger.preflight.relay_pack_dir' => preflightPack('1.2.0')]);
    file_put_contents($this->tmp.'/relay.env', "RELAY_BIND=127.0.0.1:8787\n# RELAY_PACK_DIR=/somewhere/old\n");
    expect($check())->toMatchArray(['ok' => true, 'line' => 'OK       Relay prompt pack (RELAY_PACK_DIR): not set: the relay uses its own pack.']);
});

it('reads the relay\'s environment file first, the last line that sets it as systemd does, and never prints the file', function () {
    $line = fn (): string => preflightChecks()['Relay prompt pack (RELAY_PACK_DIR)']['line'];
    config(['echoledger.preflight.relay_pack_dir' => preflightPack('1.2.0')]);
    $new = preflightPack('2.3.0');
    $old = preflightPack('1.9.0');

    file_put_contents($this->tmp.'/relay.env', 'RELAY_SECRET='.PREFLIGHT_RELAY_SECRET."\nRELAY_PACK_DIR=\"{$old}\"\nRELAY_PACK_DIR='{$new}'\n");
    expect($line())->toBe('OK       Relay prompt pack (RELAY_PACK_DIR): pack 2.3.0.');
    $this->artisan('echoledger:preflight')->doesntExpectOutputToContain(PREFLIGHT_RELAY_SECRET)->doesntExpectOutputToContain($new);

    file_put_contents($this->tmp.'/relay.env', "RELAY_PACK_DIR={$new}\nRELAY_PACK_DIR={$old}\n");
    expect($line())->toBe('MISSING  Relay prompt pack (RELAY_PACK_DIR): pack 1.9.0; the relay needs a 2.x pack.');
    // Set to nothing, the relay looks for a folder named "" and stops at start.
    file_put_contents($this->tmp.'/relay.env', "RELAY_PACK_DIR=\n");
    expect($line())->toBe('MISSING  Relay prompt pack (RELAY_PACK_DIR): set but empty: the relay won\'t start with it. Remove the line, or name a 2.x pack folder.');
});

it('says when the relay\'s environment file is there but this user can\'t read it', function () {
    $cant = 'MISSING  Relay prompt pack (RELAY_PACK_DIR): the relay\'s environment file can\'t be read by this user: give it mode 0644, as the relay\'s guide says (it holds no secret).';
    mkdir($this->tmp.'/relay.env');
    expect(preflightChecks()['Relay prompt pack (RELAY_PACK_DIR)']['line'])->toBe($cant);

    rmdir($this->tmp.'/relay.env');
    file_put_contents($this->tmp.'/relay.env', "RELAY_PACK_DIR=/x\n");
    chmod($this->tmp.'/relay.env', 0000);
    if (is_readable($this->tmp.'/relay.env')) {
        return; // root reads anything
    }
    expect(preflightChecks()['Relay prompt pack (RELAY_PACK_DIR)']['line'])->toBe($cant);
    chmod($this->tmp.'/relay.env', 0644);
});

it('needs a pack RELAY_PACK_DIR names to be a 2.x pack with nothing wrong in it', function () {
    $line = fn (): string => preflightChecks()['Relay prompt pack (RELAY_PACK_DIR)']['line'];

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

it('says what innodb_snapshot_isolation and the isolation really are for the app\'s own connection, and is red when one is not as we set it', function (string $version, ?string $value, array $level, string $line) {
    $before = config('database.default');
    DB::extend('preflight_maria', fn (array $config): MariaDbConnection => new class($version, array_filter(['innodb_snapshot_isolation' => $value, ...$level]), $config) extends MariaDbConnection
    {
        /**
         * @param  array<string, string>  $variables
         * @param  array<string, mixed>  $config
         */
        public function __construct(private readonly string $version, private readonly array $variables, array $config)
        {
            parent::__construct(fn () => throw new LogicException('No server is asked here.'), config: $config);
        }

        public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = [])
        {
            return $query === 'select version()' ? [(object) ['version()' => $this->version]]
                : array_map(fn (string $name): object => (object) ['Variable_name' => $name, 'Value' => $this->variables[$name]], array_keys($this->variables));
        }
    });
    config(['database.connections.preflight_maria' => ['driver' => 'mariadb'], 'database.default' => 'preflight_maria']);
    $check = preflightChecks()['Database locks'];
    config(['database.default' => $before]);

    expect($check['line'])->toBe($line)->and($check['ok'])->toBe(str_starts_with($line, 'OK'));
})->with([
    'off, as config/database.php sets it' => ['12.3.4-MariaDB', 'OFF', ['transaction_isolation' => 'READ-COMMITTED'], 'OK       Database locks: innodb_snapshot_isolation is OFF for this connection (12.3.4-MariaDB, READ-COMMITTED): a lock reads the newest row.'],
    'on, as the server comes' => ['12.3.4-MariaDB', 'ON', ['transaction_isolation' => 'READ-COMMITTED'], 'MISSING  Database locks: innodb_snapshot_isolation is ON (12.3.4-MariaDB): two saves that meet can end in an error. config/database.php switches it off: run php artisan config:cache.'],
    'a server without it' => ['10.4.28-MariaDB', null, ['tx_isolation' => 'READ-COMMITTED'], 'OK       Database locks: 10.4.28-MariaDB has no innodb_snapshot_isolation: a lock reads the newest row (READ-COMMITTED).'],
    'older rows inside a transaction, as the server comes' => ['12.3.4-MariaDB', 'OFF', ['transaction_isolation' => 'REPEATABLE-READ'], 'MISSING  Database locks: the isolation is REPEATABLE-READ (12.3.4-MariaDB): inside a transaction the app may decide from older rows. config/database.php sets READ COMMITTED: run php artisan config:cache.'],
]);

it('names a pending migration', function () {
    mkdir($this->tmp.'/migrations');
    file_put_contents($this->tmp.'/migrations/2099_01_01_000000_preflight_probe.php',
        "<?php\nreturn new class extends Illuminate\\Database\\Migrations\\Migration { public function up(): void {} public function down(): void {} };\n");
    app('migrator')->path($this->tmp.'/migrations');

    expect(preflightChecks()['Database migrations']['line'])
        ->toBe('MISSING  Database migrations: 1 pending (the first: 2099_01_01_000000_preflight_probe): run php artisan migrate --force.');
});

it('needs each connection to give a job back only a minute after its longest job', function () {
    config(['queue.connections.database.retry_after' => 90]);
    expect(preflightChecks()['Queue retry window (default)'])->toMatchArray(['ok' => false,
        'line' => 'MISSING  Queue retry window (default): a job is given back after 90 s, but one may run 900 s, so another worker would take it over: set DB_QUEUE_RETRY_AFTER=960.']);

    config(['queue.default' => 'redis', 'queue.connections.redis.retry_after' => 90]);
    expect(preflightChecks()['Queue retry window (default)']['line'])->toEndWith('set REDIS_QUEUE_RETRY_AFTER=960.');
    config(['queue.connections.redis.retry_after' => 960]);
    expect(preflightChecks()['Queue retry window (default)']['ok'])->toBeTrue();

    // A transcript's views may run 30 minutes: their own connection gives one back only after 1860 s.
    config(['queue.connections.transcript-views.retry_after' => 960]);
    $checks = preflightChecks();
    expect($checks['Queue retry window (transcript-views)'])->toMatchArray(['ok' => false,
        'line' => 'MISSING  Queue retry window (transcript-views): a job is given back after 960 s, but one may run 1800 s, so another worker would take it over: raise its retry_after in config/queue.php to 1860.'])
        ->and($checks['Queue retry window (ai-exports)']['ok'])->toBeTrue()
        ->and($checks['Queue retry window (assist-reports)']['line'])->toBe('OK       Queue retry window (assist-reports): a job is given back after 480 s; the longest runs 420 s.')
        ->and($checks['Queue retry window (assist-prep)']['line'])->toBe('OK       Queue retry window (assist-prep): a job is given back after 240 s; the longest runs 180 s.');
});

it('needs no retry window when jobs run in the request', function () {
    config(['queue.default' => 'sync']);

    expect(preflightChecks()['Queue retry window'])->toMatchArray(['ok' => true,
        'line' => 'OK       Queue retry window: jobs run in the request (sync): nothing is given back.']);
});

it('reads every job in app/Jobs, on the connection it is sent to, with its own $timeout', function () {
    // Every queued job in app/Jobs, so a new one can't slip past the retry window.
    $jobs = collect((new Filesystem)->files(app_path('Jobs')))
        ->map(fn (SplFileInfo $file): string => 'App\\Jobs\\'.$file->getBasename('.php'))
        ->filter(fn (string $class): bool => is_subclass_of($class, ShouldQueue::class))
        ->sort()->values()->all();
    expect($jobs)->not->toBeEmpty()
        ->and(collect(DeployPreflight::JOBS)->keys()->sort()->values()->all())->toBe($jobs);

    config(['madad.open' => true]); // Its queue has a worker only then.
    foreach (DeployPreflight::JOBS as $job => $connection) {
        // The connection its own source sends it to (onConnection(X::QUEUE)), or none: the default one.
        $source = (string) file_get_contents((new ReflectionClass($job))->getFileName());
        $sent = preg_match('/onConnection\((\w+)::QUEUE\)/', $source, $m) === 1
            ? constant(($m[1] === 'self' || $m[1] === 'static' ? $job : 'App\\Jobs\\'.$m[1]).'::QUEUE')
            : null;
        expect($connection)->toBe($sent, $job);
        if ($connection !== null) {
            expect(DeployPreflight::ownQueues())->toContain($connection)
                ->and(config("queue.connections.{$connection}"))->toBeArray();
        }
    }

    expect(DeployPreflight::longestJobs())->toMatchArray([
        'database' => 900, 'assist-reports' => 420, 'assist-prep' => 180, 'ai-exports' => 900, 'transcript-views' => 1800, 'madad-reading' => 420,
    ]);
});

it('looks for the worker that reads calls for facts only while Madad is open', function () {
    expect(preflightChecks())->not->toHaveKey('Queue worker (madad-reading)');

    config(['madad.open' => true]);
    $checks = preflightChecks();
    expect($checks['Queue worker (madad-reading)']['ok'])->toBeFalse()
        ->and($checks['Queue retry window (madad-reading)']['line'])->toBe('OK       Queue retry window (madad-reading): a job is given back after 480 s; the longest runs 420 s.');
    Cache::put(Uptime::WORKER.'madad-reading', now()->getTimestamp());
    expect(preflightChecks()['Queue worker (madad-reading)']['ok'])->toBeTrue();
});

it('lets a worker busy with a long job go without a beat for as long as its queue gives a job back, and a minute', function () {
    // 15 minutes: the default queue and ai-exports run 900 s jobs (given back after 960 s), a transcript's views 1800 s
    // (after 1860 s); Get ready's take 180 s.
    foreach (['default', ...DeployPreflight::OWN_QUEUES] as $queue) {
        Cache::put(Uptime::WORKER.$queue, now()->subMinutes(15)->getTimestamp());
    }

    $checks = preflightChecks();
    expect($checks['Queue worker (default)']['ok'])->toBeTrue()
        ->and($checks['Queue worker (ai-exports)']['ok'])->toBeTrue()
        ->and($checks['Queue worker (transcript-views)']['ok'])->toBeTrue()
        ->and($checks['Queue worker (assist-reports)']['ok'])->toBeFalse()
        ->and($checks['Queue worker (assist-prep)']['line'])->toStartWith('MISSING  Queue worker (assist-prep): last heartbeat 15 minutes ago.')
        ->and(DeployPreflight::workerStaleSeconds('default'))->toBe(1020)
        ->and(DeployPreflight::workerStaleSeconds('ai-exports'))->toBe(1020)
        ->and(DeployPreflight::workerStaleSeconds('assist-reports'))->toBe(600)
        ->and(DeployPreflight::workerStaleSeconds('assist-prep'))->toBe(600)
        ->and(DeployPreflight::workerStaleSeconds('transcript-views'))->toBe(1920);
});

it('says a check could not be run when the database or the cache does not answer, and logs only the error\'s kind', function () {
    Log::spy();
    $default = config('database.default');
    // A database that refuses: its error names the host and the database, which must stay out of the output and the log.
    config(['database.connections.preflight_down' => ['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 1, 'database' => 'el_prod_db',
        'username' => 'el_app', 'password' => 'x', 'options' => [PDO::ATTR_TIMEOUT => 1]], 'database.default' => 'preflight_down']);

    $this->artisan('echoledger:preflight')
        ->expectsOutputToContain('MISSING  Soniox key (the captions fallback): could not be checked (the database did not answer).')
        ->expectsOutputToContain('MISSING  Database migrations: could not be checked (the database did not answer).')
        ->doesntExpectOutputToContain('127.0.0.1')->doesntExpectOutputToContain('el_prod_db')->doesntExpectOutputToContain('SQLSTATE')
        ->assertExitCode(1);
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => $message === 'Deploy preflight: a check could not run'
        && $context['check'] === 'Soniox key (the captions fallback)' && in_array($context['error'], [QueryException::class, PDOException::class], true)
        && count($context) === 2);
    config(['database.default' => $default]);

    Cache::shouldReceive('get')->andThrow(new RuntimeException('Connection refused [tcp://cache-3.internal:6379]'));
    $checks = preflightChecks();
    expect($checks['Scheduler']['line'])->toBe('MISSING  Scheduler: could not be checked (the cache did not answer).')
        ->and($checks['Queue worker (assist-prep)']['line'])->toBe('MISSING  Queue worker (assist-prep): could not be checked (the cache did not answer).')
        ->and(json_encode($checks))->not->toContain('cache-3.internal');
});

it('never pauses or stops a worker: its beat answers nothing, also when the cache is down', function () {
    Uptime::forgetWorkerBeats();
    expect(app('events')->until(new Looping('redis', 'default')))->toBeNull();

    Uptime::forgetWorkerBeats();
    Cache::shouldReceive('put')->andThrow(new RuntimeException('Connection refused'));
    expect(app('events')->until(new Looping('redis', 'default')))->toBeNull();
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

it('tells shared hosting how to put qpdf in the account\'s home, and the template names its full path', function () {
    $template = (string) file_get_contents(base_path('.env.example'));
    $deploy = (string) file_get_contents(base_path('DEPLOY.md'));

    // Commented out: an empty ASSIST_QPDF_BINARY= would be the binary's name, and no qpdf would run.
    expect($template)->toMatch('/^# ASSIST_QPDF_BINARY=\/home\/[A-Za-z]+\/bin\/qpdf$/m')
        ->not->toMatch('/^ASSIST_QPDF_BINARY=/m')
        // No sudo: the official Linux build unpacked into the home folder, checked where the workers will run it.
        ->and($deploy)->toContain('## qpdf on shared hosting (no sudo)')
        ->toContain('bin-linux-x86_64.zip')
        ->toContain('~/bin/qpdf --version')
        ->toContain('ASSIST_QPDF_BINARY=/home/')
        // The guide names the preflight line that fails without it, as the check names it.
        ->toContain('php artisan echoledger:preflight')
        ->toContain('`PDF reader (qpdf)`')
        ->and(preflightChecks())->toHaveKey('PDF reader (qpdf)');
});

/** The alerts the webhook got, each as [title, lines]. */
function preflightAlerts(): array
{
    return collect(Http::recorded())->map(fn (array $pair): array => [$pair[0]['title'], $pair[0]['lines']])->values()->all();
}

/** The scheduler and each queue's worker beat now, as on a running server. */
function preflightBeats(): void
{
    Cache::put(Uptime::HEARTBEAT, now()->getTimestamp());
    Uptime::forgetWorkerBeats();
    foreach (['default', ...DeployPreflight::OWN_QUEUES] as $queue) {
        event(new Looping('database', $queue));
    }
}

describe('every hour, with --report (QA-H10)', function () {
    beforeEach(function () {
        config(['echoledger.alerts.cache_store' => 'array', 'echoledger.alerts.webhook_url' => 'https://alerts.example/hook']);
        Http::fake(['alerts.example/*' => Http::response('{}')]);
        Sleep::fake();
    });

    it('is scheduled every hour with --report', function () {
        $events = collect(app(Schedule::class)->events())->filter(fn (Event $e): bool => str_contains((string) $e->command, 'echoledger:preflight'));

        expect($events)->toHaveCount(1)
            ->and((string) $events->first()->command)->toContain('echoledger:preflight --report')
            ->and($events->first()->expression)->toBe('45 * * * *');
    });

    it('tells nothing while every check passes', function () {
        $this->artisan('echoledger:preflight --report')->assertExitCode(0);

        Http::assertNothingSent();
        Sleep::assertNeverSlept();
    });

    it('checks a failing check again a minute later, and tells nothing when it passes then', function () {
        // A qpdf that is not there at the first look only (a worker or a tool that was starting).
        app()->instance(PdfTool::class, new class extends PdfTool
        {
            private int $asked = 0;

            public function __construct() {}

            public function version(): ?string
            {
                return $this->asked++ === 0 ? null : 'qpdf version 12.4.3';
            }
        });

        $this->artisan('echoledger:preflight --report')->assertExitCode(0);

        Sleep::assertSleptTimes(1);
        Sleep::assertSlept(fn (CarbonInterval $duration): bool => (int) $duration->totalSeconds === 60);
        Http::assertNothingSent();
    });

    it('tells a failing check off the server with its line only, never a key, and logs only its name', function () {
        Log::spy();
        preflightQpdf(null);

        $this->artisan('echoledger:preflight --report')->assertExitCode(1);

        Sleep::assertSleptTimes(1);
        expect(preflightAlerts())->toBe([['Preflight: 1 check failed on echoledger.test', [
            'PDF reader (qpdf): not found. Install qpdf, or set ASSIST_QPDF_BINARY to its full path.',
            'On the server: php artisan echoledger:preflight shows every check.',
            'Time: '.now()->utc()->format('Y-m-d H:i:s').' UTC',
        ]]]);
        Http::assertSent(fn (Request $request): bool => ! str_contains($request->body(), PREFLIGHT_SONIOX_KEY) && ! str_contains($request->body(), 'OK '));
        Log::shouldHaveReceived('warning')->with('Deploy preflight: checks failing', ['checks' => ['PDF reader (qpdf)']])->once();
    });

    it('tells the same failure one time, a new one at once, and one time that it passes again', function () {
        preflightQpdf(null);
        $this->artisan('echoledger:preflight --report');
        foreach ([2, 24, 24] as $hours) {
            $this->travel($hours)->hours();
            preflightBeats();
            $this->artisan('echoledger:preflight --report');
        }
        expect(preflightAlerts())->toHaveCount(1);

        // Another check fails too: a problem of its own, told at once, without the one that is known.
        app(SettingsRepository::class)->set(StreamingStarts::SETTING, 20);
        $this->artisan('echoledger:preflight --report');
        expect(preflightAlerts())->toHaveCount(2)
            ->and(preflightAlerts()[1][0])->toBe('Preflight: 1 check failed on echoledger.test')
            ->and(preflightAlerts()[1][1][0])->toBe('AssemblyAI new live sessions per minute: 20 stored, the AssemblyAI plan allows 5: set it in Admin › Settings › New live sessions per minute.');

        // The first is fixed, the second goes on: only the first is over.
        preflightQpdf('qpdf version 12.4.3');
        $this->artisan('echoledger:preflight --report')->assertExitCode(1);
        expect(preflightAlerts())->toHaveCount(3)->and(preflightAlerts()[2][0])->toBe('Over: Preflight: 1 check failed on echoledger.test');

        // Fixed: said once, then nothing.
        app(SettingsRepository::class)->set(StreamingStarts::SETTING, 5);
        $this->artisan('echoledger:preflight --report')->assertExitCode(0);
        $this->travel(1)->hours();
        preflightBeats();
        $this->artisan('echoledger:preflight --report')->assertExitCode(0);
        expect(preflightAlerts())->toHaveCount(4)->and(preflightAlerts()[3][0])->toBe('Over: Preflight: 1 check failed on echoledger.test');
    });

    it('is one mail in three lines when several checks fail together, for they often have one cause', function () {
        config(['echoledger.alerts.webhook_url' => null, 'echoledger.alerts.email' => 'owner@example.test']);
        preflightQpdf(null);
        app(SettingsRepository::class)->set(StreamingStarts::SETTING, 20);
        $this->artisan('echoledger:preflight --report');
        expect(alarmMails())->toHaveCount(1);
        expectThreeLines(alarmMails()[0]);
    });

    it('tells nothing without --report or with no alert address, and tells the failure once an address is set', function () {
        preflightQpdf(null);
        $this->artisan('echoledger:preflight')->assertExitCode(1);
        Http::assertNothingSent();
        Sleep::assertNeverSlept();

        config(['echoledger.alerts.webhook_url' => null]);
        $this->artisan('echoledger:preflight --report')->assertExitCode(1);
        Http::assertNothingSent();

        config(['echoledger.alerts.webhook_url' => 'https://alerts.example/hook']);
        $this->artisan('echoledger:preflight --report');
        expect(preflightAlerts())->toHaveCount(1)->and(preflightAlerts()[0][0])->toBe('Preflight: 1 check failed on echoledger.test');
    });
});

it('is red in production while debug mode is on, and lets another server go with a note (SW-10)', function () {
    config(['app.debug' => true]);
    expect(preflightChecks()['Debug mode (APP_DEBUG)'])->toMatchArray(['ok' => true, 'line' => 'OK       Debug mode (APP_DEBUG): on (production needs it off).']);

    app()->detectEnvironment(fn (): string => 'production');
    expect(preflightChecks()['Debug mode (APP_DEBUG)'])->toMatchArray(['ok' => false,
        'line' => 'MISSING  Debug mode (APP_DEBUG): on: error pages show code and settings. Set APP_DEBUG=false in .env, then php artisan config:cache.']);
    $this->artisan('echoledger:preflight')->expectsOutputToContain('MISSING  Debug mode (APP_DEBUG)')->assertExitCode(1);

    config(['app.debug' => false]);
    expect(preflightChecks()['Debug mode (APP_DEBUG)']['ok'])->toBeTrue();
});

it('is red when a development environment serves a public address, and lets staging and local machines go (SW-10)', function () {
    $check = fn (string $env, string $url): array => (function () use ($env, $url): array {
        app()->detectEnvironment(fn (): string => $env);
        config(['app.url' => $url]);

        return preflightChecks()['Environment (APP_ENV)'];
    })();

    expect($check('local', 'https://echoledger.example.com'))->toMatchArray(['ok' => false,
        'line' => 'MISSING  Environment (APP_ENV): local on echoledger.example.com: set APP_ENV=production in .env, then php artisan config:cache.'])
        ->and($check('local', 'http://localhost:8000')['ok'])->toBeTrue()
        ->and($check('testing', 'https://echoledger.test')['ok'])->toBeTrue()
        ->and($check('staging', 'https://staging.echoledger.example.com'))->toMatchArray(['ok' => true, 'line' => 'OK       Environment (APP_ENV): staging.'])
        ->and($check('production', 'https://echoledger.example.com')['ok'])->toBeTrue();
});

it('checks debug mode as in production on any public address, whatever the environment is called (SW-10)', function (string $env) {
    app()->detectEnvironment(fn (): string => $env);
    config(['app.url' => 'https://echoledger.example.com', 'app.debug' => true]);

    expect(preflightChecks()['Debug mode (APP_DEBUG)']['ok'])->toBeFalse();

    // A machine of one's own keeps debug mode.
    config(['app.url' => 'http://localhost:8000']);
    expect(preflightChecks()['Debug mode (APP_DEBUG)']['ok'])->toBeTrue();
})->with(['staging', 'Production', 'prod', 'production ']);

it('checks the anti-bot check and the Secure cookie as in production on any public address, whatever the environment is called', function (string $env) {
    app()->detectEnvironment(fn (): string => $env);
    app(CredentialVault::class)->forget('turnstile', 'secret_key');
    config(['app.url' => 'https://echoledger.example.com', 'session.secure' => false]);

    expect(preflightChecks()['Anti-bot check (Turnstile)']['ok'])->toBeFalse()
        ->and(preflightChecks()['Session cookie (Secure)']['ok'])->toBeFalse();

    // A machine of one's own goes without them.
    config(['app.url' => 'http://localhost:8000']);
    expect(preflightChecks()['Anti-bot check (Turnstile)']['ok'])->toBeTrue()
        ->and(preflightChecks()['Session cookie (Secure)']['ok'])->toBeTrue();
})->with(['staging', 'Production', 'prod', 'production ']);

it('is red when production is not spelled as Laravel knows it (SW-10)', function (string $env) {
    app()->detectEnvironment(fn (): string => $env);
    config(['app.url' => 'https://echoledger.example.com']);

    expect(preflightChecks()['Environment (APP_ENV)'])->toMatchArray(['ok' => false,
        'line' => 'MISSING  Environment (APP_ENV): "'.$env.'" is not "production": set APP_ENV=production in .env, then php artisan config:cache.']);
})->with(['Production', 'prod', 'production ', 'LIVE']);

it('suggests the warning log level in the example environment file (SW-10)', function () {
    expect((string) file_get_contents(base_path('.env.example')))->toContain("\nLOG_LEVEL=warning\n")->not->toContain('LOG_LEVEL=debug');
});

it('is red in production unless browsers\' sessions are kept in the database, where signing out everywhere ends them (SW-29)', function () {
    config(['session.driver' => 'file']);
    expect(preflightChecks()['Sessions in the database'])->toMatchArray(['ok' => true, 'line' => 'OK       Sessions in the database: file (production needs the database).']);

    app()->detectEnvironment(fn (): string => 'production');
    expect(preflightChecks()['Sessions in the database'])->toMatchArray(['ok' => false,
        'line' => 'MISSING  Sessions in the database: file: set SESSION_DRIVER=database in .env, then php artisan config:cache; signing out everywhere cannot end browsers otherwise.']);
    $this->artisan('echoledger:preflight')->expectsOutputToContain('MISSING  Sessions in the database')->assertExitCode(1);

    config(['session.driver' => 'database']);
    expect(preflightChecks()['Sessions in the database']['ok'])->toBeTrue();
});

it('checks the session store as in production on any public address, whatever the environment is called (SW-29, SW-10)', function (string $env) {
    app()->detectEnvironment(fn (): string => $env);
    config(['app.url' => 'https://echoledger.example.com', 'session.driver' => 'file']);

    expect(preflightChecks()['Sessions in the database']['ok'])->toBeFalse();

    // A machine of one's own keeps file sessions.
    config(['app.url' => 'http://localhost:8000']);
    expect(preflightChecks()['Sessions in the database']['ok'])->toBeTrue();
})->with(['staging', 'Production', 'prod', 'production ']);
