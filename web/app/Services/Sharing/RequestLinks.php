<?php

declare(strict_types=1);

namespace App\Services\Sharing;

use App\Enums\RecordingRole;
use App\Enums\SessionStatus;
use App\Enums\SourceApp;
use App\Enums\SourceDevice;
use App\Enums\SttUseCase;
use App\Enums\UploadStatus;
use App\Enums\WorkspaceRole;
use App\Exceptions\ApiError;
use App\Jobs\HoldRequestUploadJob;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientFile;
use App\Models\Recording;
use App\Models\RequestLink;
use App\Models\RequestSend;
use App\Models\RequestSubmission;
use App\Models\RequestUpload;
use App\Models\User;
use App\Models\Workspace;
use App\Services\ChunkedUploadService;
use App\Services\ClientAi\ClientWorkspace;
use App\Services\ConsoleUploads;
use App\Services\Data\CompleteOutcome;
use App\Services\SettingsRepository;
use App\Services\Storage\RecordingFiles;
use App\Services\Workspaces\PlanLimits;
use App\Stt\Audio\AudioPrep;
use App\Stt\LanguageChoice;
use App\Stt\LanguageRouter;
use App\Support\ServerNames;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;
use ZipArchive;

/**
 * Request links (docs/API.md "Request links", since v1.5). Anyone with the link sends files on `/r/{token}` without an
 * account. Sound and video (by their content, not only their name) become recordings of the link's maker, in its
 * project or the Inbox, titled from the file name and marked `requested`; with a project, PDF, Word, text and images
 * go to its Files. Everything else is refused with a plain message, as are files over the link's size, more files
 * than it takes, and anything once it is revoked or expired. Uploads come in chunks like the console's.
 */
final class RequestLinks
{
    public const DEFAULT_TITLE = 'Send me your files';

    public const MAX_FILES = 100;

    /** Documents and images a project's Files take from a request link, by extension, as stored. */
    public const DOCUMENTS = [
        'pdf' => 'application/pdf',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'txt' => 'text/plain',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'webp' => 'image/webp',
    ];

    public const REFUSED = 'This link takes sound and video files (and, for a project, PDF, Word, text and image files). This file is none of them.';

    public const NEEDS_PROJECT = 'This link takes sound and video files only.';

    /**
     * An upload that has received nothing for this long is abandoned: it no longer counts toward the link's files, and
     * TempFileSweeper ends it (sooner once its link is revoked or expired, as nobody can resume it then).
     */
    public const ABANDONED_HOURS = 24;

    /** An upload still coming: chunks being sent, or (a message page's large file) being finished in the queue. */
    public const COMING = ['uploading', 'assembling'];

    public const ABANDONED = 'This file was not finished. Send it again.';

    /** Bytes of the first chunk looked at to tell what a file really is. */
    public const SNIFF_BYTES = 64 * 1024;

    /** Since 2.0.0-cc: what a message page's screenshot may be. */
    public const SCREENSHOTS = ['image/png', 'image/jpeg', 'image/webp'];

    /** A voice note may run this much past the link's limit (the recorder stops a moment late). */
    private const VOICE_SLACK_SECONDS = 5;

    /** Longer than finishing a file takes, so the lock outlives only a request that died while holding it. */
    private const COMPLETE_LOCK_SECONDS = 900;

    public function __construct(private readonly ChunkedUploadService $uploads) {}

    // ---- Links -----------------------------------------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $settings  the message page's settings (since 2.0.0-cc), checked by the caller
     * @return array{link: RequestLink, url: string}
     */
    public function create(int $workspaceId, int $userId, ?Client $project, ?string $title, ?Carbon $expiresAt, int $maxFiles, int $maxMb, array $settings = []): array
    {
        if ($expiresAt !== null && ! $expiresAt->isFuture()) {
            throw new ApiError(422, 'validation_failed', 'Choose an expiry in the future.', ['errors' => ['expires_at' => ['Choose an expiry in the future.']]]);
        }
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $link = RequestLink::query()->create([
            'workspace_id' => $workspaceId,
            'user_id' => $userId,
            'client_id' => $project?->id,
            'token_hash' => hash('sha256', $token),
            'title' => mb_substr(trim((string) $title) !== '' ? trim((string) $title) : self::DEFAULT_TITLE, 0, 200),
            'expires_at' => $expiresAt,
            'max_files' => max(1, min(self::MAX_FILES, $maxFiles)),
            'max_mb' => max(1, min(self::maxMegabytes(), $maxMb)),
            ...$settings,
        ]);

        return ['link' => $link, 'url' => self::url($token)];
    }

    /** The largest `max_mb` a link may have: the size of the largest recording the server takes. */
    public static function maxMegabytes(): int
    {
        return max(1, intdiv((int) config('echoledger.max_recording_bytes'), 1024 * 1024));
    }

    public static function url(string $token): string
    {
        return ServerNames::onMain(fn (): string => url('/r/'.$token));
    }

