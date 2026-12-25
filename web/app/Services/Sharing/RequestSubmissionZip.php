<?php

declare(strict_types=1);

namespace App\Services\Sharing;

use App\Exceptions\ApiError;
use App\Models\CaptureSession;
use App\Models\ClientFile;
use App\Models\Recording;
use App\Models\RequestSubmission;
use App\Models\RequestUpload;
use App\Services\Storage\RecordingFiles;
use App\Support\ZipWriter;
use Closure;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Normalizer;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * A submission as one ZIP (docs/API.md "Request messages", since 2.0.0-cc): `message.html` (the cleaned message in a
 * plain page), `message.txt`, and the originals in `voice-notes/`, `recordings/`, `screenshots/` and `files/`, in the
 * order they were sent. Parts taken out and audio in Trash or erased are left out. Names are a stranger's words: only a
 * safe name is used, and an entry never leaves its folder.
 */
final class RequestSubmissionZip
{
    /** The most the parts may add up to; more is `413 too_large`. */
    public const MAX_BYTES = 2 * 1024 * 1024 * 1024;

    /** How long one person's ZIP holds their turn at most (lock()): 2 GB over a slow line takes most of an hour. */
    public const LOCK_SECONDS = 60 * 60;

    /** How long a ZIP is sent at most, by the clock: it ends before its turn does, so one person never has two running. */
    private const SEND_SECONDS = self::LOCK_SECONDS - 60;

    /** Lists the parts whose originals could not be read, when there are any. */
    private const LEFT_OUT = 'not-included.txt';

    /** The `Retry-After` of a ZIP asked for while another of the same person's is being made. */
    public const BUSY_RETRY_SECONDS = 30;

    private const FOLDERS = ['voice_note' => 'voice-notes', 'recording' => 'recordings', 'screenshot' => 'screenshots'];

    /** Names Windows keeps for devices, with any extension: a file cannot be written under them. */
    private const DEVICE_NAMES = '/^(?:con|prn|aux|nul|conin\$|conout\$|com[0-9]|lpt[0-9]) *(?:\.|$)/i';

    public function __construct(private readonly RecordingFiles $files, private readonly RequestMessage $message) {}

    /**
     * [$userId]'s turn: one ZIP at a time for each person, as each holds a worker for as long as it is sent (the
     * controller answers `429 rate_limited` meanwhile).
     */
    public static function lock(int $userId): Lock
    {
        return Cache::lock('request-submission-zip:'.$userId, self::LOCK_SECONDS);
    }

    /**
     * [$submission]'s ZIP as the answer to its maker, sent as it is made, one at a time for each person: `429
     * rate_limited` while another of theirs is, `413 too_large` past MAX_BYTES. The turn is let go once the ZIP is sent,
     * refused, fails, or is never sent at all. A HEAD request ([$head]) sends no ZIP: it takes no turn, and no part is
     * looked up or cleaned for it, only their size.
     */
    public function download(RequestSubmission $submission, bool $head): StreamedResponse
    {
        $name = self::fileName($submission);
        $headers = ['Content-Type' => 'application/zip'];
        if ($head) {
            self::assertSize((int) RequestUpload::query()->where('request_submission_id', $submission->id)->whereNull('removed_at')->sum('size_bytes'));

            return response()->streamDownload(static fn () => null, $name, $headers);
        }
        // The turn comes first, so a ZIP asked for meanwhile is answered before any of the work.
        $turn = self::lock($submission->user_id);
        if (! $turn->get()) {
            throw new ApiError(429, 'rate_limited', 'A ZIP of yours is being made already. Try again once it is done.', [],
                ['Retry-After' => (string) self::BUSY_RETRY_SECONDS]);
        }
        // Only its owner lets a turn go, so letting go twice does nothing to the next one.
        $done = static fn () => $turn->release();
        app()->terminating($done);
        try {
            // Planned before anything is sent: a submission too large is refused, and its turn let go at once.
            $entries = $this->plan($submission);
        } catch (Throwable $e) {
            $done();

            throw $e;
        }
        // Kept running when the client leaves, so the writer notices, stops and lets the next one go.
        ignore_user_abort(true);

        return response()->streamDownload(function () use ($submission, $entries, $done): void {
            // An error PHP ends the run with skips what follows, but not this.
            register_shutdown_function($done);
            $until = hrtime(true) + self::SEND_SECONDS * 1_000_000_000;
            try {
                // The processor's time on Linux: the clock's is the writer's stop, below.
                @set_time_limit(600);
                $out = fopen('php://output', 'wb');
                if ($out !== false) {
                    $this->write($submission, $entries, $out, static fn (): bool => connection_aborted() === 1 || hrtime(true) > $until);
                    fclose($out);
                }
            } finally {
                $done();
            }
        }, $name, $headers);
    }

