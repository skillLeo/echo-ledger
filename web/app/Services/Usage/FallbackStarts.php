<?php

declare(strict_types=1);

namespace App\Services\Usage;

use App\Models\Device;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * New Soniox fallback sessions per minute (CA-A9). A Soniox key is a general key for Soniox's real-time stream, so
 * one goes only to a device that StreamingStarts held back or that AssemblyAI refused as busy in the last minute (its
 * fallback ticket, taken here once), and no device, person or workspace, nor the whole site, starts more than its
 * limit of them a minute (config echoledger.stt_fallback.limits). Counted per clock minute in the cache, sessions as
 * StreamingStarts counts them (one per channel). A start whose grant then fails is given back. Only counts are logged.
 */
final class FallbackStarts
{
    /** @var array{device: int, user: int, workspace: int, site: int} new Soniox sessions a minute when config has none */
    public const DEFAULTS = ['device' => 4, 'user' => 6, 'workspace' => 30, 'site' => 120];

    /**
     * Admits [$sessions] new Soniox sessions of [$device] now: the start, counted (given back with giveBack() if its
     * grant fails), else the seconds to wait. Without a fallback ticket (no start held back or refused here in the last
     * minute) that is [$noTicket]; the ticket is taken either way. Past a limit: the seconds until the next minute.
     * [$needsTicket] is off only where the server itself chose Soniox (SonioxFallback::grant).
     */
    public function admit(Device $device, int $sessions, int $noTicket, bool $needsTicket = true): FallbackStart|int
    {
        $now = now()->getTimestamp();
        $start = new FallbackStart(intdiv($now, 60), (string) $device->id, (int) $device->user_id, (int) $device->workspace_id, $sessions);
        $limits = self::limits();

        try {
            return Cache::lock('fallback-starts:lock', 10)->block(StreamingStarts::LOCK_WAIT_SECONDS, function () use ($start, $limits, $sessions, $now, $noTicket, $needsTicket): FallbackStart|int {
                if ($needsTicket && Cache::pull(StreamingStarts::ticketKey($start->deviceId)) === null) {
                    Log::notice('Fallback stream refused: this device had no start held back or refused as busy in the last minute', ['sessions' => $sessions]);

                    return $noTicket;
                }
                $counts = array_map(fn (string $key): int => (int) Cache::get($key, 0), $start->keys());
                foreach ($counts as $scope => $count) {
                    if ($count + $sessions > $limits[$scope]) {
                        Log::notice("Fallback stream held back: the {$scope} has started its limit this minute", ['sessions' => $sessions] + $counts);

                        return max(1, 60 - $now % 60);
                    }
                }
                foreach ($start->keys() as $key) {
                    Cache::put($key, (int) Cache::get($key, 0) + $sessions, 120);
                }

                return $start;
            });
        } catch (LockTimeoutException) {
            Log::notice('Fallback stream held back: the start count was busy', ['sessions' => $sessions]);

            return StreamingStarts::LOCK_BUSY_RETRY;
        }
    }

    /** The grant of an admitted fallback failed: its sessions never opened, so they no longer count. */
    public function giveBack(FallbackStart $start): void
    {
        Cache::lock('fallback-starts:lock', 10)->block(StreamingStarts::LOCK_WAIT_SECONDS, function () use ($start): void {
            foreach ($start->keys() as $key) {
                Cache::put($key, max(0, (int) Cache::get($key, 0) - $start->sessions), 120);
            }
        });
    }

    /**
     * New Soniox sessions a minute per device, person, workspace and for the whole site: config's whole numbers from 1,
     * else the defaults. Never below StreamingStarts::ACCOUNT_MIN (2): one start of captions opens a session for each
     * side, so a cap of 1 would turn every captions start away.
     *
     * @return array{device: int, user: int, workspace: int, site: int}
     */
    public static function limits(): array
    {
        $limits = self::DEFAULTS;
        foreach ($limits as $scope => $default) {
            $value = config("echoledger.stt_fallback.limits.{$scope}");
            $limits[$scope] = is_numeric($value) && (int) $value >= 1 ? max(StreamingStarts::ACCOUNT_MIN, (int) $value) : $default;
        }

        return $limits;
    }
}
