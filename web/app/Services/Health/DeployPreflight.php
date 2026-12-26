<?php

declare(strict_types=1);

namespace App\Services\Health;

use App\Jobs\AssembleRecordingJob;
use App\Jobs\BuildAssistPrepJob;
use App\Jobs\CompareAfterCallJob;
use App\Jobs\DescribeScreenJob;
use App\Jobs\DoubleCheckJob;
use App\Jobs\EngineFallbackJob;
use App\Jobs\ExtractClientFileJob;
use App\Jobs\FileRequestSubmissionJob;
use App\Jobs\HoldRequestUploadJob;
use App\Jobs\MakeAccountExportJob;
use App\Jobs\MakeAgreedPaperJob;
use App\Jobs\MakeAiExportJob;
use App\Jobs\MakeAssistReportJob;
use App\Jobs\MakeAutoTitleJob;
use App\Jobs\MakeCallNotesJob;
use App\Jobs\MakeNameFormsJob;
use App\Jobs\MakePageDraftJob;
use App\Jobs\MakeSuggestedFixesJob;
use App\Jobs\MakeTranscriptViewsJob;
use App\Jobs\ProcessFreemiusWebhookJob;
use App\Jobs\ProcessSttWebhookJob;
use App\Jobs\ReadAssistPrepItemJob;
use App\Jobs\ReadForFactsJob;
use App\Jobs\RefreshClientBriefJob;
use App\Jobs\ScoreAccuracyJob;
use App\Jobs\ShortNoteCheckJob;
use App\Jobs\TranscribeFinalJob;
use App\Jobs\UpdateLiveFactsJob;
use App\Jobs\UpdateLiveSummaryJob;
use App\Jobs\WriteSentencesJob;
use App\Services\Accounts\Turnstile;
use App\Services\Assist\PrepVoice;
use App\Services\Assist\PromptPack;
use App\Services\CredentialVault;
use App\Services\Documents\PdfTool;
use App\Services\Usage\StreamingStarts;
use App\Services\WebSessions;
use App\Stt\Audio\AudioPrep;
use Closure;
use Composer\InstalledVersions;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PDOException;
use ReflectionClass;
use Throwable;

/**
 * What a deploy checks before it turns flags on (`php artisan echoledger:preflight`, run as the web user,
 * docs/ADMIN_GUIDE.md "Before turning on flags"): one line per check, OK or what is missing and how to fix it. A line
 * names whether a key is set, never the key, a password, a file's contents or where a secret is kept. A check that
 * fails to run (the database or the cache down) says it could not be checked; the log gets only the error's class.
 */
final class DeployPreflight
{
    /** The prompt pack major version the relay takes since API_ASSIST 1.9.0-u. */
    public const PACK_MAJOR = 2;

    /**
     * The queues with a connection of their own (config/queue.php, each with its worker): their workers must be alive
     * besides the default connection's.
     */
    public const OWN_QUEUES = ['assist-reports', 'assist-prep', 'ai-exports', 'transcript-views'];

    /** @return list<string> those that have a worker here: the one that reads calls for facts runs only while Madad is open */
    public static function ownQueues(): array
    {
        return [...self::OWN_QUEUES, ...(config('madad.open') === true ? [ReadForFactsJob::QUEUE] : [])];
    }

    /**
     * The default worker's --timeout (routes/console.php, docs/DEPLOY_VPS.md): a queued mail, or a job with no $timeout
     * of its own, runs that long at most.
     */
    public const DEFAULT_WORKER_SECONDS = 900;

