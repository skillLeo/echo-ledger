<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\RequestUpload;
use App\Services\Sharing\RequestLinks;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Finishes a message page's large file in the queue (since 2.0.0-cc): assembled, checked whole and kept encrypted, as
 * `complete` does for a small one (RequestLinks::hold), once per upload at a time. The page asks `complete` again until
 * the file is ready or refused.
 */
final class HoldRequestUploadJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /**
     * Up to the link's largest file to put together, check and encrypt: the default worker's own limit (routes/console.php),
     * under the default queue's retry window (DB_QUEUE_RETRY_AFTER=960), so a run is never taken over while it still runs.
     */
    public int $timeout = 900;

    /** A worker that died mid-run frees the upload for the next try after this long. */
    public int $uniqueFor = 3600;

    /** @var list<int> */
    public array $backoff = [60, 600];

    public function __construct(public readonly string $uploadId) {}

    public function uniqueId(): string
    {
        return $this->uploadId;
    }

    public function handle(RequestLinks $links): void
    {
        $upload = RequestUpload::query()->find($this->uploadId);
        if ($upload instanceof RequestUpload) {
            $links->holdQueued($upload);
        }
    }

    /** Tried three times: the file is not taken, and the page is told to send it again. */
    public function failed(Throwable $e): void
    {
        $upload = RequestUpload::query()->find($this->uploadId);
        if ($upload instanceof RequestUpload) {
            app(RequestLinks::class)->notFinished($upload);
        }
    }
}
