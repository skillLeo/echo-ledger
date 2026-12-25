<?php

declare(strict_types=1);

namespace App\Services\Health;

use App\Services\Backup\BackupStatus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * What an outside uptime monitor asks at /healthz (QA-H10): the database answers, the cache keeps a value, the storage
 * folder takes a file, the scheduler ran in the last 10 minutes (its heartbeat), no queued job waits more than 15
 * minutes, and the nightly backup finished in the last 36 hours once backups are on. Each says "ok" or "fail" ("off"
 * or "waiting" never fail). The scheduler's heartbeat can also ping a dead-man's-switch service (HEALTHCHECK_PING_URL),
 * which raises its own alert when the pings stop: the one alert that still comes when this server cannot send any.
 */
final class Uptime
{
    public const HEARTBEAT = 'healthz:scheduler';

    public const PINGED = 'healthz:pinged';

    public const SCHEDULER_STALE_SECONDS = 600;

    public const QUEUE_LATE_SECONDS = 900;

    /** A queue's worker's last beat (workerBeat), by queue name: `healthz:worker:assist-prep`. */
    public const WORKER = 'healthz:worker:';

    /** A worker writes its beat at most this often (it waits for jobs every second or so). */
    public const WORKER_BEAT_SECONDS = 30;

    /** @var array<string, int> when this process's worker last wrote each queue's beat */
    private static array $workerBeats = [];

    /** @var array<string, int> the beats a cache clear holds on to, by cache key (holdBeats) */
    private static array $heldBeats = [];

    /** @return array<string, string> */
    public function checks(): array
    {
        return [
            'database' => $this->check(fn (): bool => DB::select('select 1 as ok') !== []),
            'cache' => $this->check(function (): bool {
                $value = bin2hex(random_bytes(4));
                Cache::put('healthz:probe', $value, 60);

                return Cache::get('healthz:probe') === $value;
            }),
            'storage' => $this->check(function (): bool {
                $file = storage_path('framework/healthz-'.bin2hex(random_bytes(4)));
                $ok = file_put_contents($file, 'ok') === 2;
                @unlink($file);

                return $ok;
            }),
            'scheduler' => $this->check(function (): bool {
                $beat = Cache::get(self::HEARTBEAT);

                return is_int($beat) && now()->getTimestamp() - $beat <= self::SCHEDULER_STALE_SECONDS;
            }),
            'queue' => $this->queue(),
            'backup' => BackupStatus::health(),
        ];
    }

    /** @param  array<string, string>  $checks */
    public static function healthy(array $checks): bool
    {
        return ! in_array('fail', $checks, true);
    }

    /** The scheduler's heartbeat (every minute), and the outside ping at most every 4 minutes when it is set. */
    public function beat(): ?bool
    {
        Cache::put(self::HEARTBEAT, now()->getTimestamp(), now()->addDay());
        $url = trim((string) config('echoledger.alerts.heartbeat_url'));
        if (! str_starts_with($url, 'https://') || ! Cache::add(self::PINGED, true, now()->addMinutes(4))) {
            return null;
        }
        try {
            return Http::timeout(10)->connectTimeout(5)->get($url)->successful();
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * A queue worker waiting for jobs (the Looping event, each turn of `queue:work`, also when the queue is empty) marks
     * each of its queues alive, at most every 30 seconds: the deploy preflight (echoledger:preflight) reads it.
     */
    public static function workerBeat(string $queues): void
    {
        $now = now()->getTimestamp();
        foreach (array_filter(array_map('trim', explode(',', $queues))) as $queue) {
            if ($now - (self::$workerBeats[$queue] ?? 0) >= self::WORKER_BEAT_SECONDS) {
                self::$workerBeats[$queue] = $now;
                Cache::put(self::WORKER.$queue, $now, now()->addDay());
            }
        }
    }

    /**
     * Before `cache:clear` (a deploy's optimize:clear): the scheduler's and each checked worker's last beat, which
     * putBackBeats() writes again after it. A clear says nothing about them, so their ages stay true: a scheduler that
     * stopped still fails at 10 minutes, and one that runs is not "not ready" until its next beat.
     */
    public static function holdBeats(): void
    {
        self::$heldBeats = [];
        foreach (self::beatKeys() as $key) {
            $at = Cache::get($key);
            if (is_int($at)) {
                self::$heldBeats[$key] = $at;
            }
        }
    }

    /** After `cache:clear`: the beats holdBeats() kept, unless a newer one was written meanwhile. */
    public static function putBackBeats(): void
    {
        foreach (self::$heldBeats as $key => $at) {
            Cache::add($key, $at, now()->addDay());
        }
        self::$heldBeats = [];
    }

    /** @return list<string> the scheduler's beat and the beats of the queues the preflight checks */
    private static function beatKeys(): array
    {
        $connection = (string) config('queue.default');
        $queues = array_unique([(string) config("queue.connections.{$connection}.queue", 'default'), ...DeployPreflight::ownQueues()]);

        return [self::HEARTBEAT, ...array_map(fn (string $queue): string => self::WORKER.$queue, array_values($queues))];
    }

    /** Forgets this process's beats (tests). */
    public static function forgetWorkerBeats(): void
    {
        self::$workerBeats = [];
    }

    /** The database queue's oldest job waiting to run: late after 15 minutes. Another queue driver is not checked. */
    private function queue(): string
    {
        $connection = (string) config('queue.default');
        if (config("queue.connections.{$connection}.driver") !== 'database') {
            return 'off';
        }

        return $this->check(function () use ($connection): bool {
            $table = (string) config("queue.connections.{$connection}.table", 'jobs');
            $oldest = DB::connection(config("queue.connections.{$connection}.connection"))->table($table)
                ->whereNull('reserved_at')->min('available_at');

            return $oldest === null || now()->getTimestamp() - (int) $oldest <= self::QUEUE_LATE_SECONDS;
        });
    }

    private function check(callable $probe): string
    {
        try {
            return $probe() ? 'ok' : 'fail';
        } catch (Throwable) {
            return 'fail';
        }
    }
}