    /**
     * Every queued job and its connection: null for the default one, else its own (the job's QUEUE). The retry window
     * reads each one's $timeout from here; a test holds this list to app/Jobs, so no job is ever left out.
     *
     * @var array<class-string, string|null>
     */
    public const JOBS = [
        AssembleRecordingJob::class => null,
        CompareAfterCallJob::class => null,
        DescribeScreenJob::class => null,
        DoubleCheckJob::class => null,
        EngineFallbackJob::class => null,
        ExtractClientFileJob::class => null,
        FileRequestSubmissionJob::class => null,
        HoldRequestUploadJob::class => null,
        MakeAccountExportJob::class => null,
        MakeAgreedPaperJob::class => null,
        MakeAutoTitleJob::class => null,
        MakeCallNotesJob::class => null,
        MakeNameFormsJob::class => null,
        MakeSuggestedFixesJob::class => null,
        ProcessFreemiusWebhookJob::class => null,
        ProcessSttWebhookJob::class => null,
        RefreshClientBriefJob::class => null,
        ScoreAccuracyJob::class => null,
        ShortNoteCheckJob::class => null,
        TranscribeFinalJob::class => null,
        UpdateLiveFactsJob::class => null,
        UpdateLiveSummaryJob::class => null,
        WriteSentencesJob::class => null,
        MakeAssistReportJob::class => MakeAssistReportJob::QUEUE,
        BuildAssistPrepJob::class => BuildAssistPrepJob::QUEUE,
        ReadAssistPrepItemJob::class => BuildAssistPrepJob::QUEUE,
        MakeAiExportJob::class => MakeAiExportJob::QUEUE,
        MakeTranscriptViewsJob::class => MakeTranscriptViewsJob::QUEUE,
        ReadForFactsJob::class => ReadForFactsJob::QUEUE,
        MakePageDraftJob::class => ReadForFactsJob::QUEUE,
    ];

    /**
     * A connection gives a job back to another worker at least this long after its longest job may run: never while one
     * still runs, else the second worker marks it failed (a failed_jobs row and an alert mail) or does it twice.
     */
    public const RETRY_MARGIN_SECONDS = 60;

    /** A worker busy with a job writes no beat, so its beat may be as old as the job: this much past retry_after. */
    public const WORKER_STALE_MARGIN_SECONDS = 60;

    public function __construct(
        private readonly PdfTool $pdf,
        private readonly AudioPrep $audio,
        private readonly CredentialVault $vault,
        private readonly StreamingStarts $starts,
        private readonly Turnstile $turnstile,
    ) {}

    /**
     * Every check, in the order a deploy reads them.
     *
     * @return list<array{check: string, ok: bool, line: string}>
     */
    public function checks(): array
    {
        return [
            $this->guard('PDF reader (qpdf)', fn (): array => $this->qpdf()),
            $this->guard('Relay prompt pack (RELAY_PACK_DIR)', fn (): array => $this->relayPack()),
            $this->guard('Voice notes and voice words', fn (): array => $this->voice(), 'the database'),
            $this->guard('Soniox key (the captions fallback)', fn (): array => $this->soniox(), 'the database'),
            $this->guard('AssemblyAI new live sessions per minute', fn (): array => $this->assemblyAiStarts(), 'the database'),
            $this->guard('Database migrations', fn (): array => $this->migrations(), 'the database'),
            $this->guard('Database locks', fn (): array => $this->locks(), 'the database'),
            $this->guard('Anti-bot check (Turnstile)', fn (): array => $this->antiBot(), 'the database'),
            $this->guard('Session cookie (Secure)', fn (): array => $this->secureCookie()),
            $this->guard('Debug mode (APP_DEBUG)', fn (): array => $this->debugMode()),
            $this->guard('Environment (APP_ENV)', fn (): array => $this->environment()),
            $this->guard('Sessions in the database', fn (): array => $this->sessionDriver(), 'the database'),
            ...$this->retryWindows(),
            $this->guard('Scheduler', fn (): array => $this->scheduler(), 'the cache'),
            ...$this->workers(),
            ...$this->packages(),
        ];
    }

    /** @param  list<array{check: string, ok: bool, line: string}>  $checks */
    public static function passed(array $checks): bool
    {
        return ! in_array(false, array_column($checks, 'ok'), true);
    }

