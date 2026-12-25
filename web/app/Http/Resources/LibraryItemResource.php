<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Enums\UploadStatus;
use App\Http\Controllers\Api\SessionController;
use App\Models\CaptureSession;
use App\Models\Device;
use App\Models\Transcript;
use App\Models\User;
use App\Services\Library\LibraryFilters;
use App\Services\LibraryOrganiser;
use App\Services\RetentionPolicy;
use App\Services\TranscribeLater;
use App\Services\TranscriptEditor;
use App\Services\Views\TranscriptViews;
use App\Services\Workspaces\CurrentWorkspace;
use App\Stt\LanguageChoice;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

/**
 * Library item (docs/API.md "Library & sync"). Tombstones carry only id, client_ref, deleted and updated_at.
 *
 * @mixin CaptureSession
 */
final class LibraryItemResource extends JsonResource
{
    /**
     * The transcript columns a row reads (plan B6): every one but the lines (`segments`) and the folded copy search
     * reads (`search_text`), the two largest, which no row uses. `GET /api/library` loads only these, about 40 % fewer
     * bytes a page with real calls. A new transcript column must be added here (a test compares it with the table).
     */
    public const TRANSCRIPT_COLUMNS = ['id', 'capture_session_id', 'kind', 'provider', 'status', 'provider_job_id', 'provider_transcript_id',
        'provider_deleted_at', 'language', 'text', 'meta', 'error', 'error_code', 'attempts', 'submitted_at', 'completed_at', 'edited_at',
        'created_at', 'updated_at', 'attempt_started_at'];

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var CaptureSession $session */
        $session = $this->resource;
        // When retention moves it, and what goes: for its owner only (a teammate it was sent to never sees the owner's dates).
        $viewer = $request->user();
        $viewerId = $viewer instanceof Device ? $viewer->user_id : ($viewer instanceof User ? $viewer->id : null);
        $expires = $viewerId !== null && (int) $viewerId === (int) $session->user_id ? app(RetentionPolicy::class)->expiresAt($session) : null;

        if ($session->trashed()) {
            return [
                'id' => $session->id,
                'client_ref' => $session->client_ref,
                'deleted' => true,
                'updated_at' => $session->updated_at->toAtomString(),
            ];
        }

        $transcripts = $session->relationLoaded('transcripts') ? $session->transcripts : $session->transcripts()->get();
        $markers = $session->relationLoaded('markers') ? $session->markers : $session->markers()->get(['id', 'capture_session_id', 'tag', 'at_ms']);
        /** @var Transcript|null $final */
        $final = $transcripts->first(fn (Transcript $t) => $t->kind === TranscriptKind::Final);
        /** @var Transcript|null $live */
        $live = $transcripts->first(fn (Transcript $t) => $t->kind === TranscriptKind::Live);
        // The second version, else (since 2.1, RTX-01) the newest earlier version an Improve kept.
        $other = $transcripts->first(fn (Transcript $t) => $t->kind === TranscriptKind::Alternate)
            ?? $transcripts->filter(fn (Transcript $t) => $t->kind === TranscriptKind::Previous)->sortByDesc(fn (Transcript $t) => $t->completed_at?->getTimestamp() ?? 0)->first();
        // Who spoke, by name where the person named them (the snippet's speakers).
        $names = app(TranscriptEditor::class)->speakerNames($session);