    /** The download's name: the sender's, made safe, and the day. */
    private static function fileName(RequestSubmission $submission): string
    {
        $sender = self::safe((string) $submission->sender_name);

        return ($sender === '' ? 'Submission' : $sender).' '.$submission->created_at->format('Y-m-d').'.zip';
    }

    private static function assertSize(int $bytes): void
    {
        if ($bytes > self::MAX_BYTES) {
            throw new ApiError(413, 'too_large', 'This submission is too large to download as one ZIP.');
        }
    }

    /**
     * The ZIP's entries: each a name in the ZIP and its words, or where its original is.
     *
     * @return list<array{name: string, text?: string, recording?: Recording, path?: string, key?: string, bytes?: int}>
     */
    public function plan(RequestSubmission $submission): array
    {
        $entries = [];
        if ($submission->message_text !== null && $submission->message_removed_at === null) {
            // A page opened from the disk: nothing in it may load or run anything.
            $entries[] = ['name' => 'message.html', 'text' => '<!DOCTYPE html><html><head><meta charset="utf-8">'
                .'<meta http-equiv="Content-Security-Policy" content="default-src \'none\'"><title>Message</title></head><body>'
                .$this->cleanMessage((string) $submission->message_html, $submission->message_text)."</body></html>\n"];
            $entries[] = ['name' => 'message.txt', 'text' => $submission->message_text];
        }
        $bytes = 0;
        $taken = [];
        $voice = 0;
        foreach (RequestUpload::query()->where('request_submission_id', $submission->id)->orderBy('created_at')->orderBy('id')->get() as $upload) {
            $kind = $upload->part ?? $upload->kind;
            $voice += $kind === 'voice_note' ? 1 : 0;
            $source = $upload->removed_at === null ? $this->source($submission, $upload) : null;
            if ($source === null) {
                continue;
            }
            self::assertSize($bytes += max($upload->size_bytes, $source['bytes']));
            $name = $kind === 'voice_note' ? 'Voice note '.$voice.self::extension($upload->name) : $upload->name;
            $entries[] = ['name' => self::entry(self::FOLDERS[$kind] ?? 'files', $name, $taken), ...$source];
        }

        return $entries;
    }

    /**
     * Writes the ZIP of [$entries] (plan()) to [$out] as it is made: each original decrypted one frame at a time straight into it, read
     * twice from one copy (once for the size and check sum its header needs, once into the ZIP), so no decrypted copy
     * of a stranger's file is ever on the disk. Stops once the download does (the caller keeps running when the client
     * leaves). [$gone]: whether to stop (ZipWriter's default: the client's connection went away). An original that
     * cannot be read is left out and named in not-included.txt; the rest of the ZIP is whole.
     *
     * @param  list<array{name: string, text?: string, recording?: Recording, path?: string, key?: string, bytes?: int}>  $entries
     * @param  resource  $out
     */
    public function write(RequestSubmission $submission, array $entries, $out, ?Closure $gone = null): void
    {
        $zip = new ZipWriter($out, $submission->created_at, $gone);
        $leftOut = [];
        foreach ($entries as $entry) {
            if ($zip->stopped()) {
                return;
            }
            if (isset($entry['text'])) {
                $zip->addString($entry['name'], $entry['text']);

                continue;
            }
            $recording = $entry['recording'] ?? null;
            [$stored, $aad] = $recording instanceof Recording
                ? [(string) $recording->stored_path, $recording->fileRecordingId()]
                : [(string) ($entry['path'] ?? ''), (string) ($entry['key'] ?? '')];
            $begun = false;
            try {
                $this->files->readDecrypted($stored, $aad, static function (callable $decrypt) use ($zip, $entry, &$begun): void {
                    $sum = hash_init('crc32b');
                    $size = $decrypt(static function (string $piece) use ($sum): void {
                        hash_update($sum, $piece);
                    });
                    $begun = true;
                    $zip->addPieces($entry['name'], (int) hexdec(hash_final($sum)), $size, static function (Closure $send) use ($decrypt): void {
                        $decrypt($send);
                    });
                });
            } catch (Throwable $e) {
                // Read whole once before any of it is written, so one that cannot be read leaves nothing behind.
                if ($begun) {
                    throw $e;
                }
                report($e);
                $leftOut[] = $entry['name'];
            }
        }
        if ($leftOut !== [] && ! $zip->stopped()) {
            $zip->addString(self::LEFT_OUT, "These files could not be read, so they are not in this ZIP:\n".implode("\n", $leftOut)."\n");
        }
        if (! $zip->stopped()) {
            $zip->finish();
        }
    }

