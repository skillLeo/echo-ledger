<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\UploadStatus;
use App\Models\CaptureSession;
use App\Models\Recording;
use App\Models\RequestLink;
use App\Models\RequestSend;
use App\Models\RequestSubmission;
use App\Models\RequestUpload;
use App\Services\Madad\PageFiles;
use App\Services\Madad\Voice\PageVoices;
use App\Services\Sharing\RequestLinks;
use App\Services\Storage\RecordingFiles;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Throwable;

/**
 * Removes plaintext audio that a crashed request or worker left behind: decrypted and assembly copies in the temp
 * directory, half-written chunk files, and the upload parts of recordings that are gone or failed. Since v1.5 it also
 * ends uploads through request links that nobody finished, with what they left behind, and erases files that somebody picked on a
 * page after a call and never sent, and what somebody said there before it is an hour old.
 * Runs as the last step of `stt:reconcile` and on its own every 10 minutes (`files:sweep-temp`, SW-14); one sweep at a
 * time (a lock), so the two never remove the same files at once.
 */
final class TempFileSweeper
{
    /** Upload parts of a deleted or failed recording are kept this long before they are removed. */
    public const ORPHANED_PARTS_HOURS = 24;

    /** How many abandoned request-link uploads one run ends; the next run takes the rest. */
    private const REQUEST_UPLOADS_PER_RUN = 200;

    /** @return int files and part directories removed, and request-link uploads ended */
    public function sweep(int $olderThanMinutes = 60): int
    {
        $cutoffAt = now()->subMinutes(max(1, $olderThanMinutes));
        $cutoff = $cutoffAt->getTimestamp();

        $removed = Cache::lock('temp-files:sweep', 15 * 60)->get(fn (): int => $this->step(fn (): int => $this->sweepTempDirectory($cutoff))
            + $this->step(fn (): int => $this->sweepParts($cutoff, now()->subHours(self::ORPHANED_PARTS_HOURS)->getTimestamp()))
            + $this->step(fn (): int => $this->sweepRequestUploads($cutoffAt))
            + $this->step(fn (): int => app(PageFiles::class)->sweep())
            + $this->step(fn (): int => app(PageVoices::class)->sweep())
            + $this->step(fn (): int => $this->sweepLivewireUploads($cutoff))
            + $this->step(fn (): int => app(RecordingFiles::class)->retryErasures()));

        return is_int($removed) ? $removed : 0;
    }

    /**
     * A step that fails (a bucket that does not answer) must not cost the others their run; the next run tries it again.
     *
     * @param  callable(): int  $step
     */
    private function step(callable $step): int
    {
        try {
            return $step();
        } catch (Throwable $e) {
            report($e);

            return 0;
        }
    }

    /**
     * Request links (v1.5): an upload is ended once it has received nothing for RequestLinks::ABANDONED_HOURS, or an
     * hour after its link was revoked or expired (nobody can resume it then). Then the document parts of uploads that
     * no longer run are removed (a refused or finished upload removes its own; this catches a request that died).
     */
    private function sweepRequestUploads(Carbon $cutoff): int
    {
        $ended = RequestLink::acrossPeople()
            ->where(fn ($q) => $q->whereNotNull('revoked_at')->orWhere('expires_at', '<=', now()))->select('id');
        $expired = RequestSend::query()->where('expires_at', '<=', now())->select('id');
        // Still coming: being sent, or a message page's large file being finished in the queue (a lost job leaves it).
        $abandoned = RequestUpload::query()->whereIn('status', RequestLinks::COMING)
            ->where(fn ($q) => $q->where('updated_at', '<', now()->subHours(RequestLinks::ABANDONED_HOURS))
                ->orWhere(fn ($q) => $q->where('updated_at', '<', $cutoff)->whereIn('request_link_id', $ended))
                // A message page's file still coming once its send token has ended: it can no longer be sent.
                ->orWhereIn('request_send_id', $expired))
            ->orderBy('updated_at')->limit(self::REQUEST_UPLOADS_PER_RUN)->get();

        $removed = 0;
        foreach ($abandoned as $upload) {
            try {
                app(RequestLinks::class)->abandon($upload);
                $removed++;
            } catch (Throwable $e) {
                report($e); // the next run tries again
            }
        }
        // Since 2.0.0-cc: a message page's finished files whose send was never sent, once its token has ended.
        $unsent = RequestUpload::query()->where('status', 'ready')->whereNotNull('path')->whereNull('request_submission_id')
            ->whereIn('request_send_id', $expired)
            ->orderBy('updated_at')->limit(self::REQUEST_UPLOADS_PER_RUN)->get();
        foreach ($unsent as $upload) {
            try {
                app(RequestLinks::class)->forgetUnsent($upload);
                $removed++;
            } catch (Throwable $e) {
                report($e);
            }
        }
        // Since 2.0.0-cc: a submission's parts taken out to Trash, once Trash's time is over; a message keeps no words.
        $over = now()->subHours(CaptureSession::binHours());
        $binned = RequestUpload::query()->whereNotNull('path')->whereNotNull('removed_at')->where('removed_at', '<=', $over)
            ->orderBy('removed_at')->limit(self::REQUEST_UPLOADS_PER_RUN)->get();
        foreach ($binned as $upload) {
            app(RecordingFiles::class)->erase($upload->path);
            $upload->forceFill(['path' => null])->save();
            $removed++;
        }
        RequestSubmission::acrossPeople()->whereNotNull('message_removed_at')->where('message_removed_at', '<=', $over)->whereNotNull('message_text')
            ->update(['message_html' => null, 'message_text' => null]);
        // A send whose token ended a day ago, once nothing of it is left to clear and it made no submission: it goes, with
        // the rows of its files that were refused or cleared.
        $spent = RequestSend::query()->where('expires_at', '<=', now()->subDay())
            ->whereNotIn('id', RequestSubmission::acrossPeople()->whereNotNull('request_send_id')->select('request_send_id'))
            ->whereNotIn('id', RequestUpload::query()->whereNotNull('request_send_id')
                ->where(fn ($q) => $q->where('status', 'uploading')->orWhereNotNull('path')->orWhereNotNull('request_submission_id'))->select('request_send_id'))
            ->orderBy('expires_at')->limit(self::REQUEST_UPLOADS_PER_RUN)->pluck('id');
        if ($spent->isNotEmpty()) {
            RequestUpload::query()->whereIn('request_send_id', $spent)->delete();
            $removed += RequestSend::query()->whereIn('id', $spent)->delete();
        }

        $files = app(RecordingFiles::class);
        $disk = $files->disk();
        if ($disk->directoryExists('request-parts')) {
            foreach ($disk->directories('request-parts') as $relative) {
                $upload = RequestUpload::query()->find(basename($relative), ['id', 'status']);
                if (($upload === null || ! in_array($upload->status, RequestLinks::COMING, true)) && $files->newestChange($relative) < $cutoff->getTimestamp() && $files->eraseFolder($relative)) {
                    $removed++;
                }
            }
        }
        // A held file no upload row points to any more (its link went some other way): the row is written just after
        // the file, so only files older than the cut-off go. Matched on the stored path alone: a part moved back to its
        // submission is held under a key of its own (RequestSubmissionChanges), not under its upload's id.
        if ($disk->directoryExists('request-held')) {
            foreach ($disk->directories('request-held') as $folder) {
                foreach ($disk->files($folder) as $relative) {
                    $kept = RequestUpload::query()->where('request_link_id', basename($folder))->where('path', $relative)->exists();
                    if (! $kept && $disk->lastModified($relative) < $cutoff->getTimestamp()) {
                        $files->erase($relative);
                        $removed++;
                    }
                }
                if ($disk->files($folder) === [] && $files->newestChange($folder) < $cutoff->getTimestamp()) {
                    $files->eraseFolder($folder);
                }
            }
        }

        return $removed;
    }

