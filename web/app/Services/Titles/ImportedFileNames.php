<?php

declare(strict_types=1);

namespace App\Services\Titles;

use App\Models\CaptureSession;
use App\Services\ConsoleUploads;
use Illuminate\Support\Facades\DB;

/**
 * LIST-07 (contract 2.0.0-ah): `file_name` for recordings imported before it was kept. Only where that is safe: nobody
 * renamed the recording, the server did not title it, and its title is still the file's name: for a file sent through a
 * request link the request's own record of the name, for an import a title that looks like a name a phone, recorder or
 * meeting app gives a file (looksLikeFileName). Any other title is left alone and gets no `file_name`. The title itself
 * is never changed here; with `file_name` set it counts as nobody's (CaptureSession::titleNobodyChose), so the automatic
 * title replaces it as it does for new imports (AutoTitles, and `php artisan echoledger:backfill-titles` for recordings
 * whose transcript is already done: web/DEPLOY.md).
 */
final class ImportedFileNames
{
    /** A sound or video file's extension at the end of a title: the app sent the file's full name. */
    private const EXTENSION = '/\.(m4a|mp3|mp4|wav|ogg|oga|opus|aac|amr|3gp|3gpp|webm|flac|caf|mov|mkv|wma|aif|aiff)$/';

    /**
     * Names phones, recorders and meeting apps give a file, lower case, with `_` as spaces (the console and the apps
     * write them so), an optional " (1)" of a copy at the end.
     */
    private const PATTERNS = [
        // WhatsApp's saved files: "WhatsApp Video 2026-12-02 at 12.07.41 (1)", "WhatsApp Audio 2026-11-08 at 10.15.32 PM".
        '/^whatsapp (audio|video|ptt|voice note|voice message) \d{4}-\d{2}-\d{2} at \d{1,2}[.:]\d{2}[.:]\d{2}( ?[ap]\.?m\.?)?( \(\d+\))?$/',
        // WhatsApp's own folder: "PTT-20261108-WA0012", "AUD-20261108-WA0003", "VID-20261108-WA0001".
        '/^(ptt|aud|vid)-\d{8}-wa\d{2,}( \(\d+\))?$/',
        // Cameras, recorders and call recorders: "VID 20261102 123456", "Recording 20261102-1234", "audio 2026-12-01 10-11-12".
        '/^(vid|video|aud|audio|rec|record|recording|voice|voice memo|memo|call|call recording|screen recording|sound) ?\d{4}-?\d{2}-?\d{2}([ -]?\d{2}[.:-]?\d{2}([.:-]?\d{2})?)?( \(\d+\))?$/',
        // Zoom's: "GMT20261201-101112 Recording", "GMT20261201-101112 Recording 1920x1080", "audio1234567890".
        '/^gmt\d{8}-\d{6}( recording( \d+x\d+)?)?$/',
        '/^audio\d{6,}$/',
        // A date and time alone: "2026-12-02 12.07.41", "20261202 120741".
        '/^\d{4}-?\d{2}-?\d{2}[ t-]?\d{2}[.:-]?\d{2}([.:-]?\d{2})?( \(\d+\))?$/',
    ];

    /** Recordings read per database query. */
    private const CHUNK = 500;

    /** Whether [$title] looks like a file's name rather than words a person chose. */
    public static function looksLikeFileName(?string $title): bool
    {
        $title = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', str_replace('_', ' ', (string) $title))));
        if ($title === '' || mb_strlen($title) > 255) {
            return false;
        }
        if (preg_match(self::EXTENSION, $title) === 1) {
            return true;
        }
        foreach (self::PATTERNS as $pattern) {
            if (preg_match($pattern, $title) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Fills `file_name` where it is safe (see the class), or with [$dryRun] only counts. Returns how many recordings it
     * filled, or would fill. Rows are written directly: no model events, and `updated_at` moves so the apps read the
     * new value with their next sync.
     */
    public static function backfill(bool $dryRun = false): int
    {
        $filled = 0;
        // A request link's own record of each sent file's name, read once (the first file of a recording).
        $sent = DB::table('request_uploads')->join('recordings', 'recordings.id', '=', 'request_uploads.recording_id')
            ->join('capture_sessions', 'capture_sessions.id', '=', 'recordings.capture_session_id')
            ->where('capture_sessions.origin', CaptureSession::ORIGIN_REQUESTED)->whereNull('capture_sessions.file_name')
            ->orderBy('request_uploads.id')->get(['recordings.capture_session_id as session_id', 'request_uploads.name'])
            ->unique('session_id')->pluck('name', 'session_id')->all();
        $candidates = DB::table('capture_sessions')
            ->whereIn('origin', [CaptureSession::ORIGIN_IMPORTED, CaptureSession::ORIGIN_REQUESTED])
            ->whereNull('file_name')->whereNotNull('title')
            ->where('title_by_person', false)->where('title_auto', false)
            ->select(['id', 'origin', 'title']);
        foreach ($candidates->lazyById(self::CHUNK, 'id') as $row) {
            $name = self::nameOf((string) $row->origin, (string) $row->title, $sent[$row->id] ?? null);
            if ($name === null) {
                continue;
            }
            $filled++;
            if (! $dryRun) {
                DB::table('capture_sessions')->where('id', $row->id)->whereNull('file_name')->update(['file_name' => $name, 'updated_at' => now()]);
            }
        }

        return $filled;
    }

    /** The file name to keep for one recording ([$sent]: a request link's record of it), or null where it is not safe to say. */
    private static function nameOf(string $origin, string $title, ?string $sent): ?string
    {
        if ($origin === CaptureSession::ORIGIN_REQUESTED) {
            // Exact, while the title is still the one made of it.
            return is_string($sent) && ConsoleUploads::titleFromFileName($sent) === trim($title) ? ConsoleUploads::fileName($sent) : null;
        }
        $title = trim($title);

        return self::looksLikeFileName($title) ? mb_substr($title, 0, 255) : null;
    }
}
