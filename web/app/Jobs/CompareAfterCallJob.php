<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\CaptureSession;
use App\Services\Madad\ComparedAfterCall;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Lays the best transcript of a call beside what stood on the screen (App\Services\Madad\ComparedAfterCall, MA-12). It asks
 * no engine and costs nothing. While a second engine still listens it comes again every minute. It carries the recording's
 * id alone.
 */
final class CompareAfterCallJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    /** Once a minute while a second engine listens, for ten minutes, and some to spare. */
    public int $tries = 15;

    public int $maxExceptions = 2;

    public int $backoff = 60;

    public int $timeout = 120;

    public int $uniqueFor = 900;

    public function __construct(public readonly string $recordingId) {}

    /** After what is being saved now, and after the vocabulary, which is put into a new transcript right behind it. */
    public static function start(string $recordingId): void
    {
        self::dispatch($recordingId)->afterCommit()->delay(10);
    }

    public function uniqueId(): string
    {
        return $this->recordingId;
    }

    public function handle(ComparedAfterCall $compared): void
    {
        $recording = CaptureSession::acrossPeople()->find($this->recordingId);
        if ($recording instanceof CaptureSession && ! $compared->compare($recording)) {
            $this->release(60);
        }
    }
}
