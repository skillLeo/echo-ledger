<?php

declare(strict_types=1);

namespace App\Services\Usage;

use App\Enums\SttProviderKey;
use App\Models\Device;
use App\Stt\LanguageRouter;
use App\Stt\SonioxFallback;
use Illuminate\Support\Facades\Cache;

/**
 * Which speech engine takes a live start (captions, dictation, a practice) when one is full: the one the settings choose,
 * or the next one that has room (EngineRoom), before the first refuses. An engine that refused this device at its socket
 * is not given to it again for EngineRoom::REFUSED_SECONDS.
 *
 * Only while Admin counts the open streams; else every start goes where it always went, and nothing here is asked.
 */
final class LiveEngines
{
    /** The engines a start may change between. A new one is the owner's decision. */
    public const CHANGES = [SttProviderKey::AssemblyAi, SttProviderKey::Soniox];

    /** When an app asks again after no engine had room. */
    public const RETRY_SECONDS = 5;

    /** How long a recording counts as on after its last streams were given. */
    private const CALL_HOURS = 12;

    public function __construct(
        private readonly EngineRoom $room,
        private readonly LanguageRouter $router,
        private readonly SonioxFallback $fallbacks,
    ) {}

    /**
     * The place of [$streams] new streams of [$device], at [$first] (the settings' engine) or at the next one with room.
     * [$allowed]: the engines of the person's plan (null: every one). [$soniox]: the app speaks Soniox's stream.
     * [$recording]: the recording they belong to; one that had streams already may use the reserve. [$refused]: the engine
     * the app says has just refused it as full.
     *
     * @param  list<string>|null  $allowed
     */
    public function seat(Device $device, SttProviderKey $first, int $streams, ?string $language, ?array $allowed, bool $soniox, ?string $recording = null, ?string $refused = null): LiveSeat
    {
        if (! $this->room->on() || ! in_array($first, self::CHANGES, true)) {
            return new LiveSeat($this->room, $device, $first, [], $streams, false);
        }
        $named = SttProviderKey::tryFrom((string) $refused);
        if ($named !== null && in_array($named, self::CHANGES, true)) {
            $this->room->refused($device, $named->value);
        }
        $next = array_filter(self::CHANGES, fn (SttProviderKey $key): bool => $key !== $first && match ($key) {
            SttProviderKey::Soniox => $soniox && $this->fallbacks->available($language) && ($allowed === null || in_array($key->value, $allowed, true)),
            default => $this->router->streamsNow($key, $language) && ($allowed === null || $this->router->planAllowsLive($key, $allowed)),
        });
        $goesOn = $recording !== null && Cache::has(self::callKey($recording));
        $seat = new LiveSeat($this->room, $device, null, [$first, ...array_values($next)], $streams, $goesOn);
        $seat->takeFirst();
        // Its grant counts from here on by itself, or it got none.
        app()->terminating(static fn () => $seat->release());

        return $seat;
    }

    /** The streams of [$recording] were given: from now on it is a call that is on. */
    public function given(?string $recording): void
    {
        if ($recording !== null && $recording !== '' && $this->room->on()) {
            Cache::put(self::callKey($recording), true, now()->addHours(self::CALL_HOURS));
        }
    }

    private static function callKey(string $recording): string
    {
        return "engine-room:call:{$recording}";
    }
}
