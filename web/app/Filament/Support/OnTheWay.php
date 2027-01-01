<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Enums\SessionStatus;
use App\Enums\SourceDevice;
use App\Enums\TranscriptErrorCode;
use App\Enums\TranscriptStatus;
use App\Enums\UploadStatus;
use App\Filament\Resources\CaptureSessions\CaptureSessionResource;
use App\Filament\Resources\CaptureSessions\Tables\CaptureSessionsTable;
use App\Http\Resources\TranscriptResource;
use App\Models\CaptureSession;
use App\Models\Recording;
use App\Models\Transcript;
use App\Services\ConsoleUploads;
use App\Services\Library\LibraryFacets;
use App\Services\SettingsRepository;
use App\Services\Usage\UsagePeriod;
use App\Services\Views\TranscriptViews;
use App\Services\Workspaces\CurrentWorkspace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * A recording on its way, from the upload to the finished text, as the new Library and the recording page say it: in the
 * computer app's words, with the numbers the server has and none it doesn't have. Files uploaded in a browser stand
 * together in the Library's group Importing until they are ready (importing()); the browser draws the group, as it alone
 * knows the files it holds (filament.v2.importing). When one will be ready is worked out there too, by the same rules as
 * the computer app (resources/js/on-the-way-core.cjs), from what the person's newest recordings needed (took()).
 */
final class OnTheWay
{
    /** A file that became ready, or could not be transcribed, is told for so long, so an open Library sees where it went. */
    private const ENDED_SECONDS = 120;

    /** At most so many files stand in the group (one person's unfinished uploads are capped far below). */
    private const MOST = 300;

    /** Of so many of the newest recordings, a few say what one takes: those nearest to an hour. */
    private const NEWEST = 30;

    private const ASKED = 4;

    /** Of a shorter sound nearly all is waiting. */
    private const SHORTEST_MS = 10_000;

    /** One that took longer waited for something (its engine, the night): that says nothing of the next one. */
    private const LONGEST_SECONDS = 3600;

    /**
     * Where [$session] is on its way, or null when it is not: its step (upload, words, views), how far it is in percent
     * where the server knows it, one line of words (and a shorter one for a phone, where the ring alone says the share), and the numbers the browser works the time left out of: the share done
     * (0 to 1), the server's own seconds left, how long the step has run, the minutes of sound, and whether its language
     * needs no view.
     *
     * @return array{step: string, percent: int|null, line: string, short: string|null, done: float, left: int|null, ran: int, sound: float|null, plain: bool}|null
     */
    public static function of(CaptureSession $session): ?array
    {
        if (! CaptureSessionsTable::isMoving($session)) {
            return null;
        }
        $progress = RecordingProgress::for($session);
        if ($progress === null) {
            return null;
        }
        $final = $session->relationLoaded('finalTranscript') ? $session->finalTranscript : $session->finalTranscript()->first();
        $step = ['step' => 'upload', 'percent' => null, 'line' => '', 'short' => null, 'done' => 0.0, 'left' => null, 'ran' => 0,
            'sound' => $session->duration_ms !== null && $session->duration_ms > 0 ? round($session->duration_ms / 60_000, 3) : null,
            // Without a view to be made the Improve step names none.
            'plain' => $progress['steps'][2]['detail'] === null];
        if ($progress['active'] === RecordingProgress::UPLOAD) {
            $percent = $progress['steps'][0]['percent'];

            // From another device: until its first part is here it only waits.
            return [...$step, 'percent' => $percent > 0 ? $percent : null, 'line' => $percent > 0 ? __('Uploading… :percent%', ['percent' => $percent]) : __('Waiting to upload')];
        }
        if ($progress['active'] === RecordingProgress::TRANSCRIBE) {
            $parts = TranscriptResource::progress($final, (int) $session->duration_ms);
            $many = $parts !== null && $parts['total'] > 1;
            $began = $final === null ? null : ($final->getAttribute('attempt_started_at') ?? $final->getAttribute('submitted_at') ?? $final->getAttribute('created_at'));

            return [...$step, 'step' => 'words', 'percent' => $progress['steps'][1]['percent'], 'short' => $many ? __('Transcribing…') : null,
                'line' => $many ? __('Transcribing… part :n of :total', ['n' => min($parts['total'], $parts['done'] + 1), 'total' => $parts['total']]) : __('Transcribing…'),
                'done' => $many ? round($parts['done'] / $parts['total'], 3) : 0.0, 'left' => $parts['eta_seconds'] ?? null, 'ran' => self::since($began)];
        }
        $conversion = RecordingProgress::conversion($session);
        $views = $final?->meta['views'] ?? null;

        return [...$step, 'step' => 'views', 'percent' => $conversion['percent'] ?? null, 'line' => $conversion['label'] ?? $progress['summary'], 'short' => __('Improving…'),
            'done' => ($conversion['percent'] ?? 0) / 100, 'ran' => self::since(is_array($views) ? ($views['started_at'] ?? null) : $final?->completed_at)];
    }

