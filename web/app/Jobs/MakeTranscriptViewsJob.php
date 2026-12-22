<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\TranscriptKind;
use App\Models\CaptureSession;
use App\Models\Transcript;
use App\Services\Usage\PaidCall;
use App\Services\Views\TranscriptViews;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * "Show as" (since v1.2): makes the Roman Urdu and English views of one transcript. Runs once; a failure is stored.
 * Since launch (2.3) on a queue and connection of its own, as For AI exports: it may run 30 minutes, and the default
 * connection gives a job back after 960 s (a transcription's quick retry), so there a second worker would take it over.
 */
final class MakeTranscriptViewsJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /** Its worker's own limit (--timeout=1800), a minute below its connection's retry_after (1860). */
    public int $timeout = 1800;

    /** The queue (and its connection) of its own: config/queue.php `transcript-views`. */
    public const QUEUE = 'transcript-views';

    /**
     * [$run]: since launch (2.3) the run request() stored; the job makes nothing once another run took its place (an
     * edit or a new request came after it). Null for a job queued before, which runs as it did.
     */
    public function __construct(public readonly string $transcriptId, public readonly ?string $run = null)
    {
        $this->onConnection(self::QUEUE)->onQueue(self::QUEUE);
    }

    public function handle(TranscriptViews $views): void
    {
        $transcript = Transcript::query()->find($this->transcriptId);
        if ($transcript === null) {
            return;
        }
        // A try that may have cost without an answer is billed to the recording's owner (PaidCall).
        PaidCall::forSession(CaptureSession::withTrashed()->withoutGlobalScopes()->find($transcript->capture_session_id), fn () => $views->make($transcript, $this->run));
        // Accuracy Lab (since v1.5): a comparison run's Roman Urdu view is scored against the Roman Urdu reference.
        if ($transcript->kind === TranscriptKind::Trial
            && CaptureSession::query()->withoutGlobalScopes()->whereKey($transcript->capture_session_id)->whereNotNull('reference_roman')->exists()) {
            ScoreAccuracyJob::dispatch($transcript->capture_session_id);
        }
    }
}
