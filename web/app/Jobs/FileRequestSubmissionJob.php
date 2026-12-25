<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\RequestSubmission;
use App\Services\Sharing\RequestSubmissionFiling;
use Carbon\Carbon;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Files a sent request message's parts (RequestSubmissionFiling, since 2.0.0-cc), once per submission at a time. */
final class FileRequestSubmissionJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** Up to 1000 parts to decrypt and file; a run cut short picks up where it stopped (filed parts are skipped). */
    public int $timeout = 600;

    /** A worker that died mid-run frees the submission for the next try after this long. */
    public int $uniqueFor = 3600;

    /** @var list<int> */
    public array $backoff = [60, 600];

    /** When it was queued (unix seconds): a run again leaves alone what changed after (RequestSubmissionFiling::file). */
    public readonly int $queuedAt;

    /** [$only]: that part alone (one put back), so a part its maker moved back to the submission stays there. */
    public function __construct(public readonly string $submissionId, public readonly ?string $only = null)
    {
        $this->queuedAt = now()->getTimestamp();
    }

    public function uniqueId(): string
    {
        return $this->submissionId.($this->only !== null ? ':'.$this->only : '');
    }

    public function handle(RequestSubmissionFiling $filing): void
    {
        $submission = RequestSubmission::acrossPeople()->find($this->submissionId);
        if ($submission instanceof RequestSubmission) {
            // The queue's retry; or, long after, a failed job started again by hand, whose tries count from one.
            $queued = Carbon::createFromTimestamp($this->queuedAt);
            $again = $this->attempts() > 1 || $queued->lt(now()->subMinutes(RequestSubmissionFiling::FILING_MINUTES));
            $filing->file($submission, $this->only, since: $again ? $queued : null);
        }
    }
}