    private static function since(mixed $at): int
    {
        return $at === null ? 0 : (int) max(0, Carbon::parse($at)->diffInSeconds(now()));
    }

    /** Whether a file is a film, by its name, as the browser says it of a file it does not hold (on-the-way-core.cjs isFilm). */
    public static function isFilm(?string $fileName): bool
    {
        return preg_match('/\.(mp4|m4v|mov)$/i', (string) $fileName) === 1 || preg_match('/^(whatsapp video|vid[-_])/i', (string) $fileName) === 1;
    }

    /** The name a file came with, as its title was made of it (without its ending, underscores as spaces). */
    public static function nameOf(CaptureSession $session): string
    {
        return blank($session->file_name) ? $session->displayTitle() : ConsoleUploads::titleFromFileName((string) $session->file_name);
    }

    /** Whether what stands as a recording's title is its file's name: that one is shortened in its middle (halves). */
    public static function isFileName(CaptureSession $session): bool
    {
        return $session->origin === CaptureSession::ORIGIN_IMPORTED && filled($session->file_name) && $session->displayTitle() === self::nameOf($session);
    }

    /**
     * A file's name in two parts, of which only the first gets shorter: its end tells it from the next one ("09.14.22 (1)").
     * Cut at the last space that leaves 5 to 12 letters; without one only between plain letters and digits, as Urdu letters
     * are joined. A short name stays one (the browser's rows: on-the-way-core.cjs halves).
     *
     * @return array{0: string, 1: string}
     */
    public static function halves(string $name): array
    {
        $all = mb_str_split($name);
        $length = count($all);
        if ($length <= 24) {
            return [$name, ''];
        }
        $cut = 0;
        for ($i = $length - 13; $i <= $length - 6; $i++) {
            if ($all[$i] === ' ') {
                $cut = $i + 1;
            }
        }
        if ($cut === 0 && preg_match('/^[\w.()-]{2}$/', $all[$length - 11].$all[$length - 10]) === 1) {
            $cut = $length - 10;
        }

        return $cut === 0 ? [$name, ''] : [implode('', array_slice($all, 0, $cut)), implode('', array_slice($all, $cut))];
    }

    /**
     * "from WhatsApp Video 2027-01-01 at 09.14.22": the file an imported recording came from, while it has a title of its
     * own by now and this person has not opened it, so whoever looks for the file still finds it. Null for any other.
     * In three parts (the words before the name, the name, the words after it): only the name gets shorter where there is
     * no room, and a name in Latin letters doesn't turn an Urdu line round (filament.v2.row-line).
     *
     * @return array{0: string, 1: string, 2: string}|null
     */
    public static function from(CaptureSession $session, bool $unread): ?array
    {
        if (! $unread || $session->origin !== CaptureSession::ORIGIN_IMPORTED || blank($session->file_name) || $session->titleSource() !== 'auto' || $session->titleNobodyChose()) {
            return null;
        }

        [$before, $after] = [...explode(':name', __('from :name'), 2), ''];

        return [$before, self::nameOf($session), $after];
    }

    /**
     * This person's files uploaded in a browser that are not ready yet, in the order they were added, and those that ended
     * a moment ago. Not ready are also uploads that stopped: what is here of them stays at least a week, and goes on when
     * the same file is chosen again.
     *
     * @return array{items: list<array<string, mixed>>, ended: list<array<string, mixed>>, asks: list<string>, took: list<array{sound: float, words: float, views: float}>}
     */
    public static function importing(int $workspaceId, int $userId): array
    {
        $sessions = self::uploadedInABrowser(CaptureSession::query()->where('workspace_id', $workspaceId)->ofPerson())
            ->where(fn (Builder $q): Builder => $q->whereIn('status', [SessionStatus::Uploading->value, SessionStatus::Processing->value])
                ->orWhere(fn (Builder $ended): Builder => $ended->where('capture_sessions.created_at', '>=', now()->subDay())
                    ->whereHas('finalTranscript', fn (Builder $final): Builder => $final->where('updated_at', '>=', now()->subMinutes(30)))))
            // What a row of the Library reads of a transcript, never its lines.
            ->with(['finalTranscript' => fn ($final) => CaptureSessionsTable::rowTranscriptColumns($final), 'recordings', 'client'])
            ->orderBy('id')->limit(self::MOST)->get();
        $marks = self::marks($workspaceId, $userId);
        $items = [];
        $ended = [];
        foreach ($sessions as $session) {
            if ($session->status === SessionStatus::Uploading || CaptureSessionsTable::isMoving($session)) {
                $items[] = self::item($session, $marks);
            } elseif ($session->finalTranscript?->updated_at?->gte(now()->subSeconds(self::ENDED_SECONDS)) === true) {
                $ended[] = self::end($session);
            }
        }

        return ['items' => $items, 'ended' => $ended, 'asks' => self::asks($items), 'took' => $items === [] ? [] : self::took($workspaceId, $userId)];
    }