    /**
     * [$check]'s line; when it throws (the database or the cache down), "could not be checked" with what did not answer,
     * and only the error's class in the log: its message may name a host or a user.
     *
     * @param  Closure(): array{check: string, ok: bool, line: string}  $check
     * @return array{check: string, ok: bool, line: string}
     */
    private function guard(string $name, Closure $check, ?string $reads = null): array
    {
        try {
            return $check();
        } catch (Throwable $e) {
            Log::warning('Deploy preflight: a check could not run', ['check' => $name, 'error' => $e::class]);
            $cause = match (true) {
                $e instanceof QueryException, $e instanceof PDOException => 'the database did not answer',
                $reads !== null => $reads.' did not answer',
                default => 'an error, its kind in the log',
            };

            return self::result($name, false, 'could not be checked ('.$cause.').');
        }
    }

    /**
     * qpdf runs, from where the workers find it: a bare name (ASSIST_QPDF_BINARY unset, or `qpdf`) only counts when it
     * is on cron's PATH, as a worker the scheduler starts has no other.
     *
     * @return array{check: string, ok: bool, line: string}
     */
    private function qpdf(): array
    {
        $name = 'PDF reader (qpdf)';
        $binary = (string) config('assist_prep.qpdf', 'qpdf');
        $bare = ! str_contains($binary, '/');
        $version = $this->pdf->version();
        if ($version === null) {
            return self::result($name, false, $bare
                ? 'not found. Install qpdf, or set ASSIST_QPDF_BINARY to its full path.'
                : 'ASSIST_QPDF_BINARY is set, but qpdf does not run there.');
        }
        if ($bare && ! self::onCronPath($binary)) {
            return self::result($name, false, $version.' runs here, but not from cron\'s PATH ('.self::cronPath().'), where the workers look: set ASSIST_QPDF_BINARY to its full path.');
        }

        return self::result($name, true, $version.'.');
    }

    /** cron's PATH, where a bare command name is looked up (/usr/bin:/bin). */
    private static function cronPath(): string
    {
        return (string) config('echoledger.preflight.cron_path', '/usr/bin:/bin');
    }