    /**
     * The message as the console shows it (Livewire Submissions): its stored HTML cleaned again (RequestMessage::shown),
     * so nothing past the allow-list ever reaches the page, or its plain-text copy, escaped, should it be too large to
     * clean again.
     */
    private function cleanMessage(string $html, string $text): string
    {
        try {
            return $this->message->shown($html);
        } catch (Throwable) {
            return nl2br(e($text), false);
        }
    }

    /**
     * Where an upload's original is now: its recording (not in Trash, its audio kept), its project file, or the copy the
     * submission keeps; null when it is gone. Only what is the submission's own maker's, in its workspace.
     *
     * @return array{recording: Recording, bytes: int}|array{path: string, key: string, bytes: int}|null
     */
    private function source(RequestSubmission $submission, RequestUpload $upload): ?array
    {
        if ($upload->recording_id !== null) {
            $recording = Recording::query()->withoutGlobalScopes()->find($upload->recording_id);
            if (! $recording instanceof Recording || ! $recording->isReady()) {
                return null;
            }
            // A recording in Trash is not found here.
            $session = CaptureSession::acrossPeople()->where('user_id', $submission->user_id)->where('workspace_id', $submission->workspace_id)
                ->find($recording->capture_session_id);

            return $session instanceof CaptureSession && $session->audio_deleted_at === null
                ? ['recording' => $recording, 'bytes' => (int) $recording->stored_size_bytes] : null;
        }
        if ($upload->client_file_id !== null) {
            $file = ClientFile::query()->withoutGlobalScopes()->where('user_id', $submission->user_id)->where('workspace_id', $submission->workspace_id)
                ->find($upload->client_file_id);

            return $file instanceof ClientFile && $file->path !== null ? ['path' => $file->path, 'key' => $file->id, 'bytes' => $file->size_bytes] : null;
        }

        return $upload->path !== null ? ['path' => $upload->path, 'key' => $upload->sealedFor(), 'bytes' => $upload->size_bytes] : null;
    }

    /**
     * [$name] in [$folder], made safe and not taken there yet ("name (2).pdf" when it is).
     *
     * @param  array<string, true>  $taken
     */
    private static function entry(string $folder, string $name, array &$taken): string
    {
        $name = self::safe($name);
        $name = in_array($name, ['', '.', '..'], true) ? 'file' : $name;
        $name = preg_match(self::DEVICE_NAMES, $name) === 1 ? '_'.$name : $name;
        $extension = self::extension($name);
        $stem = $extension === '' ? $name : mb_substr($name, 0, -mb_strlen($extension));
        for ($n = 1, $try = $name; isset($taken[mb_strtolower($folder.'/'.$try)]); $n++) {
            $try = $stem.' ('.($n + 1).')'.$extension;
        }
        $taken[mb_strtolower($folder.'/'.$try)] = true;

        return $folder.'/'.$try;
    }

    /**
     * A stranger's name made safe: letters and signs in their plain forms (a full-width slash is a slash, and two ways to
     * write one letter are one name, as macOS and Windows read them), no slashes, control or direction characters, none of the characters Windows refuses
     * in a name (<>:"|?*), one space at a time, no dots or spaces at either end (no hidden file, no "." or "..", nothing
     * Windows would cut off), at most 100 characters (its extension kept).
     */
    private static function safe(string $name): string
    {
        $name = (string) Normalizer::normalize(mb_scrub($name, 'UTF-8'), Normalizer::FORM_KC);
        $name = (string) preg_replace(['/[\/\\\\\p{C}]+/u', '/[<>:"|?*]+/u', '/[\s\p{Z}]+/u'], [' ', '', ' '], $name);
        // Spaces and dots stripped together, in any mix (". .." as well): what is left starts and ends with neither.
        $name = trim($name, ' .');
        if (mb_strlen($name) <= 100) {
            return $name;
        }
        $extension = self::extension($name);

        return rtrim(mb_substr($name, 0, 100 - mb_strlen($extension)), ' .').$extension;
    }

    /** [$name]'s extension with its dot (at most 10 letters or digits), or ''. */
    private static function extension(string $name): string
    {
        return preg_match('/\.[0-9A-Za-z]{1,10}$/', $name, $m) === 1 ? $m[0] : '';
    }
}
