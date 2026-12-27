<?php

declare(strict_types=1);

namespace App\Services\Sharing;

use App\Exceptions\ApiError;
use App\Exceptions\RecordingUndecryptable;
use App\Jobs\FileRequestSubmissionJob;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientFile;
use App\Models\Recording;
use App\Models\RequestSubmission;
use App\Models\RequestUpload;
use App\Models\User;
use App\Services\ActivityFeed;
use App\Services\ClientAi\ClientWorkspace;
use App\Services\Deletions\DeletedKinds;
use App\Services\Madad\Reading\ReadPapers;
use App\Services\RetentionPolicy;
use App\Services\Storage\RecordingFiles;
use App\Services\Storage\StorageMeter;
use App\Services\Workspaces\CurrentWorkspace;
use App\Services\Workspaces\Workspaces;
use Closure;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * What the maker changes on a submission (docs/API.md "Request messages", since 2.0.0-cc): move it or some of its parts,
 * delete it, take a part out to Trash and put it back.
 */
final class RequestSubmissionChanges
{
    public function __construct(private readonly RecordingFiles $files, private readonly RequestSubmissionFiling $filing) {}

    /**
     * Takes one part out to Trash: a recording as DELETE /api/sessions/{id} sends it; the message, a screenshot or a
     * document leaves the project's Files and stays with the submission, marked removed, until Trash's time is over
     * (TempFileSweeper erases it then). A part already out stays as it is; one whose stored original is gone has nothing
     * to put back.
     */
    public function removePart(RequestSubmission $submission, string $part, User $maker): void
    {
        CurrentWorkspace::runAs($submission->workspace_id, function () use ($submission, $part, $maker): void {
            // Under the row's lock, read again: a part being filed is filed first and taken out after, never filed after.
            $erase = DB::transaction(function () use ($submission, $part, $maker): ?string {
                $submission = self::held($submission);
                if ($part === RequestSubmissionView::MESSAGE_PART) {
                    $this->message($submission);
                    if ($submission->message_removed_at === null) {
                        $file = self::fileOf($submission->message_file_id);
                        $submission->forceFill(['message_removed_at' => now(), 'message_file_id' => null])->save();
                        if ($file instanceof ClientFile) {
                            return self::leaveProject($file);
                        }
                    }

                    return null;
                }
                $upload = $this->upload($submission, $part);
                $session = self::sessionOf($upload);
                if ($session !== null) {
                    if (! $session->trashed()) {
                        app(Workspaces::class)->assertCanDeleteSession($maker, $session);
                        $session->delete();
                    }
                } elseif ($upload->removed_at === null) {
                    $file = self::fileOf($upload->client_file_id);
                    if ($file instanceof ClientFile) {
                        $erase = $this->rehold($upload, $file, removed: true);
                        if ($erase !== false) {
                            return $erase;
                        }
                        $file->delete();
                        DeletedKinds::partsGone([$upload]);
                        $upload->forceFill(['client_file_id' => null, 'removed_at' => now()])->save();

                        return null;
                    }
                    $upload->forceFill(['removed_at' => now()])->save();
                }

                return null;
            });
            $this->files->erase($erase);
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
                if ($upload->removed_at->lte($over) || $upload->path === null || ! $this->readsAgain($upload)) {
                    throw self::expired();
                }
                $upload->forceFill(['removed_at' => null])->save();

                // A recording waits for the queue (it may be long); a file is back at once.
                return $upload->kind === 'recording' ? fn () => FileRequestSubmissionJob::dispatch($submission->id, $upload->id) : fn () => $this->filing->file($submission, $upload->id);
            });
            if ($then !== null) {
                $then();
            }
        });
        app(StorageMeter::class)->refresh($submission->user_id);
    }

    /**
     * Moves [$submission] to [$clientId] (one of [$maker]'s projects in its workspace, or none): without [$partIds] the
     * whole submission, its project and every part that is where it is; with them only those parts, and the submission
     * stays. Recordings change project; the message, screenshots and documents go to that project's Files (each the same
     * file, not read again) or back to the submission. A part in Trash is `409 part_removed`, checked before anything
     * changes; a recording still being filed lands where the submission is. A file that cannot be read goes along as it
     * is stored; one whose stored original is gone goes from project to project, and stays in its project when the rest
     * goes back to the submission.
     *
     * @param  list<string>|null  $partIds
     */
    public function move(RequestSubmission $submission, ?string $clientId, ?array $partIds, User $maker): void
    {
        $to = $clientId === null ? null : $this->project($submission, $clientId, $maker);
        [$written, $erase, $then] = [[], [], []];
        try {
            CurrentWorkspace::runAs($submission->workspace_id, function () use ($submission, $to, $partIds, &$written, &$erase, &$then): void {
                // Under the row's lock, as filing, taking out and putting back hold it: each finds what the other did.
                DB::transaction(function () use ($submission, $to, $partIds, &$written, &$erase, &$then): void {
                    $submission = self::held($submission);
                    $uploads = RequestUpload::query()->where('request_submission_id', $submission->id)->lockForUpdate()->get()->keyBy('id');
                    $places = [];
                    foreach ($partIds ?? [...($submission->message_text !== null ? [RequestSubmissionView::MESSAGE_PART] : []), ...$uploads->keys()->all()] as $id) {
                        $places[$id] = $this->place($submission, $id === RequestSubmissionView::MESSAGE_PART ? null : ($uploads[$id] ?? throw self::partNotFound()));
                        if ($partIds !== null && $places[$id]['removed']) {
                            throw new ApiError(409, 'part_removed', 'That part is in Trash. Restore it first.');
                        }
                    }
                    foreach ($places as $id => $place) {
                        // The whole submission takes along only what is where it is; a part already there stays.
                        if ($place['removed'] || $place['at'] === $to?->id || ($partIds === null && $place['at'] !== $submission->client_id)) {
                            continue;
                        }
                        $file = $place['file'];
                        if ($place['session'] instanceof CaptureSession) {
                            $place['session']->forceFill(['client_id' => $to?->id])->save();
                        } elseif ($file instanceof ClientFile && $to !== null) {
                            $old = $this->rekey($file, $to);
                            if ($old !== false) {
                                $erase[] = $old;
                                $written[] = $file->path;
                            }
                        } elseif ($file instanceof ClientFile && $id === RequestSubmissionView::MESSAGE_PART) {
                            $submission->forceFill(['message_file_id' => null])->save();
                            $erase[] = self::leaveProject($file);
                        } elseif ($file instanceof ClientFile) {
                            $old = $this->rehold($uploads[$id], $file, removed: false);
                            if ($old !== false && $old !== null) {
                                $erase[] = $old;
                                $written[] = $uploads[$id]->path;
                            }
                        } elseif ($to !== null && ($id === RequestSubmissionView::MESSAGE_PART || $uploads[$id]->kind !== 'recording')) {
                            // Kept with the submission until now: filed into the project once this is saved.
                            $then[] = $id;
                        }
                    }
                    if ($partIds === null) {
                        $submission->forceFill(['client_id' => $to?->id])->save();
                    }
                });
            });
        } catch (Throwable $e) {
            $this->files->erase(array_values(array_filter($written)));
            throw $e;
        }
        $this->files->erase(array_values(array_filter($erase)));
        foreach ($then as $id) {
            try {
                $this->filing->file($submission->refresh(), $id, $to);
            } catch (RecordingUndecryptable) {
                // It cannot be read now: it stays with the submission, and the others are filed.
            }
        }
        app(StorageMeter::class)->refresh($maker->id);
    }

    /**
     * Where one part is now: the message ([$upload] null) or an upload, its recording or project file, the project it
     * is in (null: the Inbox or the submission) and whether it is in Trash.
     *
     * @return array{session: ?CaptureSession, file: ?ClientFile, at: ?string, removed: bool}
     */
    private function place(RequestSubmission $submission, ?RequestUpload $upload): array
    {
        if ($upload === null) {
            $this->message($submission);
            $file = self::fileOf($submission->message_file_id);

            return ['session' => null, 'file' => $file, 'at' => $file?->client_id, 'removed' => $submission->message_removed_at !== null];
        }
        $session = self::sessionOf($upload);
        $file = $session === null ? self::fileOf($upload->client_file_id) : null;

        return ['session' => $session, 'file' => $file, 'at' => $session !== null ? $session->client_id : $file?->client_id,
            'removed' => $upload->removed_at !== null || ($session?->trashed() ?? false)];
    }

    /** One of [$maker]'s projects in [$submission]'s workspace (`404 client_not_found`), not archived (`409 project_archived`). */
    private function project(RequestSubmission $submission, string $clientId, User $maker): Client
    {
        $project = Client::query()->withoutGlobalScopes()->whereKey($clientId)->where('workspace_id', $submission->workspace_id)
            ->where('user_id', $maker->id)->first();
        if (! $project instanceof Client) {
            throw new ApiError(404, 'client_not_found', 'Project not found.');
        }
        if ($project->archived_at !== null) {
            throw new ApiError(409, 'project_archived', 'That project is archived. Unarchive it first.');
        }

        return $project;
    }

    /**
     * Deletes [$submission]: its recordings go to Trash (each restored as any recording), its message, screenshots and
     * documents are erased at once. Parts moved to another project than the submission's stay there and leave it.
     * Allowed or not is decided before anything changes; the row goes first, locked, so a filing run waits for it and
     * files nothing after; the stored files go once that is saved. Nothing of the sender's stays behind: the bell's item
     * (its title has their name) goes with it, and its uploads keep no name, size, sum or type of what they sent (each row
     * stays, so a link's files and a day's voice notes count as they did).
     */
    public function delete(RequestSubmission $submission, User $maker): void
    {
        $this->files->erase(CurrentWorkspace::runAs($submission->workspace_id, fn (): array => $this->eraseSubmission($submission, $maker)));
        app(StorageMeter::class)->refresh($maker->id);
    }

    /**
     * Deletes a submission that was deleted before and came back with a restored backup (Deletions\AfterRestore): what
     * it holds itself is erased. Its recordings and files only leave it: those that went with it are on the list of
     * deletions themselves, and the maker may have moved others away before.
     */
    public function eraseRestored(RequestSubmission $submission): void
    {
        $this->files->erase(CurrentWorkspace::runAs($submission->workspace_id, fn (): array => $this->eraseSubmission($submission, null)));
        app(StorageMeter::class)->refresh($submission->user_id);
    }

    /**
     * What delete() and eraseRestored() do: with [$maker], who deletes it, its recordings and files go too; without one
     * they only leave it.
     *
     * @return list<string> the stored files to erase once this is saved
     */
    private function eraseSubmission(RequestSubmission $submission, ?User $maker): array
    {
        return DB::transaction(function () use ($submission, $maker): array {
            // As it is now: moved to another project a moment ago, its parts are there and go with it.
            $submission = RequestSubmissionFiling::held($submission);
            if ($submission === null) {
                return [];
            }
            // Read again under the lock: a part filed a moment ago is here too.
            $kept = RequestUpload::query()->where('request_submission_id', $submission->id)->whereNotNull('path')->orderBy('id')->lockForUpdate()->get();
            $sessions = CaptureSession::acrossPeople()->withTrashed()->where('request_submission_id', $submission->id)->orderBy('id')->lockForUpdate()->get();
            $files = ClientFile::query()->withoutGlobalScopes()->where('request_submission_id', $submission->id)->orderBy('id')->lockForUpdate()->get();
            if ($maker !== null) {
                foreach ($sessions as $session) {
                    if ($session->client_id === $submission->client_id && ! $session->trashed()) {
                        app(Workspaces::class)->assertCanDeleteSession($maker, $session);
                    }
                }
            }
            // Before the row goes: its uploads lose their link to it then (request_submission_id null on delete).
            RequestUpload::query()->where('request_submission_id', $submission->id)->update(['name' => '', 'sha256' => '', 'size_bytes' => 0, 'mime' => null, 'error' => null]);
            User::query()->find($submission->user_id)?->notifications()->where('dedupe_key', ActivityFeed::REQUEST_RECEIVED.':'.$submission->id)->delete();
            $submission->delete();

            $erase = [];
            foreach ($sessions as $session) {
                // None points at a submission that is gone, those in Trash included.
                $session->forceFill(['request_submission_id' => null])->save();
                if ($maker !== null && $session->client_id === $submission->client_id && ! $session->trashed()) {
                    $session->delete();
                }
            }
            foreach ($files as $file) {
                if ($maker !== null && $file->client_id === $submission->client_id) {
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
    }

    /**
     * A project's [$file] that is a screenshot or document of a submission, deleted from the project: it goes back to its
     * submission, which alone deletes it. False for any other file (the message's text file too: the submission has the
     * words), and when its stored original is gone: nothing is left to give back, so it is deleted as any other. One that
     * cannot be read goes back as it is stored. A storage that does not answer throws, and nothing changes.
     */
    public function backToMessage(ClientFile $file): bool
    {
        $sent = RequestUpload::query()->where('client_file_id', $file->id)->whereNotNull('request_submission_id')->first(['id', 'request_submission_id']);
        $submission = $sent === null ? null : RequestSubmission::acrossPeople()->find($sent->request_submission_id);
        if ($sent === null || ! $submission instanceof RequestSubmission) {
            return false;
        }
        [$back, $erase] = DB::transaction(function () use ($submission, $sent, $file): array {
            // Read again under the lock: moved, taken out or deleted a moment ago, it is no longer this file's to give back.
            $held = RequestSubmissionFiling::held($submission);
            $upload = $held === null ? null : RequestUpload::query()->lockForUpdate()->find($sent->id);
            $now = self::fileOf($file->id);

            if (! $now instanceof ClientFile || $upload?->client_file_id !== $file->id) {
                return [$now === null, null];
            }
            $old = $this->rehold($upload, $now, removed: false);

            return $old === false ? [false, null] : [true, $old];
        });
        $this->files->erase($erase);

        return $back;
    }

    /**
     * A file in a project, read under its lock (fileOf), back with its submission (taken out when [$removed]): its original kept again on the upload,
     * the project's copy gone. Gives that copy's stored file, to erase once the hold ends; false, and nothing changed,
     * when it is gone. One that is there and cannot be read becomes the upload's as it is (RequestUpload::sealedFor), and
     * null is given: a server with a wrong key reads none, and must not erase any.
     */
    private function rehold(RequestUpload $upload, ClientFile $file, bool $removed): string|false|null
    {
        $held = self::freshKey('request-held/'.$upload->request_link_id, $upload->id);
        if (! $this->storedAgain($file, $held, $upload->id)) {
            if (! $this->files->exists((string) $file->path)) {
                return false;
            }
            $held = $file->path;
        }
        $upload->forceFill(['path' => $held, 'client_file_id' => null, 'removed_at' => $removed ? now() : null])->save();

        $copy = self::leaveProject($file);

        return $held === $file->path ? null : $copy;
    }

    /**
     * [$file]'s row goes, and what it holds stays with the submission. Quietly: its model would say that it is gone for good
     * (Deletions\DeletedKinds). Only the reader of papers hears of it, so the project forgets at once what it said. Gives its
     * stored file, to erase once this is saved; who calls counts the storage again.
     */
    private static function leaveProject(ClientFile $file): ?string
    {
        $file->deleteQuietly();
        ReadPapers::gone($file);

        return $file->path;
    }

    /**
     * [$upload]'s file out of its project and back with its message once more: it is in the project again with a restored
     * backup (Deletions\AfterRestore). When its stored original is gone (only the database was put back), the part takes up
     * what it has been kept as since. One that cannot be read goes back as it is stored.
     */
    public function unfileRestored(RequestUpload $upload): void
    {
        $submission = RequestSubmission::acrossPeople()->findOrFail($upload->request_submission_id);
        $this->move($submission, null, [$upload->id], User::query()->findOrFail($submission->user_id));
        $file = ClientFile::query()->withoutGlobalScopes()->find($upload->refresh()->client_file_id);
        if (! $file instanceof ClientFile) {
            return;
        }
        $folder = 'request-held/'.$upload->request_link_id;
        $held = array_filter($this->files->namesIn($folder), static fn (string $name): bool => str_starts_with($name, $upload->id.'.'));
        $this->files->erase(DB::transaction(static function () use ($upload, $file, $folder, $held): ?string {
            $upload->forceFill(['path' => $held === [] ? null : $folder.'/'.end($held), 'client_file_id' => null])->save();

            return self::leaveProject($file);
        }));
        app(StorageMeter::class)->refresh($submission->user_id);
    }

    /**
     * What [$upload] holds, in a project or with its message, for good: its project file was deleted, and has come back with
     * a restored backup (Deletions\AfterRestore).
     */
    public function erasePartRestored(RequestUpload $upload): void
    {
        ClientFile::query()->withoutGlobalScopes()->whereKey($upload->client_file_id)->get()
            ->each(static fn (ClientFile $file) => app(ClientWorkspace::class)->eraseFile($file));
        $this->files->erase($upload->path);
        $upload->forceFill(['path' => null, 'client_file_id' => null, 'removed_at' => null])->save();
        app(StorageMeter::class)->refresh((int) $upload->link->user_id);
    }

    /**
     * [$file], read under its lock (fileOf), in [$to]'s Files: the same file (its id, words and readiness kept), stored again under that project. Gives
     * the old stored file, to erase once the hold ends; false when it cannot be read (storedAgain): then only its row
     * moves, with what was read from it, and what is stored stays where it is.
     */
    private function rekey(ClientFile $file, Client $to): string|false|null
    {
        $path = self::freshKey('client-files/'.$to->id, $file->id);
        $old = $this->storedAgain($file, $path, $file->id) ? $file->path : false;
        $file->forceFill(['client_id' => $to->id, ...($old === false ? [] : ['path' => $path])])->save();

        return $old;
    }

    /**
     * [$file]'s original stored once more as [$path], sealed for [$id]. False when the original is gone or cannot be read:
     * it is read whole before anything is written, so nothing has changed then. A storage that does not answer throws.
     */
    private function storedAgain(ClientFile $file, string $path, string $id): bool
    {
        if (! $this->files->exists((string) $file->path)) {
            return false;
        }
        $plain = RecordingFiles::tempPath('request');
        try {
            $this->files->decryptToFile((string) $file->path, $plain, $file->id);
            $this->files->encryptInto($plain, $path, $id);
        } catch (RecordingUndecryptable) {
            return false;
        } finally {
            @unlink($plain);
        }

        return true;
    }

    /** Whether a file that was kept as it is, because it could not be read, can be read now. Any other is taken as readable. */
    private function readsAgain(RequestUpload $upload): bool
    {
        if ($upload->sealedFor() === $upload->id) {
            return true;
        }
        $plain = RecordingFiles::tempPath('request');
        try {
            $this->files->decryptToFile((string) $upload->path, $plain, $upload->sealedFor());
        } catch (RecordingUndecryptable) {
            return false;
        } finally {
            @unlink($plain);
        }

        return true;
    }

    /**
     * A key of its own for each copy, in [$folder]: `<id>.<random>.elr`. The key an earlier copy had may still have a
     * delete the bucket refused waiting for its retry (RecordingFiles::erase), and that delete must never find this one.
     */
    private static function freshKey(string $folder, string $id): string
    {
        return $folder.'/'.$id.'.'.bin2hex(random_bytes(8)).'.elr';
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

        return $upload instanceof RequestUpload ? $upload : throw self::partNotFound();
    }

    /** The submission's message, or `404 not_found` when it has none. */
    private function message(RequestSubmission $submission): void
    {
        if ($submission->message_text === null) {
            throw self::partNotFound();
        }
    }

    private static function partNotFound(): ApiError
    {
        return new ApiError(404, 'not_found', 'Part not found.');
    }

    /** A project's file as it is now, its row locked until the transaction ends; null once it is deleted. */
    private static function fileOf(?string $id): ?ClientFile
    {
        return $id === null ? null : ClientFile::query()->withoutGlobalScopes()->lockForUpdate()->find($id);
    }

    /** The recording an upload became, in Trash or not, its row locked as fileOf()'s; null while it is not one (yet). */
    private static function sessionOf(RequestUpload $upload): ?CaptureSession
    {
        $sessionId = $upload->recording_id !== null ? Recording::query()->withoutGlobalScopes()->whereKey($upload->recording_id)->value('capture_session_id') : null;

        return is_string($sessionId) ? CaptureSession::acrossPeople()->withTrashed()->lockForUpdate()->find($sessionId) : null;
    }

    private static function expired(): ApiError
    {
        return new ApiError(410, 'restore_expired', 'This part can no longer be restored.');
    }
}