    private static function onCronPath(string $command): bool
    {
        foreach (array_filter(explode(':', self::cronPath())) as $dir) {
            if (is_file($dir.'/'.$command) && is_executable($dir.'/'.$command)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The relay's own setting: its environment file (/etc/assist-relay/relay.env) when it is on this host, else
     * RELAY_PACK_DIR in web/.env. Unset, the relay uses the pack it carries; set, the folder must hold a 2.x pack.
     *
     * @return array{check: string, ok: bool, line: string}
     */
    private function relayPack(): array
    {
        $name = 'Relay prompt pack (RELAY_PACK_DIR)';
        $file = (string) config('echoledger.preflight.relay_env_file');
        $here = $file !== '' && file_exists($file);
        if ($here && (! is_file($file) || ! is_readable($file))) {
            return self::result($name, false, 'the relay\'s environment file can\'t be read by this user: give it mode 0644, as the relay\'s guide says (it holds no secret).');
        }
        $dir = $here ? self::relayEnvValue((string) file_get_contents($file)) : trim((string) config('echoledger.preflight.relay_pack_dir'));
        if ($dir === null || (! $here && $dir === '')) {
            return self::result($name, true, $here ? 'not set: the relay uses its own pack.'
                : 'not set: the relay uses its own pack (its environment file is not on this host).');
        }
        if ($dir === '') {
            return self::result($name, false, 'set but empty: the relay won\'t start with it. Remove the line, or name a 2.x pack folder.');
        }
        if (! is_dir($dir)) {
            return self::result($name, false, 'set, but the folder is not there.');
        }
        $pack = new PromptPack($dir);
        try {
            $version = $pack->version();
        } catch (Throwable) {
            return self::result($name, false, 'set, but the folder holds no readable pack (manifest.json).');
        }
        if ((int) explode('.', $version)[0] < self::PACK_MAJOR) {
            return self::result($name, false, 'pack '.($version !== '' ? $version : 'with no version').'; the relay needs a 2.x pack.');
        }
        $problems = $pack->problems();

        return self::result($name, $problems === [], $problems === [] ? 'pack '.$version.'.' : 'pack '.$version.' has '.count($problems).' problem(s): '.$problems[0]);
    }

    /** @return array{check: string, ok: bool, line: string} */
    private function voice(): array
    {
        $name = 'Voice notes and voice words';
        if ($this->audio->ffmpeg() === null) {
            return self::result($name, false, 'ffmpeg not found. Install it, or set FFMPEG_PATH to where it is.');
        }
        $engine = app(PrepVoice::class)->engine();

        return self::result($name, $engine !== null, $engine !== null
            ? 'ffmpeg found; heard by '.$engine->getLabel().'.'
            : 'ffmpeg found, but no engine that hears a clip has its key (Soniox, Groq, Gemini or ElevenLabs): Admin › API Credentials.');
    }

    /** @return array{check: string, ok: bool, line: string} */
    private function soniox(): array
    {
        $set = $this->vault->has('soniox', 'api_key');

        return self::result('Soniox key (the captions fallback)', $set, $set ? 'set.' : 'not set: Admin › API Credentials › Soniox.');
    }

    /** @return array{check: string, ok: bool, line: string} */
    private function assemblyAiStarts(): array
    {
        $want = (int) config('echoledger.preflight.assemblyai_starts_per_minute', 5);
        $have = $this->starts->accountLimit();

        return self::result('AssemblyAI new live sessions per minute', $have === $want, $have === $want
            ? $have.', as the AssemblyAI plan allows.'
            : $have.' stored, the AssemblyAI plan allows '.$want.': set it in Admin › Settings › New live sessions per minute.');
    }

    /** @return array{check: string, ok: bool, line: string} */
    private function migrations(): array
    {
        $name = 'Database migrations';
        /** @var Migrator $migrator */
        $migrator = app('migrator');
        if (! $migrator->repositoryExists()) {
            return self::result($name, false, 'the migrations table is missing: run php artisan migrate --force.');
        }
        $files = array_keys($migrator->getMigrationFiles([database_path('migrations'), ...$migrator->paths()]));
        $pending = array_values(array_diff($files, $migrator->getRepository()->getRan()));

        return self::result($name, $pending === [], $pending === [] ? 'none pending.'
            : count($pending).' pending (the first: '.$pending[0].'): run php artisan migrate --force.');
    }

    /**
     * A lock reads the newest row: MariaDB's `innodb_snapshot_isolation` (on by default since 11.6.2) is off for the app's
     * own connection (config/database.php), else a save that meets another one ends in error 1020, a 500 for the person.
     * And a transaction sees what others have saved by now (READ COMMITTED), as everywhere the app is tested. Read from the
     * connection itself, so a settings file cached before a deploy shows here too.
     *
     * @return array{check: string, ok: bool, line: string}
     */
    private function locks(): array
    {
        $name = 'Database locks';
        $connection = DB::connection();
        if (! in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            return self::result($name, true, $connection->getDriverName().' (production uses MariaDB or MySQL).');
        }
        $version = (string) $connection->scalar('select version()');
        $is = array_change_key_case(array_column($connection->select("show session variables where Variable_name in ('innodb_snapshot_isolation', 'transaction_isolation', 'tx_isolation')"), 'Value', 'Variable_name'));
        $value = isset($is['innodb_snapshot_isolation']) ? strtoupper((string) $is['innodb_snapshot_isolation']) : null;
        // MariaDB before 11.1 has only the older name.
        $level = strtoupper((string) ($is['transaction_isolation'] ?? $is['tx_isolation'] ?? 'unknown'));
        if ($level !== 'READ-COMMITTED') {
            return self::result($name, false, 'the isolation is '.$level.' ('.$version.'): inside a transaction the app may decide from older rows. config/database.php sets READ COMMITTED: run php artisan config:cache.');
        }

        return self::result($name, $value !== 'ON', match ($value) {
            null => $version.' has no innodb_snapshot_isolation: a lock reads the newest row ('.$level.').',
            'ON' => 'innodb_snapshot_isolation is ON ('.$version.'): two saves that meet can end in an error. config/database.php switches it off: run php artisan config:cache.',
            default => 'innodb_snapshot_isolation is '.$value.' for this connection ('.$version.', '.$level.'): a lock reads the newest row.',
        });
    }

    /**
     * Production, and any public address whatever APP_ENV says, runs the web sign-up's anti-bot check (Cloudflare
     * Turnstile: its keys saved and its switch on), else a script signs up, and starts free trials, at will (the
     * pre-launch audit). On a private address it is only said.
     *
     * @return array{check: string, ok: bool, line: string}
     */
    private function antiBot(): array
    {
        $name = 'Anti-bot check (Turnstile)';
        if ($this->turnstile->active()) {
            return self::result($name, true, 'on.');
        }
        if (! self::checkedAsProduction()) {
            return self::result($name, true, 'off (production needs it on).');
        }

        return self::result($name, false, $this->turnstile->configured()
            ? 'switched off: switch it on in Admin › Sign-up.'
            : 'not set: save its site key and secret in Admin › API Credentials › Turnstile.');
    }

    /**
     * Production, and any public address whatever APP_ENV says, sends the session cookie over HTTPS only
     * (SESSION_SECURE_COOKIE, on in production unless .env says otherwise), so a sign-in never travels in the clear.
     *
     * @return array{check: string, ok: bool, line: string}
     */
    private function secureCookie(): array
    {
        $name = 'Session cookie (Secure)';
        if ((bool) config('session.secure')) {
            return self::result($name, true, 'sent over HTTPS only.');
        }

        return self::checkedAsProduction()
            ? self::result($name, false, 'off: set SESSION_SECURE_COOKIE=true in .env, then php artisan config:cache.')
            : self::result($name, true, 'off (production needs it on).');
    }

    /**
     * SW-10: debug mode off in production and on any public address, where its error pages would show code, settings
     * and keys to anyone.
     *
     * @return array{check: string, ok: bool, line: string}
     */
    private function debugMode(): array
    {
        $name = 'Debug mode (APP_DEBUG)';
        if (! (bool) config('app.debug')) {
            return self::result($name, true, 'off.');
        }

        return self::checkedAsProduction()
            ? self::result($name, false, 'on: error pages show code and settings. Set APP_DEBUG=false in .env, then php artisan config:cache.')
            : self::result($name, true, 'on (production needs it off).');
    }

    /**
     * SW-10: a development environment (local, dev, testing) never on a public address, and production spelled as
     * Laravel knows it: "Production", "prod" or "production " leave its production behaviour off. A server that is
     * not production on a name of its own (staging) goes; the checks that matter there treat its public address as
     * production all the same (checkedAsProduction).
     *
     * @return array{check: string, ok: bool, line: string}
     */
    private function environment(): array
    {
        $name = 'Environment (APP_ENV)';
        $env = (string) app()->environment();
        $fix = 'set APP_ENV=production in .env, then php artisan config:cache.';
        if ($env !== 'production' && in_array(mb_strtolower(trim($env)), ['production', 'prod', 'live'], true)) {
            return self::result($name, false, '"'.$env.'" is not "production": '.$fix);
        }
        if (! in_array($env, ['local', 'dev', 'development', 'testing'], true)) {
            return self::result($name, true, $env.'.');
        }
        $host = self::appHost();

        return self::privateHost($host)
            ? self::result($name, true, $env.' (on '.($host === '' ? 'no address' : $host).').')
            : self::result($name, false, $env.' on '.$host.': '.$fix);
    }

    /**
     * SW-10: production's checks apply in production and on any public address, whatever APP_ENV is called: a typo or
     * a second name must not turn them off there. Only a machine of one's own (localhost, a .test name) is spared.
     */
    private static function checkedAsProduction(): bool
    {
        return app()->isProduction() || ! self::privateHost(self::appHost());
    }

    /** The host APP_URL names, in lower case; '' when it names none. */
    private static function appHost(): string
    {
        return mb_strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));
    }

    /** Whether [$host] is a machine of one's own rather than a public address. */
    private static function privateHost(string $host): bool
    {
        return $host === '' || in_array($host, ['localhost', '127.0.0.1', '::1', '[::1]'], true)
            || preg_match('/\.(test|local|localhost|internal|example)$/', $host) === 1;
    }

    /**
     * SW-29: browsers' sessions kept in the database table, the only place "Sign out everywhere", a password change and
     * a staff sign-out can end them (WebSessions). With files or Redis those browsers would stay signed in. Checked as in
     * production on any public address too (SW-10).
     *
     * @return array{check: string, ok: bool, line: string}
     */
    private function sessionDriver(): array
    {
        $name = 'Sessions in the database';
        if (WebSessions::available()) {
            return self::result($name, true, 'yes: signing out everywhere ends every browser.');
        }
        $driver = (string) config('session.driver');
        $why = $driver === 'database' ? 'the sessions table is missing: run php artisan migrate.'
            : $driver.': set SESSION_DRIVER=database in .env, then php artisan config:cache; signing out everywhere cannot end browsers otherwise.';

        return self::checkedAsProduction()
            ? self::result($name, false, $why)
            : self::result($name, true, $driver.' (production needs the database).');
    }

    /**
     * Each connection (the default one, and each queue's own) gives a job back to another worker only a minute after its
     * longest job may have run.
     *
     * @return list<array{check: string, ok: bool, line: string}>
     */
    private function retryWindows(): array
    {
        $default = (string) config('queue.default');
        if (config("queue.connections.{$default}.driver") === 'sync') {
            return [self::result('Queue retry window', true, 'jobs run in the request (sync): nothing is given back.')];
        }
        $longest = self::longestJobs();

        return array_map(function (string $connection) use ($default, $longest): array {
            $name = 'Queue retry window ('.($connection === $default ? 'default' : $connection).')';

            return $this->guard($name, fn (): array => $this->retryWindow($name, $connection, $longest[$connection] ?? self::DEFAULT_WORKER_SECONDS, $connection === $default));
        }, [$default, ...self::ownQueues()]);
    }

    /** @return array{check: string, ok: bool, line: string} */
    private function retryWindow(string $name, string $connection, int $longest, bool $isDefault): array
    {
        $after = (int) config("queue.connections.{$connection}.retry_after", 90);
        $need = $longest + self::RETRY_MARGIN_SECONDS;
        if ($after >= $need) {
            return self::result($name, true, 'a job is given back after '.$after.' s; the longest runs '.$longest.' s.');
        }
        $fix = ! $isDefault ? 'raise its retry_after in config/queue.php to '.$need : 'set '.match ((string) config("queue.connections.{$connection}.driver")) {
            'redis' => 'REDIS_QUEUE_RETRY_AFTER',
            'database' => 'DB_QUEUE_RETRY_AFTER',
            default => 'its retry_after in config/queue.php',
        }.'='.$need;

        return self::result($name, false, 'a job is given back after '.$after.' s, but one may run '.$longest.' s, so another worker would take it over: '.$fix.'.');
    }

    /**
     * The longest a job may run on each connection, from JOBS: its $timeout, else the default worker's. The default
     * connection's is at least that worker's own (queued mail runs there too).
     *
     * @return array<string, int>
     */
    public static function longestJobs(): array
    {
        $default = (string) config('queue.default');
        $longest = [$default => self::DEFAULT_WORKER_SECONDS];
        foreach (self::JOBS as $job => $connection) {
            $timeout = (new ReflectionClass($job))->getDefaultProperties()['timeout'] ?? null;
            $key = $connection ?? $default;
            $longest[$key] = max($longest[$key] ?? 0, is_int($timeout) ? $timeout : self::DEFAULT_WORKER_SECONDS);
        }

        return $longest;
    }

    /** @return array{check: string, ok: bool, line: string} */
    private function scheduler(): array
    {
        return $this->beat('Scheduler', Cache::get(Uptime::HEARTBEAT), 'the cron entry runs php artisan schedule:run every minute', Uptime::SCHEDULER_STALE_SECONDS);
    }

    /** @return list<array{check: string, ok: bool, line: string}> */
    private function workers(): array
    {
        $connection = (string) config('queue.default');
        if (config("queue.connections.{$connection}.driver") === 'sync') {
            return [self::result('Queue workers', true, 'jobs run in the request (sync): no worker needed.')];
        }
        $queues = array_values(array_unique([(string) config("queue.connections.{$connection}.queue", 'default'), ...self::ownQueues()]));

        return array_map(fn (string $queue): array => $this->guard('Queue worker ('.$queue.')', fn (): array => $this->beat('Queue worker ('.$queue.')',
            Cache::get(Uptime::WORKER.$queue), 'a worker runs queue:work for it (Supervisor, or the scheduler with QUEUE_VIA_SCHEDULER)',
            self::workerStaleSeconds($queue)), 'the cache'), $queues);
    }

    /**
     * How old [$queue]'s worker's beat may be: 10 minutes, or longer where a job may run longer (a busy worker writes
     * none): its connection's retry_after and a minute. A queue with a connection of its own (OWN_QUEUES) uses that.
     */
    public static function workerStaleSeconds(string $queue): int
    {
        $connection = is_array(config("queue.connections.{$queue}")) ? $queue : (string) config('queue.default');

        return max(Uptime::SCHEDULER_STALE_SECONDS, (int) config("queue.connections.{$connection}.retry_after", 0) + self::WORKER_STALE_MARGIN_SECONDS);
    }

    /** @return array{check: string, ok: bool, line: string} */
    private function beat(string $name, mixed $at, string $fix, int $stale): array
    {
        if (! is_int($at)) {
            return self::result($name, false, 'no heartbeat yet. Check that '.$fix.', then run this again in a minute.');
        }
        $age = now()->getTimestamp() - $at;
        if ($age > $stale) {
            return self::result($name, false, 'last heartbeat '.intdiv($age, 60).' minutes ago. Check that '.$fix.'.');
        }

        return self::result($name, true, 'last heartbeat '.max(0, $age).' seconds ago.');
    }

    /** @return list<array{check: string, ok: bool, line: string}> */
    private function packages(): array
    {
        $file = (string) (config('echoledger.preflight.composer_lock') ?: base_path('composer.lock'));
        $lock = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        $locked = [];
        foreach (is_array($lock) ? [...(array) ($lock['packages'] ?? []), ...(array) ($lock['packages-dev'] ?? [])] : [] as $package) {
            if (is_array($package) && isset($package['name'], $package['version'])) {
                $locked[(string) $package['name']] = (string) $package['version'];
            }
        }
        $out = [];
        foreach ((array) config('echoledger.preflight.locked_packages', []) as $name) {
            $name = (string) $name;
            $out[] = $this->guard($name, function () use ($name, $locked): array {
                $want = $locked[$name] ?? null;
                $have = InstalledVersions::isInstalled($name) ? InstalledVersions::getPrettyVersion($name) : null;

                return self::result($name, $want !== null && $have === $want, match (true) {
                    $want === null => 'not in composer.lock (is composer.lock deployed?).',
                    $have === null => 'not installed, composer.lock has '.$want.': run composer install --no-dev.',
                    $have !== $want => $have.' installed, composer.lock has '.$want.': run composer install --no-dev.',
                    default => $have.', as composer.lock.',
                });
            });
        }

        return $out;
    }

    /**
     * RELAY_PACK_DIR in an environment file as systemd reads it: the last line that sets it wins, one pair of quotes
     * around the value is taken off. Null when no line sets it; '' when one sets it to nothing.
     */
    private static function relayEnvValue(string $text): ?string
    {
        if (preg_match_all('/^[ \t]*RELAY_PACK_DIR[ \t]*=(.*)$/m', $text, $m) < 1) {
            return null;
        }
        $value = trim((string) end($m[1]));
        if (strlen($value) >= 2 && in_array($value[0], ['"', "'"], true) && str_ends_with($value, $value[0])) {
            $value = substr($value, 1, -1);
        }

        return $value;
    }

    /** @return array{check: string, ok: bool, line: string} */
    private static function result(string $check, bool $ok, string $detail): array
    {
        return ['check' => $check, 'ok' => $ok, 'line' => ($ok ? 'OK       ' : 'MISSING  ').$check.': '.$detail];
    }
}