    /**
     * A link that can take files now, found by its token whoever is signed in; null for anything else. Since v1.5
     * also null once its person no longer records in its workspace (a viewer now, or no longer in it), and while their
     * account is in its 7-day deletion grace (it takes files again if they keep the account).
     */
    public function usable(string $token): ?RequestLink
    {
        if (preg_match('/^[A-Za-z0-9_-]{43}$/', $token) !== 1) {
            return null;
        }
        $link = RequestLink::acrossPeople()->where('token_hash', hash('sha256', $token))->first();
        if (! $link instanceof RequestLink || ! $link->isActive()) {
            return null;
        }
        if (User::query()->whereKey($link->user_id)->whereNotNull('deletes_at')->exists()) {
            return null;
        }
        $role = DB::table('workspace_user')->where('workspace_id', $link->workspace_id)->where('user_id', $link->user_id)->value('role');

        return is_string($role) && WorkspaceRole::tryFrom($role)?->records() === true ? $link : null;
    }

    public function revoke(RequestLink $link): void
    {
        if ($link->revoked_at === null) {
            $link->update(['revoked_at' => now()]);
        }
    }

    /** The link's project, when it still has one in its workspace. */
    public function project(RequestLink $link): ?Client
    {
        $project = $link->client;

        return $project instanceof Client && $project->workspace_id === $link->workspace_id && $project->user_id === $link->user_id ? $project : null;
    }

    // ---- Uploads ---------------------------------------------------------------------------------------------------

    /**
     * Starts one file, or picks up its unfinished upload (the same file on the same link, not yet abandoned). Refuses
     * types the link does not take, files over its size, more files than it takes (abandoned uploads not counted) and
     * files the plan's storage has no room for (counting what is still being sent).
     *
     * @param  array{name: string, size: int, sha256: string, type?: string|null, part?: string|null, duration_ms?: int|null}  $file
     */
    public function start(RequestLink $link, array $file, ?RequestSend $send = null): RequestUpload
    {
        $sha = strtolower($file['sha256']);
        $size = (int) $file['size'];
        // On a message page an upload belongs to its send: another send never picks it up.
        $unfinished = $link->uploads()->where('request_send_id', $send?->id)->where('sha256', $sha)->where('size_bytes', $size)->where('status', 'uploading')
            ->where('updated_at', '>=', now()->subHours(self::ABANDONED_HOURS))->first();
        if ($unfinished instanceof RequestUpload) {
            return $unfinished;
        }
        $this->assertFilesLeft($link, 0, $send);
        if ($size > $link->max_mb * 1024 * 1024) {
            throw new ApiError(413, 'too_large', "Files can be at most {$link->max_mb} MB here.");
        }
        $audioMime = ConsoleUploads::storedMime($file['name'], $file['type'] ?? null);
        $document = $audioMime === null ? self::documentType($file['name'], $file['type'] ?? null) : null;
        if ($audioMime === null && $document === null) {
            throw new ApiError(422, 'unsupported_type', self::REFUSED);
        }
        $project = $this->project($link);
        // A message page (since 2.0.0-cc) holds everything until the send, so it takes documents without a project.
        $part = $send !== null ? ($file['part'] ?? null) : null;
        if ($send !== null) {
            $this->assertPart($link, $part, $audioMime, $document, $file['duration_ms'] ?? null);
        } elseif ($document !== null && $project === null) {
            throw new ApiError(422, 'unsupported_type', self::NEEDS_PROJECT);
        }
        if ($document !== null && $size > ClientWorkspace::MAX_FILE_BYTES) {
            throw new ApiError(413, 'too_large', 'Documents and images can be at most '.intdiv(ClientWorkspace::MAX_FILE_BYTES, 1024 * 1024).' MB.');
        }
        $this->assertRoom($link, $size);
        // Since v1.6 a recording sent to the link counts as one of the owner's recordings a day.
        if ($audioMime !== null) {
            app(PlanLimits::class)->assertUploadsToday($link->workspace_id, $link->user_id);
        }
        $name = self::fileName($file['name']);

        return DB::transaction(function () use ($link, $project, $audioMime, $document, $name, $size, $sha, $send, $part): RequestUpload {
            // One start at a time in a workspace, then for its owner's storage (their links in every workspace), and the
            // checks run again once the new upload is in: two senders at once cannot pass the link's number of files or
            // the plan's storage together (the refusal rolls it back).
            Workspace::query()->whereKey($link->workspace_id)->lockForUpdate()->first();
            User::query()->whereKey($link->user_id)->lockForUpdate()->first();
            $upload = $send !== null ? $this->heldUpload($link, $send, $part, $audioMime, $document, $name, $size, $sha)
                : $this->newUpload($link, $project, $audioMime, $name, $size, $sha);
            $this->assertFilesLeft($link, 1, $send);
            $this->assertRoom($link, 0);
            if ($audioMime !== null) {
                app(PlanLimits::class)->assertUploadsToday($link->workspace_id, $link->user_id, 1);
            }

            return $upload;
        });
    }

