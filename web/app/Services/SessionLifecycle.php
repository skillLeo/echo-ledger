<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\SessionStatus;
use App\Enums\SourceApp;
use App\Enums\SourceDevice;
use App\Enums\SttUseCase;
use App\Exceptions\ApiError;
use App\Models\AssistSession;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\Device;
use App\Services\Assist\AssistRecords;
use App\Services\Callers\CallerMatcher;
use App\Services\Projects\FilingRules;
use App\Services\Usage\UsageLedger;
use App\Services\Workspaces\PlanLimits;
use App\Stt\LanguageChoice;
use App\Stt\LanguageRouter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Server side of the session lifecycle (docs/API.md "Session lifecycle"): open (status `recording`, only when a device
 * needs a live-caption token), finish (artifacts → upload slots, status `uploading`) and the sweep of stale open
 * sessions.
 */
final class SessionLifecycle
{
    /** A device may keep at most this many sessions in status `recording` (docs/API.md `too_many_open_sessions`). */
    public const MAX_OPEN_SESSIONS = 10;

    public function __construct(
        private readonly SettingsRepository $settings,
        private readonly ChunkedUploadService $uploads,
    ) {}

    /**
     * Create the session of a recording that has just started (no artifacts yet).
     *
     * @param  array<string, mixed>  $data  validated create body without `artifacts`
     */
    public function open(Device $device, array $data): CaptureSession
    {
        $open = CaptureSession::query()->where('device_id', $device->id)->where('status', SessionStatus::Recording->value)->count();
        if ($open >= self::MAX_OPEN_SESSIONS) {
            throw new ApiError(409, 'too_many_open_sessions', 'Too many recordings are still open. Finish or discard some first.');
        }

        return $this->create($device, $data, SessionStatus::Recording);
    }

    /**
     * Create a session and its upload slots in one step (the one-shot create). Gives the one that is there when the same
     * create was sent twice at once (`wasRecentlyCreated` false).
     *
     * @param  array<string, mixed>  $data  validated create body with 1-3 `artifacts`
     */
    public function createWithArtifacts(Device $device, array $data): CaptureSession
    {
        return DB::transaction(function () use ($device, $data): CaptureSession {
            // On all their devices: the limits are counted on what is saved by then.
            ChunkedUploadService::holdStarts($device->workspace_id, $device->user_id);
            // The same create sent twice at once: the first one has made it, and nothing counts twice.
            $made = CaptureSession::withTrashed()->where('device_id', $device->id)->where('client_ref', $data['client_ref'])->first();
            if ($made !== null) {
                return $made;
            }
            app(PlanLimits::class)->assertUploadsToday($device->workspace_id, $device->user_id);
            $this->uploads->assertOpenUploadCapacity($device, count($data['artifacts']));
            $session = $this->create($device, $data, SessionStatus::Uploading);
            $chunkSize = ChunkedUploadService::advertisedChunkSize();
            foreach ($data['artifacts'] as $artifact) {
                $this->uploads->createRecording($session, $artifact, $chunkSize);
            }
            $this->annotate($session, $data);
            // Since v1.5: a recording that ends without a project is filed by the title and app rules.
            if (! self::isPickedForNone($data)) {
                app(FilingRules::class)->apply($session);
            }

            return $session;
        });
    }

    /**
     * The length of a finished recording. A device that measured nothing leaves `duration_ms` out (the Android app does
     * for a recording of length 0), so fall back to the longest artifact, then to the span between start and end.
     *
     * @param  array<string, mixed>  $data
     */
    private static function finishDuration(array $data, CaptureSession $session): int
    {
        if (isset($data['duration_ms'])) {
            return (int) $data['duration_ms'];
        }
        $fromArtifacts = max(array_map(static fn (array $a): int => (int) ($a['duration_ms'] ?? 0), $data['artifacts'] ?? []) ?: [0]);
        if ($fromArtifacts > 0) {
            return $fromArtifacts;
        }
        $started = $session->started_at;
        $ended = self::utc($data['ended_at'] ?? null);

        return $ended === null ? 0 : max(0, (int) round($ended->diffInMilliseconds($started, true)));
    }

