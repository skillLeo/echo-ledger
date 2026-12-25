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

    /** How long one person's ZIP holds their turn at most, should its run end without letting go (lock()). */
    public const LOCK_SECONDS = 15 * 60;

    /** The `Retry-After` of a ZIP asked for while another of the same person's is being made. */
    public const BUSY_RETRY_SECONDS = 30;

    private const FOLDERS = ['voice_note' => 'voice-notes', 'recording' => 'recordings', 'screenshot' => 'screenshots'];

    /** Names Windows keeps for devices, with any extension: a file cannot be written under them. */
    private const DEVICE_NAMES = '/^(?:con|prn|aux|nul|com[0-9]|lpt[0-9])(?:\.|$)/i';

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
     * The download's name and its entries: each a name in the ZIP and its words, or where its original is.
     *
     * @return array{name: string, entries: list<array{name: string, text?: string, recording?: Recording, path?: string, key?: string}>}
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
            $source = $upload->removed_at === null ? $this->source($upload) : null;
            if ($source === null) {
                continue;
            }
            $bytes += $upload->size_bytes;
            if ($bytes > self::MAX_BYTES) {
                throw new ApiError(413, 'too_large', 'This submission is too large to download as one ZIP.');
            }
            $name = $kind === 'voice_note' ? 'Voice note '.$voice.self::extension($upload->name) : $upload->name;
            $entries[] = ['name' => self::entry(self::FOLDERS[$kind] ?? 'files', $name, $taken), ...$source];
        }
        $sender = self::safe((string) $submission->sender_name);

        return ['name' => ($sender === '' ? 'Submission' : $sender).' '.$submission->created_at->format('Y-m-d').'.zip', 'entries' => $entries];
    }

    /**
     * Writes [$plan]'s ZIP to [$out] as it is made: each original decrypted one frame at a time straight into it, read
     * twice from one copy (once for the size and check sum its header needs, once into the ZIP), so no decrypted copy
     * of a stranger's file is ever on the disk. Stops once the download does (the caller keeps running when the client
     * leaves). [$gone]: whether the other end went away (ZipWriter's default: the client's connection).
     *
     * @param  array{name: string, entries: list<array{name: string, text?: string, recording?: Recording, path?: string, key?: string}>}  $plan
     * @param  resource  $out
     */
    public function write(RequestSubmission $submission, array $plan, $out, ?Closure $gone = null): void
    {
        $zip = new ZipWriter($out, $submission->created_at, $gone);
        foreach ($plan['entries'] as $entry) {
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
            $this->files->readDecrypted($stored, $aad, static function (callable $decrypt) use ($zip, $entry): void {
                $sum = hash_init('crc32b');
                $size = $decrypt(static function (string $piece) use ($sum): void {
                    hash_update($sum, $piece);
                });
                $zip->addPieces($entry['name'], (int) hexdec(hash_final($sum)), $size, static function (Closure $send) use ($decrypt): void {
                    $decrypt($send);
                });
            });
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
     * submission keeps; null when it is gone.
     *
     * @return array{recording: Recording}|array{path: string, key: string}|null
     */
    private function source(RequestUpload $upload): ?array
    {
        if ($upload->recording_id !== null) {
            $recording = Recording::query()->withoutGlobalScopes()->find($upload->recording_id);
            if (! $recording instanceof Recording || ! $recording->isReady()) {
                return null;
            }
            // A recording in Trash is not found here.
            $session = CaptureSession::acrossPeople()->find($recording->capture_session_id);

            return $session instanceof CaptureSession && $session->audio_deleted_at === null ? ['recording' => $recording] : null;
        }
        if ($upload->client_file_id !== null) {
            $file = ClientFile::query()->withoutGlobalScopes()->find($upload->client_file_id);

            return $file instanceof ClientFile && $file->path !== null ? ['path' => $file->path, 'key' => $file->id] : null;
        }

        return $upload->path !== null ? ['path' => $upload->path, 'key' => $upload->id] : null;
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
     * A stranger's name made safe: no slashes, control or direction characters, none of the characters Windows refuses
     * in a name (<>:"|?*), one space at a time, no dots or spaces at either end (no hidden file, no "." or "..", nothing
     * Windows would cut off), at most 100 characters (its extension kept).
     */
    private static function safe(string $name): string
    {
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
