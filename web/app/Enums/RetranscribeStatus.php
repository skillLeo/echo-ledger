<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Where an Improve (re-transcribe) of one recording is (since 2.1, RTX-01; docs/API.md "Improve a transcript"). Only one
 * waiting or running job per recording at a time.
 */
enum RetranscribeStatus: string
{
    /** Queued, or waiting for its engine. */
    case Waiting = 'waiting';
    /** The engine is working on it. */
    case Running = 'running';
    /** The better transcript is the recording's transcript now; the one before is kept as a version for 30 days. */
    case Done = 'done';
    /** It did not finish; the transcript the recording had is unchanged. */
    case Failed = 'failed';
    /** Stopped by the person; the transcript the recording had is unchanged. */
    case Cancelled = 'cancelled';

    public function isActive(): bool
    {
        return $this === self::Waiting || $this === self::Running;
    }
}
