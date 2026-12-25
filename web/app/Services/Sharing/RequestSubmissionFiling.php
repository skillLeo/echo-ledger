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
use App\Services\ClientAi\ClientWorkspace;
use App\Services\ConsoleUploads;
use App\Services\FinalTranscriptCoordinator;
use App\Services\RecordingIngestor;
use App\Services\Storage\RecordingFiles;
use App\Services\Storage\StorageMeter;
use App\Services\Workspaces\CurrentWorkspace;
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
    public function __construct(private readonly RequestLinks $links, private readonly RecordingFiles $files) {}

    /**
     * Files what is left of [$submission]; [$only]: that part alone (an upload's id, or `message`); [$into]: into that
     * project, not where the submission is (a move).
     */
    public function file(RequestSubmission $submission, ?string $only = null, ?Client $into = null): void
    {
        $link = $submission->link;
        CurrentWorkspace::runAs($link->workspace_id, function () use ($submission, $link, $only, $into): void {
            $project = $into ?? $this->projectOf($submission);
            $failure = null;
            $voice = 0;
            foreach ($submission->uploads()->orderBy('created_at')->orderBy('id')->get() as $upload) {
                $voice += $upload->part === 'voice_note' ? 1 : 0;
                if (($only !== null && $upload->id !== $only) || $upload->path === null || $upload->removed_at !== null
                    || ($upload->kind !== 'recording' && $project === null)) {
                    continue;
                }
                // Deleted meanwhile: what is left is its delete's to erase.
                if (! self::stillThere($submission)) {
                    return;
                }
                try {
                    $upload->kind === 'recording' ? $this->record($submission, $link, $project, $upload, $voice) : $this->store($submission, $project, $upload);
                } catch (ApiError) {
                    // The maker's storage cannot hold it now: it stays with the submission.
                } catch (Throwable $e) {
                    $failure ??= $e;
                }
            }
            // Once only: a message whose file its maker deleted (message_removed_at) is not filed again.
            if (($only === null || $only === RequestSubmissionView::MESSAGE_PART) && $project !== null && $submission->message_text !== null
                && $submission->message_file_id === null && $submission->message_removed_at === null) {
                $this->storeMessage($submission, $project);
            }
            app(StorageMeter::class)->refresh($link->user_id);
            // The others are filed; the job runs again for this one.
            if ($failure !== null) {
                throw $failure;
            }
        });
    }

    private function record(RequestSubmission $submission, RequestLink $link, ?Client $project, RequestUpload $upload, int $voice): void
    {
        $held = (string) $upload->path;
        $plain = RecordingFiles::tempPath('request');
        try {
            $this->files->decryptToFile($held, $plain, $upload->id);
            $session = DB::transaction(function () use ($submission, $link, $project, $upload, $voice, $plain, $held): ?CaptureSession {
                if (! self::waiting($submission, $upload, $held)) {
                    return null;
                }
                $session = CaptureSession::acrossPeople()->create([
                    'workspace_id' => $link->workspace_id,
                    'user_id' => $link->user_id,
                    'device_id' => null,
                    'client_id' => $project?->id,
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

    private function store(RequestSubmission $submission, Client $project, RequestUpload $upload): void
    {
        $held = (string) $upload->path;
        $plain = RecordingFiles::tempPath('request');
        try {
            $this->files->decryptToFile($held, $plain, $upload->id);
            $filed = DB::transaction(function () use ($submission, $project, $upload, $plain, $held): bool {
                if (! self::waiting($submission, $upload, $held)) {
                    return false;
                }
                // Its bytes are counted already, held with the submission (StorageMeter): moving them adds nothing.
                $file = app(ClientWorkspace::class)->storeFile($project, $plain, $upload->name, (string) $upload->mime, $upload->size_bytes, $submission->user_id, $upload->size_bytes);
                $file->update(['request_submission_id' => $submission->id]);
                $upload->update(['client_file_id' => $file->id, 'path' => null]);

                return true;
            });
        } finally {
            @unlink($plain);
        }
        if ($filed) {
            $this->files->erase($held);
        }
    }

    /** The message as a text file named from the sender, holding its plain-text copy. */
    private function storeMessage(RequestSubmission $submission, Client $project): void
    {
        $plain = RecordingFiles::tempPath('request');
        try {
            file_put_contents($plain, (string) $submission->message_text);
            // The file and its mark together, so a run again never makes a second one.
            DB::transaction(function () use ($submission, $project, $plain): void {
                // Read again under the lock: taken out or filed a moment ago, it is not filed (again).
                $now = self::held($submission);
                if ($now === null || $now->message_file_id !== null || $now->message_removed_at !== null) {
                    return;
                }
                $file = app(ClientWorkspace::class)->storeFile($project, $plain, self::messageName($submission->sender_name), 'text/plain', (int) filesize($plain), $submission->user_id);
                $file->update(['request_submission_id' => $submission->id]);
                $submission->update(['message_file_id' => $file->id]);
            });
        } catch (ApiError) {
            // No room: the message stays with the submission.
        } finally {
            @unlink($plain);
        }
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
        return RequestSubmission::acrossPeople()->whereKey($submission->id)->lockForUpdate()->first();
    }

    /** Whether [$upload] still waits, under its submission's lock, at [$held]: not filed, taken out or deleted meanwhile. */
    private static function waiting(RequestSubmission $submission, RequestUpload $upload, string $held): bool
    {
        if (self::held($submission) === null) {
            return false;
        }
        $now = RequestUpload::query()->whereKey($upload->id)->lockForUpdate()->first();

        return $now instanceof RequestUpload && $now->path === $held && $now->removed_at === null;
    }

    /** A safe file name from a stranger's words: no slashes, control or direction characters, at most 100 characters. */
    public static function messageName(?string $sender): string
    {
        $name = trim((string) preg_replace('/[\/\\\\\p{C}]+/u', ' ', (string) $sender));
        $name = $name === '' ? 'Message' : 'Message from '.$name;

        return mb_substr($name, 0, 96).'.txt';
    }
}