    private function sweepTempDirectory(int $cutoff): int
    {
        $dir = (string) config('echoledger.tmp_dir');
        if ($dir === '' || ! is_dir($dir)) {
            return 0;
        }

        $removed = 0;
        foreach (scandir($dir) ?: [] as $name) {
            $path = $dir.DIRECTORY_SEPARATOR.$name;
            // Dotfiles (.gitignore) belong to the deployment, not to a request.
            if (str_starts_with($name, '.') || ! is_file($path)) {
                continue;
            }
            $removed += $this->removeIfOlder($path, $cutoff);
        }

        return $removed;
    }

    /**
     * The browser uploads Livewire keeps while a page uses them (since v1.7: payment receipts among them): gone after
     * the hour, not Livewire's own 24. A bucket has its own lifecycle rule (livewire:configure-s3-upload-cleanup).
     */
    private function sweepLivewireUploads(int $cutoff): int
    {
        if (FileUploadConfiguration::isUsingS3()) {
            return 0;
        }
        $disk = FileUploadConfiguration::storage();
        $removed = 0;
        foreach ($disk->files(FileUploadConfiguration::directory()) as $path) {
            if ($disk->lastModified($path) < $cutoff) {
                $disk->delete($path);
                $removed++;
            }
        }

        return $removed;
    }

    private function sweepParts(int $tmpCutoff, int $partsCutoff): int
    {
        $files = app(RecordingFiles::class);
        $disk = $files->disk();
        if (! $disk->directoryExists('parts')) {
            return 0;
        }

        $removed = 0;
        foreach ($disk->directories('parts') as $relative) {
            $id = basename($relative);
            $recording = Recording::query()->find($id, ['id', 'upload_status']);
            // A ready recording's parts are left only by a delete that failed at the end of its assembly.
            $orphaned = $recording === null || in_array($recording->upload_status, [UploadStatus::Failed, UploadStatus::Ready], true);

            if ($orphaned && $files->newestChange($relative) < $partsCutoff) {
                $removed += $files->eraseFolder($relative) ? 1 : 0;

                continue;
            }
            // A chunk upload that died before its rename leaves "<index>.part.<random>.tmp" behind.
            foreach ($files->leftoverWorkFiles($relative) as $tmp) {
                $removed += $this->removeIfOlder($tmp, $tmpCutoff);
            }
        }

        return $removed;
    }

    private function removeIfOlder(string $path, int $cutoff): int
    {
        $modified = @filemtime($path);
        if ($modified === false || $modified >= $cutoff) {
            return 0;
        }
        try {
            return unlink($path) ? 1 : 0;
        } catch (Throwable $e) {
            report($e); // locked or already gone: the next run tries again

            return 0;
        }
    }
}