    /**
     * `422 too_many_files` when the link's files (finished or still coming, $mine of them this request's) are all taken,
     * or [$send] has started as many as the link takes.
     */
    private function assertFilesLeft(RequestLink $link, int $mine, ?RequestSend $send): void
    {
        if ($this->filesTaken($link, $send) - $mine >= $link->max_files) {
            throw self::tooManyFiles($link);
        }
        // A send starts at most as many uploads as its link takes files, whatever became of them: a file refused once it
        // was read whole (a voice note too long, say) does not give its place back, so one send cannot have it read again
        // and again.
        if ($send !== null && $link->uploads()->where('request_send_id', $send->id)->count() - $mine >= $link->max_files) {
            throw new ApiError(422, 'too_many_files', 'This message has started all the files its link takes. Open the page again to send more.');
        }
    }

    /**
     * How many of the link's files are taken (finished, or still coming): since 2.0.0-cc a message page's files count once
     * their send is sent, and before that only for their own [$send]. A send left unsent holds none of the link's files
     * for anyone else, so the submission checks the number again (RequestSubmissions).
     */
    public function filesTaken(RequestLink $link, ?RequestSend $send = null): int
    {
        return $link->uploads()
            ->where(fn ($q) => $q->whereNull('request_send_id')->orWhereNotNull('request_submission_id')
                ->when($send !== null, fn ($q) => $q->orWhere('request_send_id', $send?->id)))
            ->where(fn ($q) => $q->where('status', 'ready')
                ->orWhere(fn ($q) => $q->whereIn('status', self::COMING)->where('updated_at', '>=', now()->subHours(self::ABANDONED_HOURS))))->count();
    }

    public static function tooManyFiles(RequestLink $link): ApiError
    {
        return new ApiError(422, 'too_many_files', 'This link takes at most '.$link->max_files.($link->max_files === 1 ? ' file.' : ' files.'));
    }

    /**
     * `507 storage_full` (since STO-B) when the link owner's storage cannot also hold $incoming bytes and every document still
     * being sent through their request links, in any workspace (they are stored once they finish). Recordings still coming
     * are the owner's own uploads, which StorageAccount counts already.
     */
    private function assertRoom(RequestLink $link, int $incoming): void
    {
        // The storage is the owner's, across their workspaces: so are the files still coming to it.
        $links = RequestLink::acrossPeople()->where('user_id', $link->user_id)->select('id');
        $alive = fn ($q) => $q->whereIn('status', self::COMING)->where('updated_at', '>=', now()->subHours(self::ABANDONED_HOURS));
        $coming = (int) RequestUpload::query()->whereIn('request_link_id', $links)
            ->where(fn ($q) => $q->where(fn ($q) => $alive($q)->whereNull('request_send_id'))
                // Since 2.0.0-cc: held on its upload for a send not sent yet (once sent, StorageMeter counts it).
                ->orWhere(fn ($q) => $q->where('status', 'ready')->whereNotNull('path')->whereNull('request_submission_id')))
            ->whereNull('recording_id')
            ->sum('size_bytes');
        // A message page's file still coming holds what has come of it, so starts alone hold no room; each chunk is
        // checked as it comes instead (chunk()).
        $coming += (int) RequestUpload::query()->whereIn('request_link_id', $links)->whereNotNull('request_send_id')->where($alive)
            ->get(['size_bytes', 'chunk_size_bytes', 'received_chunks'])
            ->sum(fn (RequestUpload $held): int => min($held->size_bytes, count($held->received_chunks ?? []) * $held->chunk_size_bytes));
        // A message's words kept with its submission, as stored (encrypted), filed or not (a filed one's text file is a
        // copy): they count too, so messages alone cannot pass the storage either (RequestSubmissions checks each one).
        $coming += (int) RequestSubmission::acrossPeople()->where('user_id', $link->user_id)
            ->sum(DB::raw('COALESCE(LENGTH(message_html), 0) + COALESCE(LENGTH(message_text), 0)'));
        try {
            app(PlanLimits::class)->assertStorage($link->workspace_id, $coming + $incoming, (int) $link->user_id);
        } catch (ApiError $e) {
            // The owner's words are about their account; the sender only needs to know it did not go (since STO-B 507).
            throw new ApiError($e->getStatusCode(), $e->apiCode(), 'This link cannot take more files right now.');
        }
    }

    /** `507 storage_full` when the owner's storage cannot also hold [$bytes] more with the messages kept (RequestSubmissions). */
    public function assertMessageRoom(RequestLink $link, int $bytes): void
    {
        try {
            $this->assertRoom($link, $bytes);
        } catch (ApiError $e) {
            throw new ApiError($e->getStatusCode(), $e->apiCode(), 'This link cannot take messages right now.');
        }
    }