    /**
     * The uploads of which the server can't know whether a browser still sends them: the page asks its own browser.
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<string>
     */
    private static function asks(array $items): array
    {
        return array_column(array_filter($items, fn (array $i): bool => ($i['step'] ?? null) === 'upload' && ! $i['there'] && ! $i['stopped']), 'id');
    }

    /** The Library's counts and lists as the website has them (LibraryFacets::withUploads). */
    public static function facets(): LibraryFacets
    {
        $facets = app(LibraryFacets::class);
        if (! ConsoleV2::library()) {
            return $facets;
        }
        [$workspaceId, $userId] = [(int) CurrentWorkspace::id(), (int) CurrentWorkspace::userId()];
        $stopped = [];
        $unready = [];
        $marks = null;
        foreach (self::uploadedInABrowser(CaptureSession::query()->where('workspace_id', $workspaceId)->ofPerson())
            ->whereIn('status', [SessionStatus::Uploading->value, SessionStatus::Processing->value])->with('recordings')->orderBy('id')->limit(self::MOST)->get(['id', 'status']) as $session) {
            $unready[] = (string) $session->id;
            $recording = $session->recordings->first();
            if ($session->status === SessionStatus::Uploading && $recording instanceof Recording && self::hasStopped($recording, $marks ??= self::marks($workspaceId, $userId))) {
                $stopped[] = (string) $session->id;
            }
        }

        return $facets->withUploads($stopped, $unready);
    }

    /** Whether a file this person uploaded in a browser is on its way now. */
    public static function any(): bool
    {
        return self::uploadedInABrowser(CaptureSession::query()->where('workspace_id', (int) CurrentWorkspace::id())->ofPerson())
            ->whereIn('status', [SessionStatus::Uploading->value, SessionStatus::Processing->value])->exists();
    }

    /**
     * Whether an upload needs the person: it arrived damaged, a page of its browser said that no tab sends it any more, or
     * nothing new came for ten minutes.
     *
     * @param  array<string, string>  $marks
     */
    private static function hasStopped(Recording $recording, array $marks): bool
    {
        return match ($recording->upload_status) {
            UploadStatus::Failed => true,
            UploadStatus::Assembling => false,
            default => self::since($recording->updated_at) >= self::QUIET_SECONDS || ($marks[(string) $recording->id] ?? null) === (string) $recording->updated_at,
        };
    }

    /**
     * A page of the person's browser says that no tab sends these any more (HearsStoppedUploads). Kept as long as nothing
     * new comes, and no longer than the ten minutes after which the server says it by itself.
     *
     * @param  list<string>  $ids
     */
    public static function stopped(int $workspaceId, int $userId, array $ids): void
    {
        $marks = self::marks($workspaceId, $userId);
        foreach (self::uploadedInABrowser(CaptureSession::query()->where('workspace_id', $workspaceId)->ofPerson())
            ->where('status', SessionStatus::Uploading->value)->whereKey(array_slice($ids, 0, self::MOST))->with('recordings')->get(['id', 'status']) as $session) {
            $recording = $session->recordings->first();
            if ($recording instanceof Recording) {
                $marks[(string) $recording->id] = (string) $recording->updated_at;
            }
        }
        Cache::put(self::marksKey($workspaceId, $userId), $marks, self::QUIET_SECONDS);
    }

    /** @return array<string, string> the uploads a page said stopped, each with the time of its last part then */
    private static function marks(int $workspaceId, int $userId): array
    {
        $marks = Cache::get(self::marksKey($workspaceId, $userId));

        return is_array($marks) ? $marks : [];
    }

    private static function marksKey(int $workspaceId, int $userId): string
    {
        return 'on-the-way-stopped:'.$workspaceId.':'.$userId;
    }