        return [
            'id' => $session->id,
            'client_ref' => $session->client_ref,
            'deleted' => false,
            'source_device' => $session->source_device->value,
            'source_device_label' => $session->source_device->getLabel(),
            'source_device_icon' => $session->source_device->iconKey(),
            'source_app' => $session->source_app->value,
            'source_app_label' => $session->source_app->getLabel(),
            // Since 2.0.0-ag (REC-02): `in_person` or null.
            'recording_mode' => $session->recording_mode,
            'device' => $session->device ? ['id' => $session->device->id, 'name' => $session->device->name] : null,
            'client' => $session->client ? ['id' => $session->client->id, 'name' => $session->client->name, 'color' => $session->client->color, 'avatar' => $session->client->avatar] : null,
            // Since v1.5: how it got into its project (user, contact, rule), null in the Inbox.
            'filed_by' => $session->client !== null ? $session->filed_by : null,
            'title' => $session->displayTitle(),
            // Since v1.5 (Phase 1C): the title was written by the server from what was said; a person's title is false.
            // Since 2.0.0-k: where the title shown comes from (own | person | auto | app); `title_auto` keeps its v1.5
            // meaning, written from what was said, so older apps badge only those.
            'title_auto' => ($source = $session->titleSource()) === 'auto',
            'title_source' => $source,
            // Since 2.0.0-ah: the name of the file it was imported as, for Details; null when it was not imported, and for
            // anyone but the person whose recording it is (a teammate's Shared with me never learns their file names).
            'file_name' => $session->file_name !== null && self::asksOwner($request, $session) ? $session->file_name : null,
            // Since 2.0.0-cc: the request message it came with (GET /api/request-submissions/{id}); like `file_name`, only
            // for the person whose recording it is.
            'request_submission_id' => $session->request_submission_id !== null && self::asksOwner($request, $session) ? $session->request_submission_id : null,
            // Since v1.2: who the recording was with (name, number, where the device saw it), or null.
            'caller' => SessionController::caller($session),
            'started_at' => $session->started_at->toAtomString(),
            'ended_at' => $session->ended_at?->toAtomString(),
            'duration_ms' => $session->duration_ms,
            'status' => $session->status->value,
            // Since v1.1.2: the language chosen for the recording (null = automatic) and its chip ("UR+EN").
            'language' => LanguageChoice::normalize($session->language),
            'language_chip' => LanguageChoice::chip($final->language ?? $session->language),
            'transcript' => [
                'final_status' => $final?->status->value,
                'final_transcript_id' => $final?->id,
                'live_available' => $live !== null,
                'live_transcript_id' => $live?->id,
                // Since 2.0.0-n (U19): in the view the recording opens in once it is made (Roman Urdu for Urdu calls), and
                // `preview_view` says which ("roman", "urdu", "english" or "original"), so rows need not read the views.
                // LIST-07: no speaker when one spoke, else the speakers' names where known.
                'preview' => ($rowPreview = TranscriptViews::rowPreview($final, names: $names))['text'] ?? (($final?->text ? $final->preview(names: $names) : $live?->preview(names: $names)) ?: null),
                'preview_view' => $rowPreview['view'] ?? 'original',
                // Since v1.1.2: which language and engine produced the final transcript, and a wrong-script warning.
                'final_language' => $final?->language,
                'final_provider' => $final?->provider,
                'final_provider_label' => $final?->providerKey()?->getLabel(),
                'final_model' => $final !== null ? TranscriptResource::model($final) : null,
                'live_language' => $live?->language,
                'script_warning' => $final?->meta['script_warning'] ?? null,
                // Since v1.1.2: why the final transcript failed (no_audio: the recording has no sound; apps show "No audio").
                'final_error_code' => $final?->status === TranscriptStatus::Failed ? ($final->error_code ?: null) : null,
                // Since v1.2: the other version (the previous transcript after Re-transcribe as, or a second engine's run).
                'alternate_transcript_id' => $other?->id,
                'alternate_status' => $other?->status->value,
                'alternate_language' => $other?->language,
                // Since v1.2: parts done of all parts while a long recording is transcribed in pieces.
                'final_progress' => TranscriptResource::progress($final),
                // Since v1.5 (Phase 1C): the views of a finished transcript in the row, so it can say "Improving Roman
                // Urdu 60 %": {"status": "making", "default": "roman", "progress": {"roman": {"done": 12, "total": 20}}}.
                'views' => TranscriptViews::rowSummary($final),
            ],
            'marker_count' => $markers->count(),
            // Since v1.5: screen moments kept during the meeting (counted with the query where it was asked for).
            'screen_count' => (int) ($session->getAttribute('screens_count') ?? $session->screens()->count()),
            'tags' => $markers->pluck('tag')->filter()->unique()->values()->all(),
            'pinned' => (bool) $session->pinned,
            'keep' => (bool) $session->keep_forever,
            'labels' => $session->labelList(),
            // Since v1.3: whether the asking user has opened it (the apps show a dot until then); left out where unknown.
            'opened' => $this->when($session->relationLoaded('opens'), fn (): bool => $session->opens->isNotEmpty()),
            // Since 2.0.0-i: the person's flag, the colours of its labels that have one, and when retention moves it to Trash.
            'important' => (bool) $session->important,
            'label_colors' => (object) self::labelColors($session),
            'expires_at' => $expires?->toAtomString(),
            // Since 2.0.0-am (STO-A): what goes then (the owner's What to delete: "audio" or "all"; null when never, and for
            // anyone but the owner). Retention's audio-only move shows in audio_deleted_at below (STO-B).
            'expires_scope' => $expires === null ? null : app(RetentionPolicy::class)->expiresScope($session),
            // Since v1.8 (contract 1.8.0-e): what transcribing an audio-only recording would use; null otherwise.
            // Only for the person whose recording it is: the minutes left are theirs, never a sender's (a recording a
            // teammate sent shows none).
            'transcribe_estimate' => self::asksOwner($request, $session) ? app(TranscribeLater::class)->estimate($session) : null,
            // Since 2.0.0-p: the recording's Source, Status and Language in the Library's filters (docs/API.md "Library
            // filters"), so every app counts with the same words.
            'facets' => LibraryFilters::itemFacets($session, self::uploadFailed($session), $final?->status->value, $final?->language),
            // Since 2.0.0-p: when the current upload or transcript attempt began (a retry starts it again), or null when
            // none is stored; "Needs you" counts a recording stuck after 24 hours of processing from it.
            'processing_since' => self::processingSince($session, $final)?->toAtomString(),
            // Since 2.0.0-al (STO-B): when the recording's audio went to Trash on its own (Free up space), or null. While
            // it is set the audio does not play, export or transcribe; POST /api/sessions/{id}/audio/restore brings it back.
            'audio_deleted_at' => $session->audio_deleted_at?->toAtomString(),
            'updated_at' => $session->updated_at->toAtomString(),
        ];
    }

    /**
     * Reads, with the rows, whether an upload of each recording failed (the Status `failed`), so a page of items costs
     * one query more instead of one an item.
     *
     * @param  Builder<CaptureSession>  $query
     * @return Builder<CaptureSession>
     */
    public static function withUploadFailed(Builder $query): Builder
    {
        return $query->withExists(['recordings as upload_failed' => fn (Builder $r): Builder => $r->where('upload_status', UploadStatus::Failed->value)])
            ->withMax('recordings as upload_started', 'upload_started_at');
    }

    /**
     * The same for recordings already read: whether an upload of each failed and when its latest upload began, in two
     * queries for all of them (a page of search results, Shared with me).
     *
     * @param  EloquentCollection<int, CaptureSession>  $sessions
     */
    public static function loadUploadState(EloquentCollection $sessions): void
    {
        $sessions->loadExists(['recordings as upload_failed' => fn ($r) => $r->where('upload_status', UploadStatus::Failed->value)])
            ->loadMax('recordings as upload_started', 'upload_started_at');
    }

    /** When the latest upload began (read with the rows, withUploadFailed, else asked now) or the final transcript's run, the later. */
    private static function processingSince(CaptureSession $session, ?Transcript $final): ?Carbon
    {
        $upload = array_key_exists('upload_started', $session->getAttributes())
            ? $session->getAttribute('upload_started')
            : $session->recordings()->max('upload_started_at');
        $times = array_filter([$upload !== null ? Carbon::parse((string) $upload, 'UTC') : null, $final?->attempt_started_at]);

        return $times === [] ? null : max($times);
    }

    /** Whether an upload of the recording failed: read with the rows (withUploadFailed), else asked now. */
    public static function uploadFailed(CaptureSession $session): bool
    {
        if (array_key_exists('upload_failed', $session->getAttributes())) {
            return (bool) $session->getAttribute('upload_failed');
        }

        return $session->recordings()->where('upload_status', UploadStatus::Failed->value)->exists();
    }

    /** Whether the person asking (a device's, or the signed-in console user) made [$session], in its workspace. */
    private static function asksOwner(Request $request, CaptureSession $session): bool
    {
        $asker = $request->user();
        [$id, $workspace] = match (true) {
            $asker instanceof Device => [(int) $asker->user_id, (int) $asker->workspace_id],
            $asker instanceof User => [(int) $asker->id, (int) CurrentWorkspace::id()],
            default => [null, null],
        };

        return $id !== null && $id === (int) $session->user_id && $workspace === (int) $session->workspace_id;
    }

    /**
     * The colours of [$session]'s labels that have one, label as the recording spells it => "#rrggbb" (2.0.0-i).
     *
     * @return array<string, string>
     */
    public static function labelColors(CaptureSession $session): array
    {
        $labels = $session->labelList();
        if ($labels === []) {
            return [];
        }
        // A label belongs to the person who made the recording, so its colour is theirs (a sent recording keeps its sender's).
        $colors = app(LibraryOrganiser::class)->labelColors((int) $session->workspace_id, (int) $session->user_id);
        $out = [];
        foreach ($labels as $label) {
            if (isset($colors[mb_strtolower($label)])) {
                $out[$label] = $colors[mb_strtolower($label)];
            }
        }

        return $out;
    }
}