    /** The upload's row and, for sound or video, its recording waiting for chunks. */
    private function newUpload(RequestLink $link, ?Client $project, ?string $audioMime, string $name, int $size, string $sha): RequestUpload
    {
        $chunkSize = ChunkedUploadService::advertisedChunkSize();
        if ($audioMime === null) {
            return $link->uploads()->create([
                'kind' => 'file', 'name' => $name, 'size_bytes' => $size, 'sha256' => $sha, 'status' => 'uploading',
                'chunk_size_bytes' => $chunkSize, 'total_chunks' => max(1, (int) ceil($size / $chunkSize)), 'received_chunks' => [],
            ]);
        }
        $session = CaptureSession::acrossPeople()->create([
            'workspace_id' => $link->workspace_id,
            'user_id' => $link->user_id,
            'device_id' => null,
            'client_id' => $project?->id,
            'link_waits' => true,
            'origin' => CaptureSession::ORIGIN_REQUESTED,
            'client_ref' => (string) Str::uuid(),
            'source_device' => SourceDevice::Web,
            'source_app' => SourceApp::VoiceNote,
            'title' => ConsoleUploads::titleFromFileName($name),
            // LIST-07: the sent file's own name for Details; the title made of it counts as nobody's (automatic title).
            'file_name' => ConsoleUploads::fileName($name),
            'started_at' => now(),
            'ended_at' => now(),
            'status' => SessionStatus::Uploading,
            'final_provider' => $this->providerFor($project),
        ]);
        $recording = $this->uploads->createRecording($session, [
            'role' => RecordingRole::Primary->value, 'mime' => $audioMime, 'codec' => null, 'channels' => 1, 'sample_rate' => null,
            'duration_ms' => null, 'size_bytes' => $size, 'sha256' => $sha,
        ], $chunkSize);

        return $link->uploads()->create([
            'kind' => 'recording', 'name' => $name, 'size_bytes' => $size, 'sha256' => $sha, 'status' => 'uploading',
            'recording_id' => $recording->id, 'chunk_size_bytes' => $chunkSize, 'total_chunks' => $recording->total_chunks,
        ]);
    }

    // ---- A message page's uploads (since 2.0.0-cc): checked and kept on the upload until their send is sent ----------

    /** What a message page's [$part] must be; a voice note that says it is too long is refused before it is sent. */
    private function assertPart(RequestLink $link, ?string $part, ?string $audioMime, ?string $document, mixed $durationMs): void
    {
        if ($part === 'voice_note') {
            if ($audioMime === null) {
                throw new ApiError(422, 'unsupported_type', 'A voice note is a sound file.');
            }
            if (! app(AudioPrep::class)->available()) {
                throw new ApiError(422, 'voice_unreadable', 'Voice notes cannot be taken here right now.');
            }
            if (is_numeric($durationMs) && (int) $durationMs > ($link->voice_note_max_minutes * 60 + self::VOICE_SLACK_SECONDS) * 1000) {
                throw self::voiceTooLong($link);
            }
        }
        if ($part === 'screenshot' && ! in_array($document, self::SCREENSHOTS, true)) {
            throw new ApiError(422, 'unsupported_type', 'A screenshot is a PNG, JPEG or WebP picture.');
        }
    }

    private static function voiceTooLong(RequestLink $link): ApiError
    {
        $minutes = $link->voice_note_max_minutes;

        return new ApiError(422, 'voice_note_too_long', "Voice notes can be at most {$minutes} minutes here.", ['limit_minutes' => $minutes]);
    }

    /** A message page's upload: its chunks counted here, sound and video too (they become recordings once sent). */
    private function heldUpload(RequestLink $link, RequestSend $send, ?string $part, ?string $audioMime, ?string $document, string $name, int $size, string $sha): RequestUpload
    {
        $chunkSize = ChunkedUploadService::advertisedChunkSize();

        return $link->uploads()->create([
            'request_send_id' => $send->id, 'part' => $part, 'mime' => $audioMime ?? $document,
            'kind' => $audioMime !== null ? 'recording' : 'file',
            'name' => $name, 'size_bytes' => $size, 'sha256' => $sha, 'status' => 'uploading',
            'chunk_size_bytes' => $chunkSize, 'total_chunks' => max(1, (int) ceil($size / $chunkSize)), 'received_chunks' => [],
        ]);
    }

    /**
     * Finishes a message page's upload: assembled, verified, checked whole (a voice note's length read by ffmpeg), then
     * kept encrypted on the upload. Nothing is filed until its submission is sent.
     *
     * @return array{status: string}
     */
    private function hold(RequestUpload $upload): array
    {
        $missing = $this->missingParts($upload);
        if ($missing !== []) {
            throw new ApiError(422, 'upload_incomplete', 'Upload is incomplete.', ['missing_chunks' => $missing]);
        }
        $files = app(RecordingFiles::class);
        $plain = $this->uploads->tempPath('request');
        try {
            $this->assemble($upload, $plain);
            $mime = $this->heldType($upload, $plain);
            $path = 'request-held/'.$upload->request_link_id.'/'.$upload->id.'.elr';
            $link = $upload->link;
            try {
                $files->encryptInto($plain, $path, $upload->id);
                // Kept only if it still fits, one at a time for the owner's storage as start() runs: chunks sent at once
                // each pass their own check (chunk()), but what is kept never passes the plan's storage.
                $kept = DB::transaction(function () use ($link, $upload, $path, $mime): ?bool {
                    User::query()->whereKey($link->user_id)->lockForUpdate()->first();
                    // Cleared meanwhile (its send ended, say): it is not kept.
                    if (! in_array(RequestUpload::query()->whereKey($upload->id)->lockForUpdate()->value('status'), self::COMING, true)) {
                        return null;
                    }
                    try {
                        $this->assertRoom($link, 0);
                    } catch (ApiError) {
                        return false;
                    }
                    $upload->update(['path' => $path, 'mime' => $mime, 'status' => 'ready']);

                    return true;
                });
            } catch (Throwable $e) {
                $files->erase($path);
                throw $e;
            }
            if ($kept === null) {
                $files->erase($path);
                throw new ApiError(409, 'upload_finished', 'This file was not taken.');
            }
            if (! $kept) {
                $files->erase($path);
                $this->refuse($upload, 'This link cannot take more files right now.', 507, 'storage_full');
            }
        } finally {
            @unlink($plain);
        }
        $files->eraseFolder($upload->partsDirectory());

        return ['status' => 'ready'];
    }

