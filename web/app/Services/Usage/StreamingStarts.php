<?php

declare(strict_types=1);

namespace App\Services\Usage;

use App\Services\Health\AlarmKind;
use App\Services\Health\ErrorAlerts;
use App\Services\SettingsRepository;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * New live (streaming) sessions per minute. AssemblyAI limits how many NEW streaming sessions an account opens in a
 * minute (5 on a free account, 200 on a paid one, docs: streaming/rate-limits) and refuses the next ones with close code
 * 1008, "Unauthorized Connection: Too many concurrent sessions". Every token this server gives starts one session per
 * channel, so it counts them here per device, per person and for the whole account, and holds a start back (the app
 * waits its turn and asks again) before the provider would refuse it. No device and no person may take more than
 * their share of the account's minute (see share()), checked before the account's count, so one of them (or a client
 * that misbehaves) can never shut everyone else out. A start whose grant then fails is given back.
 *
 * Counted per clock minute in the cache. Only counts are logged: never a session, a token or anything said.
 *
 * Since CA-A9 a start held back here streams from Soniox instead when the app speaks Soniox's stream
 * (App\Stt\SonioxFallback, SttTokenController); an older app waits its turn. A start held back here, or one AssemblyAI
 * refused as busy (refused()), leaves its device a fallback ticket: only a device with one may get a Soniox key, once
 * (App\Services\Usage\FallbackStarts). When AssemblyAI still refuses a stream as busy (its own count can run ahead of
 * this one: another server on the account, or a window that isn't this clock minute), the app asks again with
 * `fallback: "soniox"`; that counts only within HINT_WINDOW_SECONDS of a start this device was admitted to here, once
 * per start, against the device's and the person's own share, and raises the account's count by that start's sessions
 * at most once per REFUSAL_EVERY_SECONDS for each device and each person, never past the limit. So no device can fill
 * the minute and shut everyone else out.
 */
final class StreamingStarts
{
    /**
     * The account's limit when Admin › Settings › AssemblyAI has none: AssemblyAI's Free plan, 5 new sessions a minute
     * (CA-A9; a paid account starts at 200, set there once the account is paid).
     */
    public const ACCOUNT_DEFAULT = 5;

    public const ACCOUNT_MAX = 10000;

    /** The least the setting takes: one start of captions opens a session for each side of the call. */
    public const ACCOUNT_MIN = 2;

    /**
     * The most new sessions a minute one device or one person takes, however many the account has: five starts of captions.
     * A call that loses its connection again and again starts four times in a minute at most (the apps wait 5, 15, 30 and 60
     * seconds), so two such people no longer take a small paid account's whole minute.
     */
    public const SHARE_MAX = 10;

    /** How long a start waits for the count's lock before it is held back for a moment instead. */
    public const LOCK_WAIT_SECONDS = 3;

    /** The Retry-After of a start held back because the count was busy (not because a limit was reached). */
    public const LOCK_BUSY_RETRY = 2;

    public const SETTING = 'assemblyai.streaming_starts_per_minute';

    /**
     * How long after a start admitted here its device may say AssemblyAI refused it as busy (`fallback: "soniox"`): the
     * token's minute to open the stream and the app's two retries.
     */
    public const HINT_WINDOW_SECONDS = 120;

    /** How long a start held back or refused here may still stream from Soniox instead: once, within this. */
    public const FALLBACK_TICKET_SECONDS = 60;

    /** A device's or a person's busy refusals raise the account's count at most once in this many seconds. */
    public const REFUSAL_EVERY_SECONDS = 600;

    public function __construct(private readonly SettingsRepository $settings) {}

    /** The account's new sessions per minute (the admin's setting when it is a whole number from 2 up). */
    public function accountLimit(): int
    {
        return self::limitFrom($this->settings->get(self::SETTING, self::ACCOUNT_DEFAULT));
    }

    /** A stored setting as a limit: a whole number from ACCOUNT_MIN to the ceiling, anything else the default. */
    public static function limitFrom(mixed $value): int
    {
        if (! is_int($value) && ! (is_string($value) && ctype_digit($value))) {
            return self::ACCOUNT_DEFAULT;
        }
        $limit = (int) $value;

        return $limit >= self::ACCOUNT_MIN && $limit <= self::ACCOUNT_MAX ? $limit : self::ACCOUNT_DEFAULT;
    }

    /**
     * One device's and one person's share of the account's new sessions a minute: half of them, so someone else can
     * always start, and at most SHARE_MAX; never less than two (one start of captions opens a session for each side) nor more
     * than the limit.
     */
    public static function share(int $limit): int
    {
        return min($limit, self::SHARE_MAX, max(2, intdiv($limit, 2)));
    }

    /**
     * Admits [$sessions] new sessions of device [$deviceId] (person [$userId]) on [$provider]'s account now: the start,
     * counted (given back with giveBack() if its grant fails), else the seconds until the next minute, when they may
     * start. The device's and the person's share are checked before the account's count. While the count is busy
     * past LOCK_WAIT_SECONDS the start is held back for LOCK_BUSY_RETRY seconds (never a server error).
     */
    public function admit(int $userId, string $deviceId, string $provider, int $sessions): AdmittedStart|int
    {
        $now = now()->getTimestamp();
        $start = new AdmittedStart(intdiv($now, 60), $userId, $deviceId, $provider, $sessions);
        $limit = $this->accountLimit();
        $share = self::share($limit);

        $full = false;
        try {
            $admitted = $this->counted($start, $limit, $share, $now, $full);
            if ($full) {
                ErrorAlerts::company($provider, AlarmKind::NoRoom, "Live sessions held back: {$limit} new ones a minute is the account's limit.");
            }

            return $admitted;
        } catch (LockTimeoutException) {
            Log::notice('Live sessions held back: the start count was busy', ['provider' => $provider, 'sessions' => $sessions]);

            return self::LOCK_BUSY_RETRY;
        }
    }

    /** @param  bool  $full  set when it is the account that has no room, not this device's or person's own share */
    private function counted(AdmittedStart $start, int $limit, int $share, int $now, bool &$full): AdmittedStart|int
    {
        $provider = $start->provider;
        $sessions = $start->sessions;

        return Cache::lock("streaming-starts:{$provider}:lock", 10)->block(self::LOCK_WAIT_SECONDS, function () use ($start, $limit, $share, $sessions, $provider, $now, &$full): AdmittedStart|int {
            [$deviceStarts, $userStarts, $accountStarts] = array_map(fn (string $key): int => (int) Cache::get($key, 0), $start->keys());
            $counts = ['provider' => $provider, 'sessions' => $sessions, 'device_starts' => $deviceStarts, 'user_starts' => $userStarts,
                'account_starts' => $accountStarts, 'share' => $share, 'limit' => $limit];
            $ownShare = $deviceStarts + $sessions > $share || $userStarts + $sessions > $share;
            if ($ownShare || $accountStarts + $sessions > $limit) {
                $full = ! $ownShare;
                Log::notice($ownShare ? 'Live sessions held back: this device or person has started their share this minute'
                    : 'Live sessions held back: the account has started its limit this minute', $counts);
                Cache::put(self::ticketKey($start->deviceId), $sessions, self::FALLBACK_TICKET_SECONDS);

                return max(1, 60 - $now % 60);
            }
            foreach ($start->keys() as $key) {
                Cache::put($key, (int) Cache::get($key, 0) + $sessions, 120);
            }
            Cache::put(self::admittedKey($provider, $start->deviceId), $sessions, self::HINT_WINDOW_SECONDS);
            Log::info('Live sessions started', ['device_starts' => $deviceStarts + $sessions, 'user_starts' => $userStarts + $sessions,
                'account_starts' => $accountStarts + $sessions] + $counts);

            return $start;
        });
    }

    /** Seconds until the next clock minute, when the counts start again (at least 1). */
    public static function secondsLeftInMinute(): int
    {
        return max(1, 60 - now()->getTimestamp() % 60);
    }

    /**
     * [$provider] refused device [$deviceId]'s stream as busy although this count let it through (the app said so with
     * `fallback: "soniox"`): the seconds until the next minute, and the device may stream from Soniox once (its fallback
     * ticket). Counts only within HINT_WINDOW_SECONDS of a start this device was admitted to here, and once per start;
     * otherwise null and the hint is ignored (the request is admitted as any other). The refused start counts against
     * the device's and the person's own share again, and raises the account's count by its sessions (so the next starts
     * don't meet the same refusal) at most once per REFUSAL_EVERY_SECONDS for each device and each person, never past
     * the limit. While the count is busy past LOCK_WAIT_SECONDS: null.
     */
    public function refused(int $userId, string $deviceId, string $provider): ?int
    {
        $now = now()->getTimestamp();
        $limit = $this->accountLimit();
        try {
            return Cache::lock("streaming-starts:{$provider}:lock", 10)->block(self::LOCK_WAIT_SECONDS, function () use ($userId, $deviceId, $provider, $now, $limit): ?int {
                $sessions = Cache::pull(self::admittedKey($provider, $deviceId));
                if (! is_int($sessions) || $sessions < 1) {
                    Log::notice('Live sessions: a busy refusal with no recent start of this device here was ignored', ['provider' => $provider]);

                    return null;
                }
                [$deviceKey, $userKey, $accountKey] = (new AdmittedStart(intdiv($now, 60), $userId, $deviceId, $provider, $sessions))->keys();
                foreach ([$deviceKey, $userKey] as $key) {
                    Cache::put($key, (int) Cache::get($key, 0) + $sessions, 120);
                }
                $marks = ["streaming-starts:refusal:{$provider}:device:{$deviceId}", "streaming-starts:refusal:{$provider}:user:{$userId}"];
                $raised = ! Cache::has($marks[0]) && ! Cache::has($marks[1]);
                $accountStarts = (int) Cache::get($accountKey, 0);
                if ($raised) {
                    $accountStarts = max($accountStarts, min($limit, $accountStarts + $sessions));
                    Cache::put($accountKey, $accountStarts, 120);
                    foreach ($marks as $mark) {
                        Cache::put($mark, true, self::REFUSAL_EVERY_SECONDS);
                    }
                }
                Cache::put(self::ticketKey($deviceId), $sessions, self::FALLBACK_TICKET_SECONDS);
                Log::notice('Live sessions: the provider refused one as busy', ['provider' => $provider, 'sessions' => $sessions,
                    'account_starts' => $accountStarts, 'limit' => $limit, 'account_raised' => $raised]);

                return max(1, 60 - $now % 60);
            });
        } catch (LockTimeoutException) {
            Log::notice('Live sessions: the start count was busy; a busy refusal waits for the next request', ['provider' => $provider]);

            return null;
        }
    }

    /** Cache: the sessions of device [$deviceId]'s last start admitted on [$provider], for HINT_WINDOW_SECONDS. */
    public static function admittedKey(string $provider, string $deviceId): string
    {
        return "streaming-starts:admitted:{$provider}:{$deviceId}";
    }

    /**
     * Cache: device [$deviceId] had a start held back or refused in the last FALLBACK_TICKET_SECONDS, so it may stream
     * from Soniox once (taken by FallbackStarts::admit()).
     */
    public static function ticketKey(string $deviceId): string
    {
        return "streaming-starts:fallback-ticket:{$deviceId}";
    }

    /** The grant of an admitted start failed: its sessions never opened, so they no longer count. */
    public function giveBack(AdmittedStart $start): void
    {
        Cache::lock("streaming-starts:{$start->provider}:lock", 10)->block(self::LOCK_WAIT_SECONDS, function () use ($start): void {
            foreach ($start->keys() as $key) {
                Cache::put($key, max(0, (int) Cache::get($key, 0) - $start->sessions), 120);
            }
            // No stream opened, so AssemblyAI can't have refused one.
            Cache::forget(self::admittedKey($start->provider, $start->deviceId));
        });
    }
}
