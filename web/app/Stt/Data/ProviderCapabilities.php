<?php

declare(strict_types=1);

namespace App\Stt\Data;

use App\Enums\CompletionMode;
use App\Models\Recording;

final readonly class ProviderCapabilities
{
    /**
     * @param  'cloud'|'on_device'  $liveMode
     * @param  list<string>  $acceptedMimes  empty = any audio format
     */
    public function __construct(
        public CompletionMode $mode,
        public string $liveMode,
        public bool $nativeMultichannel,
        public bool $needsChannelArtifacts,
        public array $acceptedMimes,
        public int $maxKeyterms,
        public int $maxKeytermChars,
        public int $maxKeytermWords,
        public int $maxRealtimeKeyterms,
        public int $maxRealtimeKeytermChars,
        /** The engine uses the per-channel files when a device uploaded them (and copes without them). */
        public bool $usesChannelArtifacts = false,
    ) {}

    /**
     * Whether a final transcript is sent the two channel files (both uploaded and ready, and this engine needs or uses
     * them): TranscribeFinalJob sends them, and PlanLimits::estimatedMinutes counts a channel for each.
     */
    public function sendsChannelFiles(?Recording $channel1, ?Recording $channel2): bool
    {
        return ($this->needsChannelArtifacts || $this->usesChannelArtifacts) && $channel1?->isReady() === true && $channel2?->isReady() === true;
    }
}