    /** A message page's file this large is finished in the queue, not in the `complete` request (as recordings are). */
    private static function holdInlineMaxBytes(): int
    {
        return (int) config('echoledger.request_hold_inline_max_bytes', ChunkedUploadService::SYNC_ASSEMBLE_MAX_BYTES);
    }

    /**
     * `{"status": "assembling"}` once every chunk is in: HoldRequestUploadJob finishes the file, and `complete` asked
     * again answers this until it is ready, or refuses it as `complete` would have.
     *
     * @return array{status: string}
     */
    private function queueHold(RequestUpload $upload): array
    {
        $missing = $this->missingParts($upload);
        if ($missing !== []) {
            throw new ApiError(422, 'upload_incomplete', 'Upload is incomplete.', ['missing_chunks' => $missing]);
        }
        $upload->update(['status' => 'assembling']);
        HoldRequestUploadJob::dispatch($upload->id);

        return ['status' => 'assembling'];
    }

    /** Finishes a file queueHold() queued (HoldRequestUploadJob), one run at a time; a refusal is kept for `complete`. */
    public function holdQueued(RequestUpload $upload): void
    {
        $lock = Cache::lock('request-hold:'.$upload->id, self::COMPLETE_LOCK_SECONDS);
        if (! $lock->get()) {
            return;
        }
        try {
            if ($upload->refresh()->status !== 'assembling') {
                return;
            }
            $this->hold($upload);
        } catch (ApiError) {
            // Refused (refuse() keeps what to say), or incomplete after all: then it is sent again.
            $this->notFinished($upload);
        } finally {
            $lock->release();
        }
    }

    /** A queued file that could not be finished, while it still waits: not taken, and `complete` asks for it again. */
    public function notFinished(RequestUpload $upload): void
    {
        if ($upload->refresh()->status !== 'assembling') {
            return;
        }
        try {
            $this->refuse($upload, ChunkedUploadService::NOT_FINISHED, 422, 'upload_not_finished');
        } catch (ApiError) {
            // Said by `complete` when it is asked next.
        }
    }

    private static function refusalKey(RequestUpload $upload): string
    {
        return 'request-refusal:'.$upload->id;
    }

    /** What the assembled file at [$plain] really is, or the upload is refused. */
    private function heldType(RequestUpload $upload, string $plain): string
    {
        $head = (string) file_get_contents($plain, false, null, 0, self::SNIFF_BYTES);
        if ($upload->kind === 'recording') {
            if (! ConsoleUploads::isMediaHead($head)) {
                $this->refuse($upload, self::REFUSED);
            }
            if ($upload->part === 'voice_note') {
                $limit = $upload->link->voice_note_max_minutes * 60 + self::VOICE_SLACK_SECONDS;
                $seconds = app(AudioPrep::class)->decodedSeconds($plain, $limit + 1);
                if ($seconds === null || $seconds <= 0.0) {
                    $this->refuse($upload, 'The voice note could not be read. Record it again.', 422, 'voice_unreadable');
                }
                if ($seconds > $limit) {
                    $tooLong = self::voiceTooLong($upload->link);
                    $this->refuse($upload, $tooLong->getMessage(), 422, 'voice_note_too_long', $tooLong->extra());
                }
            }

            return (string) $upload->mime;
        }
        $mime = $this->documentIn($upload, $plain);
        if ($upload->part === 'screenshot' && ! in_array($mime, self::SCREENSHOTS, true)) {
            $this->refuse($upload, self::REFUSED);
        }

        return $mime;
    }

    /** What the assembled document at [$plain] really is, or the upload is refused. */
    private function documentIn(RequestUpload $upload, string $plain): string
    {
        try {
            return self::checkedDocument($plain, $upload->name);
        } catch (ApiError $e) {
            $this->refuse($upload, $e->getMessage(), $e->getStatusCode(), $e->apiCode());
        }
    }

    /** Every file still held on [$link], before the link goes (an erased account or workspace). */
    public function eraseHeld(RequestLink $link): void
    {
        $link->uploads()->whereNotNull('path')->get()->each(fn (RequestUpload $upload) => $this->forgetUnsent($upload));
        app(RecordingFiles::class)->eraseFolder('request-held/'.$link->id);
    }

    /** Erases a finished upload whose send was never sent (TempFileSweeper, once the send token ended). */
    public function forgetUnsent(RequestUpload $upload): void
    {
        app(RecordingFiles::class)->erase($upload->path);
        $upload->update(['status' => 'failed', 'error' => self::ABANDONED, 'path' => null]);
    }

