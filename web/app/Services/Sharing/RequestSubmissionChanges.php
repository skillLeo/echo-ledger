<?php

declare(strict_types=1);

namespace App\Services\Sharing;

use App\Exceptions\ApiError;
use App\Jobs\FileRequestSubmissionJob;
use App\Models\CaptureSession;
use App\Models\ClientFile;
use App\Models\Recording;
use App\Models\RequestSubmission;
use App\Models\RequestUpload;
use App\Models\User;
use App\Services\ClientAi\ClientWorkspace;
use App\Services\RetentionPolicy;
use App\Services\Storage\RecordingFiles;
use App\Services\Storage\StorageMeter;
use App\Services\Workspaces\CurrentWorkspace;
use App\Services\Workspaces\Workspaces;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * What the maker changes on a submission (docs/API.md "Request messages", since 2.0.0-cc): delete it, take a part out to
 * Trash and put it back.
 */
final class RequestSubmissionChanges
{
    public function __construct(private readonly RecordingFiles $files, private readonly RequestSubmissionFiling $filing, private readonly ClientWorkspace $workspace) {}

    /**
     * Takes one part out to Trash: a recording as DELETE /api/sessions/{id} sends it; the message, a screenshot or a
     * document leaves the project's Files and stays with the submission, marked removed, until Trash's time is over
     * (TempFileSweeper erases it then). A part already out stays as it is.
     */
    public function removePart(RequestSubmission $submission, string $part, User $maker): void
    {
        CurrentWorkspace::runAs($submission->workspace_id, function () use ($submission, $part, $maker): void {
            // Under the row's lock, read again: a part being filed is filed first and taken out after, never filed after.
            DB::transaction(function () use ($submission, $part, $maker): void {
                $submission = self::held($submission);
                if ($part === RequestSubmissionView::MESSAGE_PART) {
                    $this->message($submission);
                    if ($submission->message_removed_at === null) {
                        $file = $submission->message_file_id !== null ? ClientFile::query()->withoutGlobalScopes()->find($submission->message_file_id) : null;
                        $submission->forceFill(['message_removed_at' => now(), 'message_file_id' => null])->save();
                        if ($file instanceof ClientFile) {
                            $this->workspace->deleteFile($file);
                        }
                    }

                    return;
                }
                $upload = $this->upload($submission, $part);
                $session = self::sessionOf($upload);
                if ($session !== null) {
                    if (! $session->trashed()) {
                        app(Workspaces::class)->assertCanDeleteSession($maker, $session);
                        $session->delete();
                    }
                } elseif ($upload->removed_at === null) {
                    $file = $upload->client_file_id !== null ? ClientFile::query()->withoutGlobalScopes()->find($upload->client_file_id) : null;
                    $file instanceof ClientFile ? $this->rehold($upload, $file) : $upload->forceFill(['removed_at' => now()])->save();
                }
            });
        });
        app(StorageMeter::class)->refresh($maker->id);
    }

    /**
     * Puts a part taken out back where the submission is: a recording through its own restore, the rest into the
     * submission's project (or left with it). One not taken out stays as it is; after Trash's time `410
     * restore_expired`.
     */
    public function restorePart(RequestSubmission $submission, string $part): void
    {
        $over = now()->subHours(CaptureSession::binHours());
        CurrentWorkspace::runAs($submission->workspace_id, function () use ($submission, $part, $over): void {
            // Marked back under the row's lock (as removePart takes it out), then filed once that is saved.
            $then = DB::transaction(function () use ($submission, $part, $over): ?Closure {
                $submission = self::held($submission);
                if ($part === RequestSubmissionView::MESSAGE_PART) {
                    $this->message($submission);
                    if ($submission->message_removed_at === null) {
                        return null;
                    }
                    if ($submission->message_removed_at->lte($over)) {
                        throw self::expired();
                    }
                    $submission->forceFill(['message_removed_at' => null])->save();

                    return fn () => $this->filing->file($submission, RequestSubmissionView::MESSAGE_PART);
                }
                $upload = $this->upload($submission, $part);
                $session = self::sessionOf($upload);
                if ($session !== null) {
                    if ($session->trashed()) {
                        app(RetentionPolicy::class)->restore($session);
                    }

                    return null;
                }
                // A recording filed and since purged from Trash (its session or recording is gone) cannot come back.
                if ($upload->kind === 'recording' && $upload->path === null) {
                    throw self::expired();
                }
                if ($upload->removed_at === null) {
                    return null;
                }
                if ($upload->removed_at->lte($over) || $upload->path === null) {
                    throw self::expired();
                }
                $upload->forceFill(['removed_at' => null])->save();

                // A recording waits for the queue (it may be long); a file is back at once.
                return $upload->kind === 'recording' ? fn () => FileRequestSubmissionJob::dispatch($submission->id) : fn () => $this->filing->file($submission, $upload->id);
            });
            if ($then !== null) {
                $then();
            }
        });
        app(StorageMeter::class)->refresh($submission->user_id);
    }

