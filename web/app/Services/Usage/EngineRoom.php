<?php

declare(strict_types=1);

namespace App\Services\Usage;

use App\Models\Device;
use App\Models\SttGrant;
use App\Services\SettingsRepository;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * How many live streams each speech engine has open now, for the whole account, and whether one more has room. Soniox
 * takes only so many at the same time (100 for our account, 70 of them here) and refuses the next one at its socket, after the app was
 * given a good key; so a start that finds no room here goes to the next engine before that.
 *
 * What is open is read from the kept grants (SttGrants): captions, dictation, practices, Live Translate and translated
 * calls all stand there. Between asking for room and its grant a start holds a place in the cache, so two starts in the
 * same second never get the same last one. The last few places (the reserve) are only for calls that are on: their next
 * stream begins while the one before still runs.
 *
 * The count is a forecast, not a promise: an engine may still refuse at the socket. Then the app names it (refused())
 * and is not sent there again for REFUSED_SECONDS. Only counts are logged.
 */
final class EngineRoom
{
    /** Whether starts are counted at all. Off, the default: every start goes on as it did before there was a count. */
    public const SETTING = 'streaming.count_open_streams';

    /**
     * The most streams at the same time when Admin has no number; none for the others. Soniox gives our account 100 since 28
     * December 2026, and a server of our own tests takes up to 30 of them, which this one cannot see (cap()).
     */
    public const DEFAULTS = ['soniox' => 70];

    public const MIN = 2;

    public const MAX = 10000;

    /** How many of an engine's streams are kept for calls that are on: one change to the next grant, both sides. */
    public const RESERVE_SETTING = 'streaming.open_streams_reserve';

    public const DEFAULT_RESERVE = 2;

    /** How long a place waits for its grant: longer than an engine may take to give a key. */
    public const PLACE_SECONDS = 60;

    /**
     * A stream counts no longer than this after the last sign of its app: a computer that was closed in the middle of a
     * call reports nothing, and its grant may run for hours. The sign is any request of the device (a computer sends one
     * every minute, a phone about every 15); for an app that does not report every grant it is the grant itself, as
     * nobody says when its stream ends. Too low a count costs one refusal at the socket, too high a count would keep
     * people without words for hours.
     */
    public const SILENT_APP_SECONDS = SttGrants::MAX_SESSION_SECONDS;

    /** An engine that refused a device is not given to it again for so long. */
    public const REFUSED_SECONDS = 60;

    /** The place of a start that could not be counted: it goes on, as before there was a count. */
    public const NOT_COUNTED = '';

    public function __construct(private readonly SettingsRepository $settings) {}

    public function on(): bool
    {
        return $this->cap('soniox') !== null || (bool) $this->settings->get(self::SETTING, false);
    }

    /** The setting with the most streams [$provider] takes at the same time. */
    public static function setting(string $provider): string
    {
        return "streaming.open_streams.{$provider}";
    }

    public static function lockKey(string $provider): string
    {
        return "engine-room:{$provider}:lock";
    }

    /** The most streams [$provider] takes at the same time, or null when it has no such limit. */
    public function limit(string $provider): ?int
    {
        $limit = self::whole($this->settings->get(self::setting($provider)), self::MIN) ?? self::DEFAULTS[$provider] ?? null;

        return $limit === null ? $this->cap($provider) : min($limit, $this->cap($provider) ?? $limit);
    }

    /**
     * The most streams that a server of our own tests may have at [$provider] (config echoledger.soniox_streams_at_most), or
     * null: the customers' server has none. There nothing goes past the count. A number that makes no sense lets nothing through.
     */
    public function cap(string $provider): ?int
    {
        $most = $provider === 'soniox' ? config('echoledger.soniox_streams_at_most') : null;

        return $most === null || $most === '' ? null : self::whole($most, 0) ?? 0;
    }

    /** How many of an engine's streams only calls that are on may take. */
    public function reserve(): int
    {
        return self::whole($this->settings->get(self::RESERVE_SETTING), 0) ?? self::DEFAULT_RESERVE;
    }

    /** The streams of [$provider] that are open now or about to open. */
    public function open(string $provider): int
    {
        return $this->granted($provider) + array_sum(array_column($this->places($provider), 'streams'));
    }

