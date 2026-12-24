<?php

declare(strict_types=1);

namespace App\Services\Sharing;

use App\Exceptions\ApiError;
use App\Models\CaptureSession;
use App\Models\ClientFile;
use App\Models\Recording;
use App\Models\RequestSubmission;
use App\Models\RequestUpload;
use App\Services\ChunkedUploadService;
use App\Services\Storage\RecordingFiles;
use App\Support\ZipWriter;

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

    private const FOLDERS = ['voice_note' => 'voice-notes', 'recording' => 'recordings', 'screenshot' => 'screenshots'];

    public function __construct(private readonly RecordingFiles $files, private readonly ChunkedUploadService $uploads) {}

    /**
     * The download's name and its entries: each a name in the ZIP and its words, or where its original is.
     *
     * @return array{name: string, entries: list<array{name: string, text?: string, recording?: Recording, path?: string, key?: string}>}
     */
    public function plan(RequestSubmission $submission): array
    {
        $entries = [];
        if ($submission->message_text !== null && $submission->message_removed_at === null) {
            $entries[] = ['name' => 'message.html', 'text' => '<!DOCTYPE html><html><head><meta charset="utf-8"><title>Message</title></head><body>'
                .(string) $submission->message_html."</body></html>\n"];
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
     * Writes [$plan]'s ZIP to [$out] as it is made: each original decrypted on its own, and gone once it is in.
     *
     * @param  array{name: string, entries: list<array{name: string, text?: string, recording?: Recording, path?: string, key?: string}>}  $plan
     * @param  resource  $out
     */
    public function write(RequestSubmission $submission, array $plan, $out): void
    {
        $zip = new ZipWriter($out, $submission->created_at ?? now());
        foreach ($plan['entries'] as $entry) {
            if (isset($entry['text'])) {
                $zip->addString($entry['name'], $entry['text']);

                continue;
            }
            $plain = null;
            try {
                if (isset($entry['recording'])) {
                    $plain = $this->uploads->decryptToTemp($entry['recording']);
                } else {
                    $plain = RecordingFiles::tempPath('request-zip');
                    $this->files->decryptToFile((string) ($entry['path'] ?? ''), $plain, (string) ($entry['key'] ?? ''));
                }
                $zip->addFile($entry['name'], $plain);
            } finally {
                if ($plain !== null) {
                    @unlink($plain);
                }
            }
        }
        $zip->finish();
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
        $name = $name === '' ? 'file' : $name;
        $extension = self::extension($name);
        $stem = $extension === '' ? $name : mb_substr($name, 0, -mb_strlen($extension));
        for ($n = 1, $try = $name; isset($taken[mb_strtolower($folder.'/'.$try)]); $n++) {
            $try = $stem.' ('.($n + 1).')'.$extension;
        }
        $taken[mb_strtolower($folder.'/'.$try)] = true;

        return $folder.'/'.$try;
    }

    /**
     * A stranger's name made safe: no slashes, control or direction characters, one space at a time, no leading dots, at
     * most 100 characters (its extension kept).
     */
    private static function safe(string $name): string
    {
        $name = trim(ltrim(trim((string) preg_replace(['/[\/\\\\\p{C}]+/u', '/\s+/u'], ' ', $name)), '.'));
        if (mb_strlen($name) <= 100) {
            return $name;
        }
        $extension = self::extension($name);

        return rtrim(mb_substr($name, 0, 100 - mb_strlen($extension))).$extension;
    }

    /** [$name]'s extension with its dot (at most 10 letters or digits), or ''. */
    private static function extension(string $name): string
    {
        return preg_match('/\.[0-9A-Za-z]{1,10}$/', $name, $m) === 1 ? $m[0] : '';
    }
}