    /**
     * Attach the artifacts of an open session and move it to `uploading`. Idempotent: a session that already left
     * `recording` is returned unchanged.
     *
     * @param  array<string, mixed>  $data  validated finish body (`ended_at`, `duration_ms`, `artifacts`, optional `title` / `client_id`)
     */
    public function finish(Device $device, CaptureSession $session, array $data): CaptureSession
    {
        return DB::transaction(function () use ($device, $session, $data): CaptureSession {
            /** @var CaptureSession $locked */
            $locked = CaptureSession::query()->lockForUpdate()->findOrFail($session->id);
            if ($locked->status !== SessionStatus::Recording) {
                return $locked;
            }

            $attributes = [
                'ended_at' => self::utc($data['ended_at']),
                'duration_ms' => self::finishDuration($data, $locked),
                'status' => SessionStatus::Uploading,
            ];
            if (array_key_exists('title', $data)) {
                $attributes['title'] = $data['title'];
            }
            if (array_key_exists('client_id', $data)) {
                $attributes['client_id'] = $this->resolveClientId($device, $data['client_id']);
                if (self::isPicked($device, $data)) {
                    $locked->pickProject($attributes['client_id']);
                }
            }
            // Since v1.8 (contract 1.8.0-e): Transcribe or Save audio on the after-call card. A finish repeated after
            // this one returns above, so the stored choice never changes.
            if (array_key_exists('transcribe', $data)) {
                $attributes['transcribe'] = (bool) $data['transcribe'];
            }
            // The language on the Keep card (since v1.1.2): it decides the final transcript's language and engine.
            if (array_key_exists('language', $data)) {
                $attributes['language'] = LanguageChoice::normalize($data['language']);
            }

            $this->uploads->assertOpenUploadCapacity($device, count($data['artifacts']));
            $chunkSize = ChunkedUploadService::advertisedChunkSize();
            foreach ($data['artifacts'] as $artifact) {
                $this->uploads->createRecording($locked, $artifact, $chunkSize);
            }
            $locked->update($attributes);
            $this->annotate($locked, $data);
            $isForNone = self::isPickedForNone($data);
            app(CallerMatcher::class)->apply($locked, is_array($data['caller'] ?? null) ? $data['caller'] : null, files: ! $isForNone);
            // Since v1.5: after the contact match, the title and app rules file a recording still in no project.
            if (! $isForNone) {
                app(FilingRules::class)->apply($locked);
            }

            return $locked;
        });
    }

    /**
     * Stores the bookmarks and paused stretches sent with a recording (docs/API.md `markers` / `pauses`). A repeated
     * create or finish never adds the device's bookmarks twice.
     *
     * @param  array<string, mixed>  $data
     */
    private function annotate(CaptureSession $session, array $data): void
    {
        if (isset($data['language_marks'])) {
            $session->language_marks = SessionMarkers::cleanLanguageMarks($data['language_marks']) ?: null;
            $session->save();
        }
        if (isset($data['pauses']) && is_array($data['pauses'])) {
            $session->pauses = array_values(array_map(
                static fn (array $pause): array => ['at_ms' => (int) $pause['at_ms'], 'paused_ms' => (int) $pause['paused_ms']],
                $data['pauses'],
            ));
            $session->save();
        }
        if (! empty($data['markers']) && ! $session->markers()->where('source', 'device')->exists()) {
            $session->markers()->createMany(array_map(static fn (array $marker): array => [
                'at_ms' => (int) $marker['at_ms'],
                'tag' => SessionMarkers::cleanTag($marker['tag'] ?? null),
                'note' => SessionMarkers::cleanText($marker['note'] ?? null),
                'source' => 'device',
            ], array_values($data['markers'])));
        }
    }

    /**
     * Tombstone sessions left in `recording` for $hours or longer without any recording (the app crashed or was
     * uninstalled). Returns the number swept.
     */
    public function sweepStale(int $hours = 6): int
    {
        $count = 0;
        CaptureSession::query()
            ->where('status', SessionStatus::Recording->value)
            ->where('created_at', '<=', now()->subHours($hours))
            ->doesntHave('recordings')
            ->lazyById(200)
            ->each(function (CaptureSession $session) use (&$count): void {
                $session->delete();
                $count++;
            });

        return $count;
    }

    /**
     * Deletes a recording that is still open for good, with every word and name of it: its screens and live text, the
     * Call Assistant's side of it, its item in the activity list, its title in the audit log and the row itself (also one
     * in Trash), so no tombstone is left. Usage stays counted without it. A recording that was saved is never deleted
     * this way: it goes to Trash first (`409 session_saved`). An app that crashes before its own files are gone finds them
     * at its next start and sends them: then a mark says that nothing of it is kept.
     */
    public function forget(CaptureSession $session): void
    {
        $items = app(ActivityFeed::class)->about($session);
        DB::transaction(function () use ($session, $items): void {
            $locked = CaptureSession::withTrashed()->lockForUpdate()->findOrFail($session->id);
            if ($locked->status !== SessionStatus::Recording || $locked->recordings()->exists()) {
                throw new ApiError(409, 'session_saved', 'This recording is saved. Delete it from your Library.');
            }
            AssistSession::query()->withoutGlobalScopes()->withTrashed()->where('capture_session_id', $locked->id)->get()
                ->each(fn (AssistSession $assist) => AssistRecords::eraseSession($assist));
            $locked->eraseMedia();
            UsageLedger::forgetStreamingModel($locked->id);
            if ($locked->client_ref !== null) {
                UnsavedCalls::remember((int) $locked->user_id, $locked->client_ref);
            }
            $locked->forceDelete();
            // Last: deleting it writes to both.
            app(ActivityFeed::class)->forget($locked, $items);
            app(AuditLog::class)->forget($locked);
        });
    }