    /**
     * Stores one chunk. The first chunk decides by its content whether the file is what its name says; one that is not
     * ends the upload (`422 unsupported_type`).
     *
     * @param  resource  $body
     */
    public function chunk(RequestUpload $upload, int $index, string $sha256, $body): RequestUpload
    {
        if ($upload->status !== 'uploading') {
            throw $upload->status === 'ready'
                ? new ApiError(409, 'upload_complete', 'This file is already sent.')
                : new ApiError(409, 'upload_finished', $upload->error ?? 'This file was not taken.');
        }
        if ($upload->recording_id !== null) {
            $recording = $this->recordingOf($upload);
            $this->uploads->storeChunk($recording, $index, $sha256, $body);
            if ($index === 0 && ! ConsoleUploads::firstChunkIsMedia($recording)) {
                $this->refuse($upload, self::REFUSED);
            }
            // The chunks are the recording's; the upload's own time says it is still alive (ABANDONED_HOURS).
            $upload->touch();

            return $upload->refresh();
        }

        if ($index < 0 || $index >= $upload->total_chunks) {
            throw new ApiError(422, 'validation_failed', 'Chunk index out of range.');
        }
        $bytes = self::part($body, $index, $upload->size_bytes, $upload->chunk_size_bytes, $sha256);
        if ($upload->request_send_id !== null && ! in_array($index, $upload->received_chunks ?? [], true)) {
            $this->assertRoom($upload->link, strlen($bytes));
        }
        app(RecordingFiles::class)->putPart($upload->partsDirectory().'/'.$index.'.part', $bytes);
        $head = substr($bytes, 0, self::SNIFF_BYTES);
        if ($index === 0 && ($upload->kind === 'recording' ? ! ConsoleUploads::isMediaHead($head) : self::sniffDocument($head, $upload->name) === null)) {
            $this->refuse($upload, self::REFUSED);
        }

        return DB::transaction(function () use ($upload, $index): RequestUpload {
            // Chunks sent at once each add themselves to the list as it is stored now, not as their request read it.
            $locked = RequestUpload::query()->lockForUpdate()->findOrFail($upload->id);
            $received = array_values(array_unique([...($locked->received_chunks ?? []), $index]));
            sort($received);
            // A chunk sent again changes nothing but still keeps the upload alive (ABANDONED_HOURS).
            $locked->fill(['received_chunks' => $received])->touch();

            return $locked;
        });
    }

    /**
     * Finishes a file once every chunk is in: a recording is assembled, verified, encrypted and transcribed as usual; a
     * document is verified, checked again as a whole and added to the project's Files. One finish at a time per
     * upload: a `complete` sent again while one runs is `409 upload_finished` (a document would be added twice, and
     * each copy read and counted), and one sent after it finds the file done.
     *
     * @return array{status: string, missing_chunks?: list<int>}
     */
    public function complete(RequestUpload $upload): array
    {
        // A large file of a message page is being finished in the queue (HoldRequestUploadJob): asked again, same answer.
        if ($upload->refresh()->status === 'assembling') {
            return ['status' => 'assembling'];
        }
        $lock = Cache::lock('request-complete:'.$upload->id, self::COMPLETE_LOCK_SECONDS);
        if (! $lock->get()) {
            throw new ApiError(409, 'upload_finished', 'This file is already being finished.');
        }
        try {
            return $this->finish($upload->refresh());
        } finally {
            $lock->release();
        }
    }

    /**
     * @return array{status: string, missing_chunks?: list<int>}
     */
    private function finish(RequestUpload $upload): array
    {
        if ($upload->status === 'ready') {
            return ['status' => 'ready'];
        }
        if ($upload->status === 'assembling') {
            return ['status' => 'assembling'];
        }
        if ($upload->status !== 'uploading') {
            // A message page's file refused once read whole is refused the same way when asked again (one finished in
            // the queue is first told this way).
            $refusal = $upload->request_send_id !== null ? Cache::get(self::refusalKey($upload)) : null;
            throw is_array($refusal) ? new ApiError((int) $refusal[0], (string) $refusal[1], (string) $refusal[2], (array) $refusal[3])
                : new ApiError(409, 'upload_finished', $upload->error ?? 'This file was not taken.');
        }
        if ($upload->request_send_id !== null) {
            return $upload->size_bytes > self::holdInlineMaxBytes() ? $this->queueHold($upload) : $this->hold($upload);
        }
        if ($upload->kind === 'recording') {
            $outcome = $this->uploads->markComplete($this->recordingOf($upload));

            return match ($outcome->state) {
                CompleteOutcome::INCOMPLETE => throw new ApiError(422, 'upload_incomplete', 'Upload is incomplete.', ['missing_chunks' => $outcome->missing]),
                CompleteOutcome::FAILED => throw new ApiError(422, 'verification_failed', ChunkedUploadService::VERIFICATION_FAILED),
                default => $this->received($upload),
            };
        }

        // Stored by a request that died before it could say so: the file must not be added twice.
        if ($upload->client_file_id !== null) {
            return $this->received($upload);
        }
        $missing = $this->missingParts($upload);
        if ($missing !== []) {
            throw new ApiError(422, 'upload_incomplete', 'Upload is incomplete.', ['missing_chunks' => $missing]);
        }
        $plain = $this->uploads->tempPath('request');
        try {
            $this->assemble($upload, $plain);
            $mime = $this->documentIn($upload, $plain);
            $project = $this->project($upload->link);
            if ($project === null) {
                $this->refuse($upload, self::NEEDS_PROJECT);
            }
            // Saved in the same moment as its place: whoever looks at the new file, as Madad does before it reads one, sees that
            // somebody else sent it.
            app(ClientWorkspace::class)->storeFile($project, $plain, $upload->name, $mime, $upload->size_bytes, $upload->link->user_id,
                stored: static fn (ClientFile $file): bool => $upload->update(['client_file_id' => $file->id]));
        } finally {
            @unlink($plain);
        }
        // Only now. A refusal and a file that fails its check remove the parts themselves; after any other failure (the
        // bucket's, say) they stay, and `complete` can be sent again.
        app(RecordingFiles::class)->eraseFolder($upload->partsDirectory());

        return $this->received($upload);
    }