    /**
     * Deletes [$submission]: its recordings go to Trash (each restored as any recording), its message, screenshots and
     * documents are erased at once. Parts moved to another project than the submission's stay there and leave it.
     * Allowed or not is decided before anything changes; the row goes first, locked, so a filing run waits for it and
     * files nothing after; the stored files go once that is saved.
     */
    public function delete(RequestSubmission $submission, User $maker): void
    {
        $erase = CurrentWorkspace::runAs($submission->workspace_id, function () use ($submission, $maker): array {
            foreach ($this->toTrash($submission) as $session) {
                app(Workspaces::class)->assertCanDeleteSession($maker, $session);
            }

            return DB::transaction(function () use ($submission): array {
                if (RequestSubmission::acrossPeople()->whereKey($submission->id)->lockForUpdate()->value('id') === null) {
                    return [];
                }
                // Read again under the lock: a part filed a moment ago is here too.
                $sessions = CaptureSession::acrossPeople()->withTrashed()->where('request_submission_id', $submission->id)->get();
                $files = ClientFile::query()->withoutGlobalScopes()->where('request_submission_id', $submission->id)->get();
                $kept = RequestUpload::query()->where('request_submission_id', $submission->id)->whereNotNull('path')->get();
                $submission->delete();

                $erase = [];
                foreach ($sessions as $session) {
                    // None points at a submission that is gone, those in Trash included.
                    $session->forceFill(['request_submission_id' => null])->save();
                    if ($session->client_id === $submission->client_id && ! $session->trashed()) {
                        $session->delete();
                    }
                }
                foreach ($files as $file) {
                    if ($file->client_id === $submission->client_id) {
                        $erase[] = $file->path;
                        $file->delete();
                    } else {
                        $file->forceFill(['request_submission_id' => null])->save();
                    }
                }
                // What the submission kept itself.
                foreach ($kept as $upload) {
                    $erase[] = $upload->path;
                    $upload->forceFill(['path' => null])->save();
                }

                return array_values(array_filter($erase));
            });
        });
        $this->files->erase($erase);
        app(StorageMeter::class)->refresh($maker->id);
    }

    /** A file in a project back with its submission: its original kept again on the upload, the project's copy gone. */
    private function rehold(RequestUpload $upload, ClientFile $file): void
    {
        $held = 'request-held/'.$upload->request_link_id.'/'.$upload->id.'.elr';
        $plain = RecordingFiles::tempPath('request');
        try {
            $this->files->decryptToFile((string) $file->path, $plain, $file->id);
            $this->files->encryptInto($plain, $held, $upload->id);
        } finally {
            @unlink($plain);
        }
        DB::transaction(function () use ($upload, $file, $held): void {
            $upload->forceFill(['path' => $held, 'client_file_id' => null, 'removed_at' => now()])->save();
            $this->workspace->deleteFile($file);
        });
    }

    /** The submission's message, or `404 not_found` when it has none. */
    private function message(RequestSubmission $submission): void
    {
        if ($submission->message_text === null) {
            throw new ApiError(404, 'not_found', 'Part not found.');
        }
    }

    /** [$submission] read again under its lock (RequestSubmissionFiling::held), or `404 not_found` once it is deleted. */
    private static function held(RequestSubmission $submission): RequestSubmission
    {
        return RequestSubmissionFiling::held($submission) ?? throw new ApiError(404, 'not_found', 'Submission not found.');
    }

    /** One of the submission's uploads, read under its lock, or `404 not_found`. */
    private function upload(RequestSubmission $submission, string $part): RequestUpload
    {
        $upload = RequestUpload::query()->where('request_submission_id', $submission->id)->lockForUpdate()->find($part);
        if (! $upload instanceof RequestUpload) {
            throw new ApiError(404, 'not_found', 'Part not found.');
        }

        return $upload;
    }

    /** The recording an upload became, in Trash or not; null while it is not one (yet). */
    private static function sessionOf(RequestUpload $upload): ?CaptureSession
    {
        $sessionId = $upload->recording_id !== null ? Recording::query()->withoutGlobalScopes()->whereKey($upload->recording_id)->value('capture_session_id') : null;

        return is_string($sessionId) ? CaptureSession::acrossPeople()->withTrashed()->find($sessionId) : null;
    }

    private static function expired(): ApiError
    {
        return new ApiError(410, 'restore_expired', 'This part can no longer be restored.');
    }

    /**
     * The recordings a delete sends to Trash: in the submission's place, not there already.
     *
     * @return list<CaptureSession>
     */
    private function toTrash(RequestSubmission $submission): array
    {
        return CaptureSession::acrossPeople()->where('request_submission_id', $submission->id)->get()
            ->filter(fn (CaptureSession $session): bool => $session->client_id === $submission->client_id)->values()->all();
    }
}
