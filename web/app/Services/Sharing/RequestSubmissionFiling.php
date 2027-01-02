<?php

declare(strict_types=1);

namespace App\Services\Sharing;

use App\Enums\RecordingRole;
use App\Enums\SessionStatus;
use App\Enums\SourceApp;
use App\Enums\SourceDevice;
use App\Exceptions\ApiError;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\RequestLink;
use App\Models\RequestSubmission;
use App\Models\RequestUpload;
use App\Models\Workspace;
use App\Services\ClientAi\ClientWorkspace;
use App\Services\ConsoleUploads;
use App\Services\Deletions\DeletionList;
use App\Services\FinalTranscriptCoordinator;
use App\Services\RecordingIngestor;
use App\Services\Storage\RecordingFiles;
use App\Services\Storage\StorageMeter;
use App\Services\Workspaces\CurrentWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Where a sent submission's parts go (docs/API.md "Request messages", since 2.0.0-cc), run by FileRequestSubmissionJob:
 * sound and video become recordings (the link's project, else the Inbox), transcribed like any; with a project the
 * message (a text file of its plain-text copy), screenshots and documents go to its Files. Without one they stay with
 * the submission. Each part is filed once: a run again files only what is left. A part taken out to Trash is not filed;
 * put back, it is filed where the submission is then (its project, which a move changes).
 */
final class RequestSubmissionFiling
{
    /** How long a part may be on its way (FileRequestSubmissionJob: three runs, the last 11 minutes after the first). */
    public const FILING_MINUTES = 30;

    /** A send saves its submission and that submission's uploads within this long of each other. */
    private const SENT_SECONDS = 5;

    public function __construct(private readonly RequestLinks $links, private readonly RecordingFiles $files) {}

    /**
     * Files what is left of [$submission]; [$only]: that part alone (an upload's id, or `message`); [$into]: into that
     * project, not where the submission is (a part move; else each part goes where the submission is as it is filed).
     * [$since]: a run again (FileRequestSubmissionJob) leaves alone what changed after its job was queued, so a part its
     * maker moved back to the submission stays there, and the message while the submission changed.
     */
    public function file(RequestSubmission $submission, ?string $only = null, ?Client $into = null, ?CarbonInterface $since = null): void
    {
        $link = $submission->link;
        CurrentWorkspace::runAs($link->workspace_id, function () use ($submission, $link, $only, $into, $since): void {
            // Where the submission is as the run starts: each part reads it again as it is filed (a move meanwhile).
            $project = $into ?? $this->projectOf($submission);
            $failure = null;
            $voice = 0;
            foreach ($submission->uploads()->orderBy('created_at')->orderBy('id')->get() as $upload) {
                $voice += $upload->part === 'voice_note' ? 1 : 0;
                if (($only !== null && $upload->id !== $only) || $upload->path === null || $upload->removed_at !== null
                    || ($upload->kind !== 'recording' && $project === null) || ($since !== null && $upload->updated_at?->gt($since))) {
                    continue;
                }
                // Deleted meanwhile: what is left is its delete's to erase.
                if (! self::stillThere($submission)) {
                    return;
                }
                try {
                    $upload->kind === 'recording' ? $this->record($submission, $link, $into, $upload, $voice) : $this->store($submission, $into, $upload, again: $only !== null);
                } catch (ApiError) {
                    // The maker's storage cannot hold it now: it stays with the submission.
                } catch (Throwable $e) {
                    $failure ??= $e;
                }
            }
            // Once only: a message taken out, or changed since (its file deleted from the project), is not filed again.
            if (($only === null || $only === RequestSubmissionView::MESSAGE_PART) && $project !== null && $submission->message_text !== null
                && $submission->message_file_id === null && $submission->message_removed_at === null && ($since === null || ! $submission->updated_at?->gt($since))) {
                $this->storeMessage($submission, $into, again: $only !== null);
            }
            app(StorageMeter::class)->refresh($link->user_id);
            // The others are filed; the job runs again for this one.
            if ($failure !== null) {
                throw $failure;
            }
        });
    }

    private function record(RequestSubmission $submission, RequestLink $link, ?Client $into, RequestUpload $upload, int $voice): void
    {
        $held = (string) $upload->path;
        $plain = RecordingFiles::tempPath('request');
        try {
            $this->files->decryptToFile($held, $plain, $upload->id);
            $session = DB::transaction(function () use ($submission, $link, $into, $upload, $voice, $plain, $held): ?CaptureSession {
                $now = self::waiting($submission, $upload, $held);
                if ($now === null) {
                    return null;
                }
                // Where the submission is now (none: the Inbox), unless a part move named the project.
                $project = $into ?? $this->projectOf($now);
                $session = CaptureSession::acrossPeople()->create([
                    'workspace_id' => $link->workspace_id,
                    'user_id' => $link->user_id,
                    'device_id' => null,
                    'client_id' => $project?->id,
                    // Where its link sends it, unless the maker has moved it.
                    'link_waits' => $into === null && $project?->id === $link->client_id,
                    'origin' => CaptureSession::ORIGIN_REQUESTED,
                    'client_ref' => (string) Str::uuid(),
                    'source_device' => SourceDevice::Web,
                    'source_app' => SourceApp::VoiceNote,
                    'title' => $upload->part === 'voice_note' ? 'Voice note '.$voice : ConsoleUploads::titleFromFileName($upload->name),
                    'file_name' => ConsoleUploads::fileName($upload->name),
                    'started_at' => now(),
                    'ended_at' => now(),
                    'status' => SessionStatus::Uploading,
                    'final_provider' => $this->links->providerFor($project),
                    'request_submission_id' => $submission->id,
                ]);
                $recording = app(RecordingIngestor::class)->ingestLocalFile($session, $plain, RecordingRole::Primary, (string) $upload->mime);
                $upload->update(['recording_id' => $recording->id, 'path' => null]);

                return $session;
            });
        } finally {
            @unlink($plain);
        }
        if ($session === null) {
            return;
        }
        $this->files->erase($held);
        app(FinalTranscriptCoordinator::class)->maybeStart($session);
    }

    /** [$again]: its maker had taken it back out of a project; the list of deletions then knows that it is in one again. */
    private function store(RequestSubmission $submission, ?Client $into, RequestUpload $upload, bool $again): void
    {
        $held = (string) $upload->path;
        $plain = RecordingFiles::tempPath('request');
        try {
            $this->files->decryptToFile($held, $plain, $upload->sealedFor());
            $filed = DB::transaction(function () use ($submission, $into, $upload, $again, $plain, $held): bool {
                $now = self::waiting($submission, $upload, $held);
                // Moved to no project meanwhile: it stays with the submission.
                $project = $now === null ? null : $into ?? $this->projectOf($now);
                if ($project === null) {
                    return false;
                }
                // Its bytes are counted already, held with the submission (StorageMeter): moving them adds nothing.
                $file = app(ClientWorkspace::class)->storeFile($project, $plain, $upload->name, (string) $upload->mime, $upload->size_bytes, $submission->user_id, $upload->size_bytes);
                $file->update(['request_submission_id' => $submission->id]);
                $upload->update(['client_file_id' => $file->id, 'path' => null]);
                if ($again) {
                    DeletionList::note('part_unfiled', $upload, back: true);
                }

                return true;
            });
        } finally {
            @unlink($plain);
        }
        if ($filed) {
            $this->files->erase($held);
        }
    }

    /** The message as a text file named from the sender, holding its plain-text copy; [$again] as in store(). */
    private function storeMessage(RequestSubmission $submission, ?Client $into, bool $again): void
    {
        $plain = RecordingFiles::tempPath('request');
        try {
            file_put_contents($plain, (string) $submission->message_text);
            // The file and its mark together, so a run again never makes a second one.
            DB::transaction(function () use ($submission, $into, $again, $plain): void {
                // Read again under the lock: taken out, filed or moved to no project a moment ago, it is not filed (again).
                $now = self::held($submission);
                $project = $now === null ? null : $into ?? $this->projectOf($now);
                if ($now === null || $project === null || $now->message_file_id !== null || $now->message_removed_at !== null) {
                    return;
                }
                $file = app(ClientWorkspace::class)->storeFile($project, $plain, self::messageName($submission->sender_name), 'text/plain', (int) filesize($plain), $submission->user_id);
                $file->update(['request_submission_id' => $submission->id]);
                $submission->update(['message_file_id' => $file->id]);
                if ($again) {
                    DeletionList::note('text_unfiled', $submission, back: true);
                }
            });
        } catch (ApiError) {
            // No room: the message stays with the submission.
        } finally {
            @unlink($plain);
        }
    }

    /**
     * The parts of [$submissions] still on their way to where they go: `<submission>/<part>` => true. Past FILING_MINUTES,
     * or changed since it was sent (moved back, or its project's copy deleted), a part stays where it is.
     *
     * @param  Collection<int, RequestSubmission>  $submissions
     * @return array<string, true>
     */
    public static function onTheWay(Collection $submissions): array
    {
        $since = now()->subMinutes(self::FILING_MINUTES);
        $unchanged = static fn (RequestSubmission $submission, ?CarbonInterface $changed): bool => $changed?->lte($submission->created_at->copy()->addSeconds(self::SENT_SECONDS)) ?? true;
        $new = $submissions->filter(fn (RequestSubmission $submission): bool => $submission->created_at->gt($since))->keyBy('id');
        $waiting = [];
        foreach ($new as $id => $submission) {
            if ($submission->client_id !== null && $submission->message_file_id === null && $submission->message_removed_at === null && $unchanged($submission, $submission->updated_at)) {
                $waiting[$id.'/'.RequestSubmissionView::MESSAGE_PART] = true;
            }
        }
        // A recording also waits for the queue once it is put back, whenever it was sent.
        $held = RequestUpload::query()->whereIn('request_submission_id', $submissions->pluck('id'))->whereNotNull('path')->whereNull('removed_at')
            ->where(fn ($q) => $q->whereIn('request_submission_id', $new->keys())->orWhere('updated_at', '>', $since))->get(['id', 'request_submission_id', 'kind', 'updated_at']);
        foreach ($held as $upload) {
            $submission = $new->get((string) $upload->request_submission_id);
            if ($upload->kind === 'recording' ? $upload->updated_at?->gt($since) : ($submission?->client_id !== null && $unchanged($submission, $upload->updated_at))) {
                $waiting[$upload->request_submission_id.'/'.$upload->id] = true;
            }
        }

        return $waiting;
    }

    /** Where [$submission] is: its project while that is its maker's in its workspace, else none (the Inbox). */
    public function projectOf(RequestSubmission $submission): ?Client
    {
        return $submission->client_id === null ? null : Client::query()->withoutGlobalScopes()->whereKey($submission->client_id)
            ->where('workspace_id', $submission->workspace_id)->where('user_id', $submission->user_id)->first();
    }

    /** Whether [$submission] is still there (a cheap look between parts; each part reads it again under its lock). */
    private static function stillThere(RequestSubmission $submission): bool
    {
        return RequestSubmission::acrossPeople()->whereKey($submission->id)->value('id') !== null;
    }

    /**
     * [$submission] read again, its row held until the transaction ends, so a delete, a part taken out or put back and a
     * part being filed run one after the other: each finds what the one before did. Null once it is deleted.
     */
    public static function held(RequestSubmission $submission): ?RequestSubmission
    {
        // A plain locked select: a lock inside EXISTS (…) is not one every database takes.
        $now = RequestSubmission::acrossPeople()->whereKey($submission->id)->lockForUpdate()->first();
        // The workspace after it, shared, before any recording or file: a project deleted meanwhile waits, or is gone before
        // (docs/runbooks/DATABASE_LOCKS.md).
        if ($now !== null) {
            Workspace::query()->whereKey($now->workspace_id)->sharedLock()->value('id');
        }

        return $now;
    }

    /**
     * [$submission] under its lock while [$upload] still waits at [$held] (not filed, taken out or deleted meanwhile),
     * else null.
     */
    private static function waiting(RequestSubmission $submission, RequestUpload $upload, string $held): ?RequestSubmission
    {
        $now = self::held($submission);
        if ($now === null) {
            return null;
        }
        $part = RequestUpload::query()->whereKey($upload->id)->lockForUpdate()->first();

        return $part instanceof RequestUpload && $part->path === $held && $part->removed_at === null ? $now : null;
    }

    /** A safe file name from a stranger's words: no slashes, control or direction characters, at most 100 characters. */
    public static function messageName(?string $sender): string
    {
        $name = trim((string) preg_replace('/[\/\\\\\p{C}]+/u', ' ', (string) $sender));
        $name = $name === '' ? 'Message' : 'Message from '.$name;

        return mb_substr($name, 0, 96).'.txt';
    }
}