    /**
     * For the Upload page, which has no list: the person's uploads that are not finished, so one that stopped can go on from
     * there, and what a recording takes.
     *
     * @return array{items: null, unfinished: list<array<string, mixed>>, asks: list<string>, took: list<array{sound: float, words: float, views: float}>}
     */
    public static function unfinished(int $workspaceId, int $userId): array
    {
        $sessions = self::uploadedInABrowser(CaptureSession::query()->where('workspace_id', $workspaceId)->ofPerson())
            ->where('status', SessionStatus::Uploading->value)->with('recordings')->orderBy('id')->limit(self::MOST)->get();

        $marks = self::marks($workspaceId, $userId);
        $items = array_values($sessions->map(fn (CaptureSession $session): array => self::item($session, $marks))->all());

        return ['items' => null, 'unfinished' => $items, 'asks' => self::asks($items), 'took' => self::took($workspaceId, $userId)];
    }

    /**
     * @param  Builder<CaptureSession>  $sessions
     * @return Builder<CaptureSession>
     */
    private static function uploadedInABrowser(Builder $sessions): Builder
    {
        return $sessions->where('source_device', SourceDevice::Web->value)->whereNull('device_id')->where('origin', CaptureSession::ORIGIN_IMPORTED);
    }

    /**
     * @param  array<string, string>  $marks
     * @return array<string, mixed>
     */
    private static function item(CaptureSession $session, array $marks): array
    {
        $upload = $session->status === SessionStatus::Uploading;
        $recording = $session->recordings->first();
        $item = [
            'id' => (string) $session->id,
            // A name the person gave it stands there at once; until it is ready the server's own title does not.
            'name' => $session->titleIsOwn() ? $session->displayTitle() : self::nameOf($session),
            'film' => self::isFilm($session->file_name),
            'url' => CaptureSessionResource::getUrl('view', ['record' => $session->id]),
            // Something of it still changes by itself: the page asks for it (ListCaptureSessions::v2Poll).
            'moving' => CaptureSessionsTable::isMoving($session),
            // What the row's right-click menu and a drag need, as a row of the list has it (filament.v2.library-row).
            'project' => $session->client_id !== null ? (string) $session->client_id : '',
        ];
        if (! $upload) {
            return [...$item, ...(self::of($session) ?? [])];
        }
        $percent = $recording instanceof Recording ? self::received($recording) : 0;

        return [...$item, 'step' => 'upload', 'percent' => $percent, 'sound' => $session->duration_ms !== null ? round($session->duration_ms / 60_000, 3) : null,
            // Its hash, said when it began: a file chosen again is the same only when its own is (on-the-way-core.cjs restOf).
            'recording' => $recording?->id, 'sha' => $recording?->sha256, 'size' => $recording?->declared_size_bytes, 'file' => $session->file_name, 'language' => $session->language,
            // All of it is here and is put together; else how long nothing new came.
            'there' => $recording?->upload_status === UploadStatus::Assembling, 'quiet' => self::since($recording?->updated_at),
            'stopped' => $recording instanceof Recording && self::hasStopped($recording, $marks)];
    }

    /** After so long without a new part an upload is taken as stopped (on-the-way-core.cjs QUIET_S). */
    private const QUIET_SECONDS = 600;

    /**
     * An upload from a browser that is not finished: how far it is in percent, how long nothing new came, and whether that
     * is long enough to say it stopped; null for any other recording.
     *
     * @return array{percent: int, quiet: int, stopped: bool}|null
     */
    public static function uploadInABrowser(CaptureSession $session): ?array
    {
        if ($session->status !== SessionStatus::Uploading || $session->source_device !== SourceDevice::Web || $session->device_id !== null || $session->origin !== CaptureSession::ORIGIN_IMPORTED) {
            return null;
        }
        $recording = $session->recordings()->first();
        if (! $recording instanceof Recording || $recording->upload_status === UploadStatus::Assembling) {
            return null;
        }

        return ['percent' => self::received($recording), 'quiet' => self::since($recording->updated_at),
            'stopped' => self::hasStopped($recording, self::marks((int) $session->workspace_id, (int) $session->user_id))];
    }

    private static function received(Recording $recording): int
    {
        if ($recording->declared_size_bytes <= 0 || $recording->upload_status === UploadStatus::Failed) {
            return 0;
        }

        return min(99, (int) floor(count($recording->received_chunks ?? []) * max(1, $recording->chunk_size_bytes) * 100 / $recording->declared_size_bytes));
    }

