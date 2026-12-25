<?php

declare(strict_types=1);

namespace App\Services\Sharing;

use App\Models\CaptureSession;
use App\Models\ClientFile;
use App\Models\RequestSubmission;
use App\Models\RequestUpload;
use App\Models\User;
use App\Services\Storage\RecordingFiles;
use App\Services\Storage\StorageMeter;
use App\Services\Workspaces\CurrentWorkspace;
use App\Services\Workspaces\Workspaces;
use Illuminate\Support\Facades\DB;

/** What the maker changes on a submission (docs/API.md "Request messages", since 2.0.0-cc): delete it. */
final class RequestSubmissionChanges
{
    public function __construct(private readonly RecordingFiles $files) {}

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