    /**
     * The chunks of a document not on the list or not stored: parts on the server's own disk are not moved when the files
     * go to a bucket (docs/DEPLOY_VPS.md), and those are asked for again, as a recording's are.
     *
     * @return list<int>
     */
    private function missingParts(RequestUpload $upload): array
    {
        $received = array_flip($upload->received_chunks ?? []);
        $stored = array_flip(app(RecordingFiles::class)->namesIn($upload->partsDirectory()));

        return array_values(array_filter(range(0, $upload->total_chunks - 1), static fn (int $index): bool => ! isset($received[$index], $stored[$index.'.part'])));
    }

    /**
     * Where the browser is in an upload (a resumed one sends only the missing chunks).
     *
     * @return array<string, mixed>
     */
    public function state(RequestUpload $upload): array
    {
        $received = $upload->recording_id !== null ? $this->recordingOf($upload)->received_chunks : ($upload->received_chunks ?? []);

        return [
            'upload_id' => $upload->id,
            'status' => $upload->status,
            'chunk_size' => $upload->chunk_size_bytes,
            'total_chunks' => $upload->total_chunks,
            'missing_chunks' => array_values(array_diff(range(0, max(0, $upload->total_chunks - 1)), $received)),
        ];
    }

    /** @return array{status: string} */
    private function received(RequestUpload $upload): array
    {
        DB::transaction(function () use ($upload): void {
            $upload->update(['status' => 'ready']);
            RequestLink::query()->withoutGlobalScopes()->whereKey($upload->request_link_id)->increment('received');
        });

        return ['status' => 'ready'];
    }

    /**
     * Ends an upload nobody finished (TempFileSweeper): a recording still uploading is deleted, which erases its parts
     * at once (CaptureSession::booted), and a document's parts go. One whose every chunk came in, but whose request
     * died before it said so, counts as received instead.
     */
    public function abandon(RequestUpload $upload): void
    {
        $recording = $upload->kind === 'recording' && $upload->recording_id !== null ? Recording::query()->find($upload->recording_id) : null;
        if ($recording !== null && in_array($recording->upload_status, [UploadStatus::Assembling, UploadStatus::Ready], true)) {
            // Assembling is finished by recordings:recover; a later sweep sees it ready.
            if ($recording->upload_status === UploadStatus::Ready) {
                $this->received($upload);
            }

            return;
        }
        $session = $recording === null ? null
            : CaptureSession::acrossPeople()->whereKey($recording->capture_session_id)->first();
        if ($session !== null && $session->status === SessionStatus::Uploading) {
            $session->delete();
        }
        app(RecordingFiles::class)->eraseFolder($upload->partsDirectory());
        $upload->update(['status' => 'failed', 'error' => self::ABANDONED]);
    }

    /** Ends an upload that is not what the link takes: what was sent of it is deleted. */
    /** @param  array<string, mixed>  $extra */
    private function refuse(RequestUpload $upload, string $message, int $status = 422, string $code = 'unsupported_type', array $extra = []): never
    {
        if ($upload->kind === 'recording' && $upload->recording_id !== null) {
            // Still uploading: deleting the session erases the parts at once (CaptureSession::booted).
            Recording::query()->find($upload->recording_id)?->captureSession()->first()?->delete();
        }
        app(RecordingFiles::class)->eraseFolder($upload->partsDirectory());
        $upload->update(['status' => 'refused', 'error' => $message]);
        if ($upload->request_send_id !== null) {
            Cache::put(self::refusalKey($upload), [$status, $code, $message, $extra], now()->addHours(RequestSends::HOURS));
        }

        throw new ApiError($status, $code, $message, $extra);
    }

    private function recordingOf(RequestUpload $upload): Recording
    {
        $recording = Recording::query()->find($upload->recording_id);
        if (! $recording instanceof Recording) {
            throw new ApiError(404, 'not_found', 'This upload is no longer here.');
        }

        return $recording;
    }