    /** The id of the caller's client, or null for an empty value; another owner's or an unknown id is a 404. */
    public function resolveClientId(Device $device, mixed $clientId): ?string
    {
        if ($clientId === null || $clientId === '') {
            return null;
        }

        $client = Client::query()->where('workspace_id', $device->workspace_id)->where('user_id', $device->user_id)->find($clientId);
        if ($client === null) {
            throw new ApiError(404, 'client_not_found', 'Project not found.');
        }

        return $client->id;
    }

    /**
     * Whether a person picked the project for this one recording (`client_picked`, since 2.0.0-dt). An app that doesn't say so
     * may have sent the project it files everything in. Only the import window of a computer always asked for it.
     *
     * @param  array<string, mixed>  $data
     */
    private static function isPicked(Device $device, array $data): bool
    {
        return ($data['client_picked'] ?? null) !== null ? (bool) $data['client_picked']
            : ! empty($data['skip_duplicate']) && $device->platform->sourceDevice() === SourceDevice::Desktop;
    }

    /**
     * Whether a person picked "No project" for it (`client_id: null` with `client_picked: true`, since 2.0.0-dv): then no caller
     * and no rule files it. Null alone is not that: the computer app sends it with every recording that is in none. Nothing files
     * a recording later, so this is not stored.
     *
     * @param  array<string, mixed>  $data
     */
    private static function isPickedForNone(array $data): bool
    {
        return array_key_exists('client_id', $data) && in_array($data['client_id'], [null, ''], true) && (bool) ($data['client_picked'] ?? false);
    }

    /** Any ISO-8601 instant (any offset) as the UTC instant it names. */
    public static function utc(mixed $value): ?Carbon
    {
        return $value === null || $value === '' ? null : Carbon::parse((string) $value)->utc();
    }

    /** @param  array<string, mixed>  $data */
    private function create(Device $device, array $data, SessionStatus $status): CaptureSession
    {
        $clientId = $this->resolveClientId($device, $data['client_id'] ?? null);
        $sourceApp = SourceApp::from($data['source_app']);
        $useCase = $sourceApp === SourceApp::VoiceNote ? SttUseCase::VoiceNote : SttUseCase::FinalTranscript;
        // The engine the language routes to (it decides which files the device should upload); the final transcript
        // routes again when it starts, with the language chosen by then.
        $router = app(LanguageRouter::class);
        $client = $clientId !== null ? Client::query()->find($clientId) : null;
        $language = LanguageChoice::normalize($data['language'] ?? null) ?? LanguageChoice::normalize($client?->language)
            ?? LanguageChoice::normalize($this->settings->get('default_language'));

        $session = CaptureSession::query()->create([
            'workspace_id' => $device->workspace_id,
            'user_id' => $device->user_id,
            'device_id' => $device->id,
            'client_id' => $clientId,
            'link_waits' => ! self::isPicked($device, $data),
            'client_ref' => $data['client_ref'],
            // Since v1.5: the apps send `skip_duplicate` only for imported files (the Imported smart folder).
            'origin' => ! empty($data['skip_duplicate']) ? CaptureSession::ORIGIN_IMPORTED : null,
            'source_device' => $device->sourceDevice(),
            'source_app' => $sourceApp,
            // Since 2.1 (REC-02): several people in one room on one microphone; its engines tell the speakers apart.
            'recording_mode' => $data['recording_mode'] ?? null,
            'title' => $data['title'] ?? null,
            // Since 2.0.0-ah: an import's title is its file's name (the apps send it so); kept for Details, while the
            // recording gets the automatic title like any other.
            'file_name' => ! empty($data['skip_duplicate']) && is_string($data['title'] ?? null) && trim($data['title']) !== '' ? mb_substr(trim($data['title']), 0, 255) : null,
            'language' => LanguageChoice::normalize($data['language'] ?? null),
            'started_at' => self::utc($data['started_at']),
            'ended_at' => self::utc($data['ended_at'] ?? null),
            'duration_ms' => $data['duration_ms'] ?? null,
            'status' => $status,
            // Since v1.8 (contract 1.8.0-e): false keeps the recording as audio until the person asks; absent = true.
            'transcribe' => (bool) ($data['transcribe'] ?? true),
            // Routed as the recording it will be: its person's plan (a premium engine only where it allows one) and, for a
            // recording in one room, an engine that tells speakers apart first (REC-02).
            'final_provider' => $router->final($language, $useCase, new CaptureSession([
                'workspace_id' => $device->workspace_id, 'user_id' => $device->user_id, 'recording_mode' => $data['recording_mode'] ?? null,
            ]))->provider->value,
        ]);
        // Caller names (since v1.2): who the recording is with, matched to a client contact.
        app(CallerMatcher::class)->apply($session, is_array($data['caller'] ?? null) ? $data['caller'] : null, files: ! self::isPickedForNone($data));

        return $session;
    }
}