    /** @return array<string, mixed> */
    private static function end(CaptureSession $session): array
    {
        $ready = $session->status !== SessionStatus::Failed && $session->finalTranscript?->status === TranscriptStatus::Completed;

        return ['id' => (string) $session->id, 'ready' => $ready, 'name' => $session->displayTitle(), 'film' => self::isFilm($session->file_name),
            'from' => $ready ? self::from($session, true) : null, 'line' => $ready ? (string) V2RecordingRow::snippet($session) : ''];
    }

    /**
     * What this person's newest recordings really needed: for each, its minutes of sound, the seconds until its words were
     * there, and from then until its view was written (0: it needed none). Numbers only, asked once a day.
     *
     * @return list<array{sound: float, words: float, views: float}>
     */
    public static function took(int $workspaceId, int $userId): array
    {
        $key = 'on-the-way-took:'.$workspaceId.':'.$userId;
        $kept = Cache::get($key);
        if (is_array($kept)) {
            return $kept;
        }
        $took = CaptureSession::query()->where('workspace_id', $workspaceId)->ofPerson()->where('status', SessionStatus::Completed->value)
            ->where('duration_ms', '>=', self::SHORTEST_MS)
            ->with(['finalTranscript' => fn ($final) => $final->select(['id', 'capture_session_id', 'kind', 'status', 'language', 'attempt_started_at', 'submitted_at', 'completed_at', 'edited_at'])
                ->selectRaw("CASE WHEN JSON_VALID(meta) THEN JSON_EXTRACT(meta, '$.views.status') END AS views_status_head")
                ->selectRaw("CASE WHEN JSON_VALID(meta) THEN JSON_EXTRACT(meta, '$.views.made_at') END AS views_made_at_head")])
            ->latest('started_at')->limit(self::NEWEST)->get(['id', 'duration_ms', 'started_at'])
            ->map(fn (CaptureSession $s): ?array => self::tookOf((int) $s->duration_ms, $s->finalTranscript))->filter()
            ->sortByDesc(fn (array $t): float => min($t['sound'], 3600 / $t['sound']))->take(self::ASKED)->values()->all();
        // With nothing to learn from yet, the next recording may be the first.
        Cache::put($key, $took, $took === [] ? now()->addMinutes(5) : now()->addDay());

        return $took;
    }

    /** @return array{sound: float, words: float, views: float}|null */
    private static function tookOf(int $ms, ?Transcript $final): ?array
    {
        // One edited since was written anew, which says nothing of the next one.
        if ($final === null || $final->status !== TranscriptStatus::Completed) {
            return null;
        }
        $began = $final->attempt_started_at ?? $final->submitted_at;
        if ($began === null || $final->completed_at === null || $final->edited_at !== null) {
            return null;
        }
        $words = (float) $began->diffInSeconds($final->completed_at);
        if ($words <= 0 || $words > self::LONGEST_SECONDS) {
            return null;
        }
        $made = trim((string) $final->getAttribute('views_made_at_head'), '"');
        $status = trim((string) $final->getAttribute('views_status_head'), '"');
        $view = $status === 'ready' && $made !== '' && TranscriptViews::defaultView(TranscriptViews::available($final), TranscriptViews::sourceLanguage($final)) !== 'original';
        $views = $view ? (float) $final->completed_at->diffInSeconds(Carbon::parse($made)) : 0.0;

        return $views < 0 || $views > self::LONGEST_SECONDS ? null : ['sound' => round($ms / 60_000, 3), 'words' => $words, 'views' => $views];
    }

    /** Whether trying a failed recording again can help: a press then starts it, as the recording page's Retry does. */
    public static function canTryAgain(CaptureSession $session): bool
    {
        return (FailedUpload::for($session)['retry'] ?? null) === FailedUpload::RETRY_TRANSCRIBE && ! in_array($session->finalTranscript?->error_code, self::CANNOT_HELP, true)
            && ! self::monthUsedUp($session->finalTranscript);
    }

    /**
     * Whether [$final] stopped at this month's limit. In a later month it says nothing of now any more: nothing was tried
     * since, and another try has that month's minutes. The month is the one they are counted in (UsagePeriod).
     */
    public static function monthUsedUp(?Transcript $final): bool
    {
        return $final !== null && $final->error_code === TranscriptErrorCode::BudgetExceeded->value
            && Carbon::parse($final->attempt_started_at ?? $final->updated_at)->gte(UsagePeriod::current(app(SettingsRepository::class))['start']);
    }

    /** What another press cannot mend: a key is missing or refused, no engine for the language (the plan's month: monthUsedUp). */
    private const CANNOT_HELP = ['needs_transcription_key', 'own_key_rejected', 'provider_not_configured'];
}
