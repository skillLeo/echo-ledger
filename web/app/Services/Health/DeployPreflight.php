<?php

declare(strict_types=1);

namespace App\Services\Health;

use App\Services\Assist\PrepVoice;
use App\Services\Assist\PromptPack;
use App\Services\CredentialVault;
use App\Services\Documents\PdfTool;
use App\Services\Usage\StreamingStarts;
use App\Stt\Audio\AudioPrep;
use Composer\InstalledVersions;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * What a deploy checks before it turns flags on (`php artisan echoledger:preflight`, docs/ADMIN_GUIDE.md "Before turning
 * on flags"): one line per check, OK or what is missing and how to fix it. A line names whether a key is set, never the
 * key, a password or where a secret is kept.
 */
final class DeployPreflight
{
    /** The prompt pack major version the relay takes since API_ASSIST 1.9.0-u. */
    public const PACK_MAJOR = 2;

    /** The queues whose workers must be alive: the default connection's, and those with a connection of their own. */
    public const OWN_QUEUES = ['assist-reports', 'assist-prep', 'ai-exports'];

    public function __construct(
        private readonly PdfTool $pdf,
        private readonly AudioPrep $audio,
        private readonly CredentialVault $vault,
        private readonly StreamingStarts $starts,
    ) {}

    /**
     * Every check, in the order a deploy reads them.
     *
     * @return list<array{check: string, ok: bool, line: string}>
     */
    public function checks(): array
    {
        return [
            $this->qpdf(),
            $this->relayPack(),
            $this->voice(),
            $this->soniox(),
            $this->assemblyAiStarts(),
            $this->migrations(),
            $this->scheduler(),
            ...$this->workers(),
            ...$this->packages(),
        ];
    }

    /** @param  list<array{check: string, ok: bool, line: string}>  $checks */
    public static function passed(array $checks): bool
    {
        return ! in_array(false, array_column($checks, 'ok'), true);
    }

    /** @return array{check: string, ok: bool, line: string} */
    private function qpdf(): array
    {
        $version = $this->pdf->version();
        $default = (string) config('assist_prep.qpdf', 'qpdf') === 'qpdf';

        return self::result('PDF reader (qpdf)', $version !== null, $version ?? ($default
            ? 'not found. Install qpdf, or set ASSIST_QPDF_BINARY to where it is.'
            : 'ASSIST_QPDF_BINARY is set, but qpdf does not run there.'));
    }

    /** @return array{check: string, ok: bool, line: string} */
    private function relayPack(): array
    {
        $name = 'Relay prompt pack (RELAY_PACK_DIR)';
        $dir = $this->relayPackDir();
        if ($dir === null) {
            return self::result($name, false, 'not set, here or in the relay\'s environment file. Set it to a 2.x pack folder.');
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
        try {
            /** @var Migrator $migrator */
            $migrator = app('migrator');
            if (! $migrator->repositoryExists()) {
                return self::result($name, false, 'the migrations table is missing: run php artisan migrate --force.');
            }
            $files = array_keys($migrator->getMigrationFiles([database_path('migrations'), ...$migrator->paths()]));
            $pending = array_values(array_diff($files, $migrator->getRepository()->getRan()));
        } catch (Throwable) {
            return self::result($name, false, 'the database did not answer.');
        }

        return self::result($name, $pending === [], $pending === [] ? 'none pending.'
            : count($pending).' pending (the first: '.$pending[0].'): run php artisan migrate --force.');
    }

    /** @return array{check: string, ok: bool, line: string} */
    private function scheduler(): array
    {
        return $this->beat('Scheduler', Cache::get(Uptime::HEARTBEAT), 'the cron entry runs php artisan schedule:run every minute');
    }

    /** @return list<array{check: string, ok: bool, line: string}> */
    private function workers(): array
    {
        $connection = (string) config('queue.default');
        if (config("queue.connections.{$connection}.driver") === 'sync') {
            return [self::result('Queue workers', true, 'jobs run in the request (sync): no worker needed.')];
        }
        $queues = array_values(array_unique([(string) config("queue.connections.{$connection}.queue", 'default'), ...self::OWN_QUEUES]));

        return array_map(fn (string $queue): array => $this->beat('Queue worker ('.$queue.')', Cache::get(Uptime::WORKER.$queue),
            'a worker runs queue:work for it (Supervisor, or the scheduler with QUEUE_VIA_SCHEDULER)'), $queues);
    }

    /** @return array{check: string, ok: bool, line: string} */
    private function beat(string $name, mixed $at, string $fix): array
    {
        if (! is_int($at)) {
            return self::result($name, false, 'no heartbeat yet. Check that '.$fix.', then run this again in a minute.');
        }
        $age = now()->getTimestamp() - $at;
        if ($age > Uptime::SCHEDULER_STALE_SECONDS) {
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
            $want = $locked[$name] ?? null;
            $have = InstalledVersions::isInstalled($name) ? InstalledVersions::getPrettyVersion($name) : null;
            $out[] = self::result($name, $want !== null && $have === $want, match (true) {
                $want === null => 'not in composer.lock (is composer.lock deployed?).',
                $have === null => 'not installed, composer.lock has '.$want.': run composer install --no-dev.',
                $have !== $want => $have.' installed, composer.lock has '.$want.': run composer install --no-dev.',
                default => $have.', as composer.lock.',
            });
        }

        return $out;
    }

    /** RELAY_PACK_DIR from this environment, else from the relay's environment file (it holds no secret). */
    private function relayPackDir(): ?string
    {
        $dir = trim((string) config('echoledger.preflight.relay_pack_dir'));
        if ($dir === '') {
            $file = (string) config('echoledger.preflight.relay_env_file');
            $text = $file !== '' && is_file($file) && is_readable($file) ? (string) file_get_contents($file) : '';
            if (preg_match('/^\s*(?:export\s+)?RELAY_PACK_DIR\s*=\s*(.*)$/m', $text, $m) === 1) {
                $dir = trim(trim($m[1]), '"\'');
            }
        }

        return $dir !== '' ? $dir : null;
    }

    /** @return array{check: string, ok: bool, line: string} */
    private static function result(string $check, bool $ok, string $detail): array
    {
        return ['check' => $check, 'ok' => $ok, 'line' => ($ok ? 'OK       ' : 'MISSING  ').$check.': '.$detail];
    }
}
