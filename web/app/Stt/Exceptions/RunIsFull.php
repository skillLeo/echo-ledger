<?php

declare(strict_types=1);

namespace App\Stt\Exceptions;

/**
 * A long recording sent piece by piece: its engine answers, but one more piece could outlast the job (App\Stt\EngineLimits).
 * Not a failure: the next run goes on with the pieces that are left (App\Jobs\TranscribeFinalJob).
 */
final class RunIsFull extends SttException
{
    /** @param  float  $ranSeconds  how long this run was */
    public function __construct(public readonly float $ranSeconds)
    {
        parent::__construct('This run is as long as it may be, the next one goes on with the pieces that are left.');
    }
}