    /**
     * Holds places for [$streams] new streams of [$provider]: the place to give back once their grant is kept or failed,
     * or null when there is no room. [$goesOn]: they go on for streams of a call that is on, so the reserve is theirs.
     * With the count off, or while it can't be asked, the start goes on uncounted, but never at a server with a cap().
     */
    public function take(string $provider, int $streams, bool $goesOn = false): ?string
    {
        if (! $this->on()) {
            return self::NOT_COUNTED;
        }
        $most = $this->most($provider, $goesOn);

        try {
            return Cache::lock(self::lockKey($provider), 10)->block(StreamingStarts::LOCK_WAIT_SECONDS, function () use ($provider, $streams, $most): ?string {
                $open = $this->open($provider);
                if ($most !== null && $open + $streams > $most) {
                    Log::notice('No room at an engine: as many streams are open as it takes', ['provider' => $provider, 'open' => $open, 'streams' => $streams, 'most' => $most]);

                    return null;
                }
                $place = (string) Str::ulid();
                $this->keep($provider, [...$this->places($provider), $place => ['streams' => $streams, 'until' => now()->getTimestamp() + self::PLACE_SECONDS]]);

                return $place;
            });
        } catch (LockTimeoutException) {
            Log::notice('Open streams not counted: the count was busy', ['provider' => $provider, 'streams' => $streams]);

            return $this->cap($provider) === null ? self::NOT_COUNTED : null;
        }
    }

    /** Whether [$streams] more of [$provider] would have room now. Holds nothing: a forecast for an app that asks what is next. */
    public function hasRoom(string $provider, int $streams, bool $goesOn = false): bool
    {
        $most = $this->most($provider, $goesOn);

        return $most === null || $this->open($provider) + $streams <= $most;
    }

    /** The most streams of [$provider] a start may see open; only one of a call that is on ([$goesOn]) sees the reserve. */
    private function most(string $provider, bool $goesOn): ?int
    {
        $limit = $this->limit($provider);

        return match (true) {
            $limit === null => null,
            $goesOn => $limit,
            default => min($limit, max(self::MIN, $limit - $this->reserve())),
        };
    }

    /** The start of [$place] has its grant, which counts from here on, or it failed. */
    public function giveBack(string $provider, string $place): void
    {
        if ($place === self::NOT_COUNTED) {
            return;
        }
        try {
            Cache::lock(self::lockKey($provider), 10)->block(StreamingStarts::LOCK_WAIT_SECONDS, function () use ($provider, $place): void {
                $this->keep($provider, array_diff_key($this->places($provider), [$place => true]));
            });
        } catch (LockTimeoutException) {
            // It is free once its time is over.
            Log::notice('A place was not given back: the count was busy', ['provider' => $provider]);
        }
    }

    /** [$provider] refused a stream of [$device] at its socket, though it had a key. */
    public function refused(Device $device, string $provider): void
    {
        Cache::put(self::refusedKey($device, $provider), true, self::REFUSED_SECONDS);
    }

    public function refusedLately(Device $device, string $provider): bool
    {
        return Cache::has(self::refusedKey($device, $provider));
    }

    private static function refusedKey(Device $device, string $provider): string
    {
        return "engine-room:refused:{$provider}:{$device->id}";
    }

    /**
     * The streams of [$provider] whose grant says they may still run, of apps that are still there. A grant takes reports
     * for GRACE_SECONDS after its stream has ended; that time is no open stream. A device has one stream of Live Translate
     * at a time, but may hold the key of its next one already: it counts once.
     */
    private function granted(string $provider): int
    {
        $silent = now()->subSeconds(self::SILENT_APP_SECONDS);
        $open = SttGrant::query()->leftJoin('devices', 'devices.id', '=', 'stt_grants.device_id')
            ->whereNull('stt_grants.charged_at')->whereNull('stt_grants.reported_at')
            ->where('stt_grants.open_until', '>', now()->addSeconds(SttGrants::GRACE_SECONDS))
            ->where('stt_grants.provider', $provider)
            ->where(fn ($q) => $q->where('stt_grants.minted_at', '>', $silent)
                ->orWhere(fn ($there) => $there->where('stt_grants.reports_all', true)->where('devices.last_seen_at', '>', $silent)));

        return (int) $open->clone()->where('stt_grants.kind', '!=', SttGrants::KIND_TRANSLATE)->sum('stt_grants.channels')
            + $open->clone()->where('stt_grants.kind', SttGrants::KIND_TRANSLATE)->distinct()->count(DB::raw('coalesce(stt_grants.device_id, stt_grants.id)'));
    }

    /** @return array<string, array{streams: int, until: int}> */
    private function places(string $provider): array
    {
        /** @var array<string, array{streams: int, until: int}> $places */
        $places = (array) Cache::get("engine-room:{$provider}:places", []);

        return array_filter($places, static fn (array $place): bool => $place['until'] > now()->getTimestamp());
    }

    /** @param  array<string, array{streams: int, until: int}>  $places */
    private function keep(string $provider, array $places): void
    {
        Cache::put("engine-room:{$provider}:places", $places, self::PLACE_SECONDS * 2);
    }

    /** [$value] when it is a whole number from [$least] to MAX. */
    public static function whole(mixed $value, int $least): ?int
    {
        if (! is_int($value) && ! (is_string($value) && ctype_digit($value))) {
            return null;
        }

        return (int) $value >= $least && (int) $value <= self::MAX ? (int) $value : null;
    }
}
