<?php

declare(strict_types=1);

namespace App\Services\Usage;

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
 * (App\Stt\SonioxFallback, SttTokenController); an older app waits its turn. When AssemblyAI still refuses a stream
 * as busy (its own count can run ahead of this one: another server on the account, or a window that isn't this clock
 * minute), the app asks again with `fallback: "soniox"` and fill() marks the rest of this minute full.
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

    /** How long a start waits for the count's lock before it is held back for a moment instead. */
    public const LOCK_WAIT_SECONDS = 3;

    /** The Retry-After of a start held back because the count was busy (not because a limit was reached). */
    public const LOCK_BUSY_RETRY = 2;

    public const SETTING = 'assemblyai.streaming_starts_per_minute';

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
     * always start; never less than two (one start of captions opens a session for each side) nor more than the limit.
     */
    public static function share(int $limit): int
    {
        return min($limit, max(2, intdiv($limit, 2)));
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

        try {
            return $this->counted($start, $limit, $share, $now);
        } catch (LockTimeoutException) {
            Log::notice('Live sessions held back: the start count was busy', ['provider' => $provider, 'sessions' => $sessions]);

            return self::LOCK_BUSY_RETRY;
        }
    }

    private function counted(AdmittedStart $start, int $limit, int $share, int $now): AdmittedStart|int
    {
        $provider = $start->provider;
        $sessions = $start->sessions;

        return Cache::lock("streaming-starts:{$provider}:lock", 10)->block(self::LOCK_WAIT_SECONDS, function () use ($start, $limit, $share, $sessions, $provider, $now): AdmittedStart|int {
            [$deviceStarts, $userStarts, $accountStarts] = array_map(fn (string $key): int => (int) Cache::get($key, 0), $start->keys());
            $counts = ['provider' => $provider, 'sessions' => $sessions, 'device_starts' => $deviceStarts, 'user_starts' => $userStarts,
                'account_starts' => $accountStarts, 'share' => $share, 'limit' => $limit];
            $ownShare = $deviceStarts + $sessions > $share || $userStarts + $sessions > $share;
            if ($ownShare || $accountStarts + $sessions > $limit) {
                Log::notice($ownShare ? 'Live sessions held back: this device or person has started their share this minute'
                    : 'Live sessions held back: the account has started its limit this minute', $counts);

                return max(1, 60 - $now % 60);
            }
            foreach ($start->keys() as $key) {
                Cache::put($key, (int) Cache::get($key, 0) + $sessions, 120);
            }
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
     * [$provider] refused a stream as busy that this count let through (the app said so with `fallback: "soniox"`): its
     * account is full, so the rest of this minute's starts are held back here, before the provider refuses them too.
     * Only the account's count; a count that stays busy past LOCK_WAIT_SECONDS is left as it is.
     */
    public function fill(string $provider): void
    {
        $key = AdmittedStart::accountKey($provider, intdiv(now()->getTimestamp(), 60));
        $limit = $this->accountLimit();
        try {
            Cache::lock("streaming-starts:{$provider}:lock", 10)->block(self::LOCK_WAIT_SECONDS, function () use ($key, $limit): void {
                Cache::put($key, max($limit, (int) Cache::get($key, 0)), 120);
            });
            Log::notice('Live sessions: the provider refused one as busy, so this minute counts as full', ['provider' => $provider, 'limit' => $limit]);
        } catch (LockTimeoutException) {
            Log::notice('Live sessions: the start count was busy; this minute is not marked full', ['provider' => $provider]);
        }
    }

    /** The grant of an admitted start failed: its sessions never opened, so they no longer count. */
    public function giveBack(AdmittedStart $start): void
    {
        Cache::lock("streaming-starts:{$start->provider}:lock", 10)->block(self::LOCK_WAIT_SECONDS, function () use ($start): void {
            foreach ($start->keys() as $key) {
                Cache::put($key, max(0, (int) Cache::get($key, 0) - $start->sessions), 120);
            }
        });
    }
}
