<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\CaptureSession;
use App\Services\Madad\ComparedAfterCall;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\TimeoutExceededException;
use Throwable;

/**
 * Lays the best transcript of a call beside what stood on the screen (App\Services\Madad\ComparedAfterCall, MA-12). It asks
 * no engine and costs nothing. The lines of a call come before its best transcript: until that is here, and while a second
 * engine still listens, it comes again. It carries the recording's id alone.
 */
final class CompareAfterCallJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    /** More than MOST_VISITS: a job that only waited too long ends quietly and is no fault. */
    public int $tries = 200;

    public int $maxExceptions = 2;

    public int $backoff = 60;

    public int $timeout = 120;

    /** One that takes this long would again: it is not tried anew, in the line where everybody's transcripts wait. */
    public bool $failOnTimeout = true;

    public int $uniqueFor = 900;

    /** Every minute for a quarter of an hour, then every ten minutes: a day. After that it starts when somebody looks. */
    public const MOST_VISITS = 160;

    private const QUICK_VISITS = 15;

    public function __construct(public readonly string $recordingId)
    {
        $this->afterCommit();
    }

    public function uniqueId(): string
    {
        return $this->recordingId;
    }

    public function handle(ComparedAfterCall $compared): void
    {
        $recording = CaptureSession::acrossPeople()->find($this->recordingId);
        if ($recording instanceof CaptureSession && ! $compared->compare($recording) && $this->attempts() < self::MOST_VISITS) {
            $this->release($this->attempts() < self::QUICK_VISITS ? 60 : 600);
        }
    }

    /** Ended for its length: the same two would take as long again, so no look starts them anew. Any other fault may pass. */
    public function failed(?Throwable $why): void
    {
        $recording = $why instanceof TimeoutExceededException ? CaptureSession::acrossPeople()->find($this->recordingId) : null;
        if ($recording instanceof CaptureSession) {
            app(ComparedAfterCall::class)->tookTooLong($recording, $this->timeout);
        }
    }
}