    private function assemble(RequestUpload $upload, string $plain): void
    {
        if (! self::together($upload->partsDirectory(), $upload->total_chunks, $upload->size_bytes, $upload->sha256, $plain)) {
            $upload->update(['received_chunks' => []]);
            app(RecordingFiles::class)->eraseFolder($upload->partsDirectory());
            throw new ApiError(422, 'verification_failed', ChunkedUploadService::VERIFICATION_FAILED);
        }
    }

    // ---- The checks of a document, also for a file on a page after a call (App\Services\Madad\PageFiles) ---------------

    /** The last part of a path, without control or direction-changing characters (they can make a name read as another). */
    public static function fileName(string $name): string
    {
        $name = (string) preg_replace('/\p{C}+/u', '', basename(str_replace('\\', '/', $name)));

        return mb_substr(trim($name), 0, 255) ?: 'File';
    }

    /**
     * The part [$index] of a file of [$size] bytes that comes in parts of [$partBytes]: exactly as long as it must be, and whole.
     *
     * @param  resource  $body
     */
    public static function part($body, int $index, int $size, int $partBytes, string $sha256): string
    {
        $expected = min($partBytes, $size - $index * $partBytes);
        $bytes = (string) stream_get_contents($body, $expected + 1);
        if (strlen($bytes) !== $expected || ! hash_equals(strtolower($sha256), hash('sha256', $bytes))) {
            throw new ApiError(422, 'validation_failed', 'The chunk does not match its size or checksum. Send it again.');
        }

        return $bytes;
    }

    /**
     * What the whole document at [$path] really is, by its content and not by its name.
     *
     * @throws ApiError when it is none that is taken, or a Word file with too much in it
     */
    public static function checkedDocument(string $path, string $name): string
    {
        $mime = self::sniffDocument((string) file_get_contents($path, false, null, 0, self::SNIFF_BYTES), $name);
        $word = $mime === self::DOCUMENTS['docx'] ? self::wordBodySize($path) : null;
        if ($mime === null || ($mime === self::DOCUMENTS['docx'] && $word === null)) {
            throw new ApiError(422, 'unsupported_type', self::REFUSED);
        }
        if ($word !== null && $word > ClientWorkspace::MAX_WORD_BODY_BYTES) {
            throw new ApiError(413, 'too_large', ClientWorkspace::WORD_TOO_LARGE);
        }

        return $mime;
    }

    /** Puts the [$parts] parts in [$folder] together at [$plain]; false when that is not the file of [$bytes] bytes that was announced. */
    public static function together(string $folder, int $parts, int $bytes, string $sha256, string $plain): bool
    {
        $files = app(RecordingFiles::class);
        $out = fopen($plain, 'wb');
        $hash = hash_init('sha256');
        $size = 0;
        try {
            for ($i = 0; $i < $parts; $i++) {
                $files->readPart($folder.'/'.$i.'.part', static function ($part) use ($out, $hash, &$size): void {
                    while (! feof($part)) {
                        $buffer = (string) fread($part, 1024 * 1024);
                        $size += strlen($buffer);
                        hash_update($hash, $buffer);
                        fwrite($out, $buffer);
                    }
                });
            }
        } finally {
            fclose($out);
        }

        return $size === $bytes && hash_equals($sha256, hash_final($hash));
    }

    /** The type a document is stored as, from its extension or the browser's type; null when the link takes no such file. */
    public static function documentType(string $name, ?string $browserType): ?string
    {
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $type = strtolower(trim((string) $browserType));

        return self::DOCUMENTS[$extension] ?? (in_array($type, self::DOCUMENTS, true) ? $type : null);
    }

    /**
     * What a document really is, from its first bytes: PDF, plain text, PNG, JPEG, WebP, or a ZIP named .docx (a Word
     * file, checked whole when it is complete). Null for anything else.
     */
    public static function sniffDocument(string $head, string $name): ?string
    {
        if ($head === '') {
            return null;
        }
        $type = ConsoleUploads::contentType($head);
        $word = self::DOCUMENTS['docx'];

        return match (true) {
            in_array($type, ['application/pdf', 'text/plain', 'image/png', 'image/jpeg', 'image/webp'], true) => $type,
            str_starts_with($head, "PK\x03\x04") && strtolower(pathinfo($name, PATHINFO_EXTENSION)) === 'docx'
                && in_array($type, ['application/zip', $word, 'application/octet-stream'], true) => $word,
            default => null,
        };
    }

    /**
     * A Word file is a ZIP with the document's body in `word/document.xml`: how many bytes that body unpacks to, or
     * null when the file is no Word file.
     */
    private static function wordBodySize(string $path): ?int
    {
        $zip = new ZipArchive;
        try {
            if ($zip->open($path, ZipArchive::RDONLY) !== true) {
                return null;
            }
            $size = ClientWorkspace::wordBodySize($zip);
            $zip->close();

            return $size;
        } catch (Throwable) {
            return null;
        }
    }

    /** The engine the project's or the default language routes to (the final transcript routes again when it starts). */
    public function providerFor(?Client $project): string
    {
        $language = LanguageChoice::normalize($project?->language) ?? LanguageChoice::normalize(app(SettingsRepository::class)->get('default_language'));

        return app(LanguageRouter::class)->final($language, SttUseCase::VoiceNote)->provider->value;
    }
}
