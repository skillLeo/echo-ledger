<?php

declare(strict_types=1);

namespace App\Services\Usage;

use App\Enums\SttProviderKey;
use App\Models\Device;

/** The place one live start holds at an engine until its grant is kept (LiveEngines). */
final class LiveSeat
{
    private string $place = EngineRoom::NOT_COUNTED;

    /**
     * [$provider]: the engine that has the place; null when none has room. [$engines]: every engine that can hear this
     * start, in order; none while starts are not counted. [$goesOn]: its call had streams already, so the reserve is
     * open to it; [$ofCall]: it belongs to a call, which will have had some should it ask again.
     *
     * @param  list<SttProviderKey>  $engines
     */
    public function __construct(
        private readonly EngineRoom $room,
        private readonly Device $device,
        public private(set) ?SttProviderKey $provider,
        private readonly array $engines,
        private readonly int $streams,
        private readonly bool $goesOn,
        private readonly bool $ofCall = false,
    ) {}

    /** The first engine with room, in the settings' order. */
    public function takeFirst(): void
    {
        foreach ($this->engines as $engine) {
            if ($this->moveTo($engine)) {
                return;
            }
        }
    }

    /**
     * The start goes to [$engine] instead (the one it had can't take it this minute, or gave no key): false when that one
     * has no room either. Always true while starts are not counted, but at a server with a cap (EngineRoom::cap).
     */
    public function moveTo(SttProviderKey $engine): bool
    {
        if ($this->engines !== [] && (! in_array($engine, $this->engines, true) || $this->room->refusedLately($this->device, $engine->value))) {
            return false;
        }
        if ($this->engines !== [] || $this->room->cap($engine->value) !== null) {
            $place = $this->room->take($engine->value, $this->streams, $this->goesOn);
            if ($place === null) {
                return false;
            }
            $this->release();
            $this->place = $place;
        }
        $this->provider = $engine;

        return true;
    }

    /** Whether another engine has room for this start should its own refuse it; null while starts are not counted. */
    public function other(): ?bool
    {
        if ($this->engines === []) {
            return null;
        }

        return array_any($this->engines, fn (SttProviderKey $engine): bool => $engine !== $this->provider
            && ! $this->room->refusedLately($this->device, $engine->value) && $this->room->hasRoom($engine->value, $this->streams, $this->goesOn || $this->ofCall));
    }

    /** Gives the place back: its grant is kept and counts by itself, or there is none. Again and again without harm. */
    public function release(): void
    {
        if ($this->place !== EngineRoom::NOT_COUNTED && $this->provider !== null) {
            $this->room->giveBack($this->provider->value, $this->place);
        }
        $this->place = EngineRoom::NOT_COUNTED;
    }
}
