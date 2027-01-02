<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Enums\SessionStatus;
use App\Exceptions\ApiError;
use App\Http\Controllers\Controller;
use App\Http\Resources\LibraryItemResource;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\Device;
use App\Models\RequestSubmission;
use App\Services\InterfaceFlags;
use App\Services\LibraryOrganiser;
use App\Services\Projects\ProjectLooks;
use App\Services\Projects\ProjectTree;
use App\Services\Sharing\LinkYes;
use App\Services\Sharing\Teammates;
use App\Services\Views\TranscriptViews;
use App\Stt\LanguageChoice;
use App\Support\Api\FieldErrors;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Library organisation for devices (since v1.1, plan B15): folders, labels, pins, smart views and bulk actions. */
final class OrganiseController extends Controller
{
    public function __construct(private readonly LibraryOrganiser $organiser, private readonly ProjectTree $projects) {}

    /** PATCH /api/sessions/{id}: title, client folder, pin, keep, important and labels; only the fields sent change. */
    public function update(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'title' => ['sometimes', 'nullable', 'string', 'max:200'],
            'client_id' => ['sometimes', 'nullable', 'string', 'size:26'],
            'pinned' => ['sometimes', 'boolean'],
            'keep' => ['sometimes', 'boolean'],
            // Since 2.0.0-i: the person's flag.
            'important' => ['sometimes', 'boolean'],
            'labels' => ['sometimes', 'array', 'max:50'],
            'labels.*' => ['nullable', 'string', 'max:200'],
            // Since v1.1.2: the recording's language (null / auto = automatic); used by its next final transcript.
            'language' => ['sometimes', 'nullable', 'string', 'max:16'],
        ]);
        $own = fn () => CaptureSession::query()->where('workspace_id', $this->device($request)->workspace_id)->where('user_id', $this->device($request)->user_id);
        // Since 2.0.0-z: the call is over, the person's choice pending (only while the session is recording).
        $ending = $request->has('ended_at') || $request->has('duration_ms');
        $session = $own()->find($id);
        if (! $session instanceof CaptureSession) {
            // The call is over, but the person already deleted it (2.0.0-z): the device drops its request.
            if ($ending && $own()->onlyTrashed()->whereKey($id)->exists()) {
                throw new ApiError(409, 'not_recording', 'This recording is no longer being recorded.');
            }
            throw new ApiError(404, 'session_not_found', 'Session not found.');
        }
        if ($ending) {
            // The same instants as POST /api/sessions, not before this one's start and at most 5 minutes ahead (a
            // device's clock may run fast), with error_codes.
            $end = FieldErrors::validate($request->only(['ended_at', 'duration_ms']), [
                'ended_at' => ['sometimes', 'required', ...SessionController::instantRules(),
                    SessionController::notBefore($session->started_at, 'the start of the recording'), SessionController::notLaterThanSoon()],
                'duration_ms' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:86400000'],
            ]);
            $this->callEnded($session, isset($end['ended_at']) ? (string) $end['ended_at'] : null, isset($end['duration_ms']) ? (int) $end['duration_ms'] : null);
        }
        /** @var array{title?: string|null, client_id?: string|null, pinned?: bool, keep?: bool, important?: bool, labels?: list<mixed>, language?: string|null} $data */
        if (array_key_exists('language', $data)) {
            $session->update(['language' => LanguageChoice::normalize($data['language'])]);
            unset($data['language']);
        }
        $session = $this->organiser->update($session, $data);
        $session->load(['device', 'client', 'transcripts', 'markers:id,capture_session_id,tag,at_ms', 'labels',
            // Since 2.0.0-i the answer carries `opened` too, as the library lists it for this person.
            'opens' => fn ($q) => $q->where('user_id', $this->device($request)->user_id)]);

        return response()->json(['data' => (new LibraryItemResource($session))->resolve($request)]);
    }

    /** POST /api/sessions/bulk: one action for up to 200 recordings. */
    public function bulk(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:'.LibraryOrganiser::MAX_BULK],
            'ids.*' => ['string', 'size:26'],
            'action' => ['required', Rule::in(LibraryOrganiser::BULK_ACTIONS)],
            'client_id' => ['nullable', 'string', 'size:26'],
            'label' => ['nullable', 'string', 'max:200'],
        ]);
        $changed = $this->organiser->bulk(
            $this->device($request)->workspace_id,
            array_values($data['ids']),
            $data['action'],
            $data['client_id'] ?? null,
            $data['label'] ?? null,
            $this->device($request)->user,
        );

        return response()->json(['changed' => $changed]);
    }

    /** POST /api/sessions/export: the finished transcripts of up to 200 recordings in one zip file. */
    public function export(Request $request): Response
    {
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:'.LibraryOrganiser::MAX_BULK],
            'ids.*' => ['string', 'size:26'],
            'format' => ['required', Rule::in(LibraryOrganiser::EXPORT_FORMATS)],
            // Since v1.4: a Show as view (Roman Urdu, English, اردو); a recording without it keeps its own words.
            'view' => ['sometimes', 'nullable', Rule::in(array_keys(TranscriptViews::VIEWS))],
        ]);
        $file = $this->organiser->exportZip($this->device($request)->workspace_id, array_values($data['ids']), $data['format'], $data['view'] ?? null);

        return response($file['body'], 200, [
            'Content-Type' => 'application/zip',
            'Content-Disposition' => ExportController::disposition($file['filename']),
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'X-Export-Count' => (string) $file['count'],
        ]);
    }

    /** PUT /api/labels/color (since 2.0.0-i): the colour of one of the person's labels, or none. */
    public function labelColor(Request $request): JsonResponse
    {
        $data = $request->validate([
            'label' => ['required', 'string', 'max:200'],
            'color' => ['present', 'nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
        ]);
        $device = $this->device($request);

        return response()->json($this->organiser->setLabelColor($device->workspace_id, $device->user_id, $data['label'], $data['color'] ?? null));
    }

    /** GET /api/library/views: how many recordings each smart view holds, and the labels in use. */
    public function views(Request $request): JsonResponse
    {
        $data = $request->validate(['tz' => ['nullable', 'timezone:all']]);
        $workspaceId = $this->device($request)->workspace_id;

        return response()->json([
            'views' => $this->organiser->counts($workspaceId, $data['tz'] ?? null),
            'labels' => $this->organiser->labels($workspaceId),
            // Since v1.5: the smart folders, counted like GET /api/library?folder=… lists them (`shared`: sent to this person;
            // since 2.0.0-cc `submissions`: the person's request messages with no project, there only while the flag is on for them).
            'folders' => [...$this->organiser->folderCounts($workspaceId), 'shared' => app(Teammates::class)->sharedCount($this->device($request)->user),
                ...$this->submissionsWithoutProject($this->device($request))],
        ]);
    }

    /**
     * `submissions`: how many of [$device]'s person's submissions are in no project (the Library's Submissions); nothing
     * while the flag is off for them, as `shared` is there only where the server has it.
     *
     * @return array{submissions?: int}
     */
    private function submissionsWithoutProject(Device $device): array
    {
        if (! app(InterfaceFlags::class)->active(InterfaceFlags::REQUEST_MESSAGES, $device->user, $device->workspace_id)) {
            return [];
        }

        return ['submissions' => RequestSubmission::acrossPeople()->where('workspace_id', $device->workspace_id)->where('user_id', $device->user_id)->whereNull('client_id')->count()];
    }

    /** POST /api/clients: a new project, at the top or inside another one (since v1.5). */
    public function storeClient(Request $request): JsonResponse
    {
        $device = $this->device($request);
        $data = $request->validate(self::clientRules(true));
        $client = $this->projects->place($device->workspace_id, function () use ($device, $data): Client {
            $parent = $this->projects->parentFor($device->workspace_id, $data['parent_id'] ?? null);
            $this->projects->assertCanPlace(null, $parent);
            $values = self::clientValues($data);
            $this->projects->assertNameFree($device->workspace_id, $parent?->id, (string) $values['name']);

            return Client::query()->create(['workspace_id' => $device->workspace_id, 'user_id' => $device->user_id, 'parent_id' => $parent?->id, ...$values]);
        });

        return response()->json(['data' => $this->projects->payload($client)], 201);
    }

    /**
     * The call is over (contract 2.0.0-z): an open session still `recording` keeps the end its device sends, so it waits
     * for the person's choice (LibraryFilters::isWaiting) and stops counting as being recorded. Idempotent: an end or a
     * length already stored is never moved. `409 not_recording` once the session was finished or deleted.
     */
    private function callEnded(CaptureSession $session, ?string $endedAt, ?int $durationMs): void
    {
        DB::transaction(function () use ($session, $endedAt, $durationMs): void {
            $locked = CaptureSession::query()->withTrashed()->lockForUpdate()->find($session->id);
            if (! $locked instanceof CaptureSession || $locked->trashed() || $locked->status !== SessionStatus::Recording) {
                throw new ApiError(409, 'not_recording', 'This recording is no longer being recorded.');
            }
            $changes = [];
            if ($endedAt !== null && $locked->ended_at === null) {
                $changes['ended_at'] = Carbon::parse($endedAt)->utc();
            }
            if ($durationMs !== null && $locked->duration_ms === null) {
                $changes['duration_ms'] = $durationMs;
            }
            if ($changes !== []) {
                $locked->update($changes);
            }
        });
        $session->refresh();
    }

    /** PATCH /api/clients/{id}: rename, colour, avatar or pin a project, or move it into another one (since v1.5); its look (2.0.0-cd). */
    public function updateClient(Request $request, string $id): JsonResponse
    {
        $client = $this->client($request, $id);
        $data = $request->validate(self::clientRules(false));
        $client = $this->projects->place($client->workspace_id, function () use ($client, $data): Client {
            // Where it is now, not where it was when the request came in.
            $client->refresh();
            $parentId = $client->parent_id;
            if (array_key_exists('parent_id', $data)) {
                $parent = $this->projects->parentFor($client->workspace_id, $data['parent_id']);
                $this->projects->assertCanPlace($client, $parent);
                $parentId = $parent?->id;
            }
            $values = self::clientValues($data);
            if (array_key_exists('name', $values) || $parentId !== $client->parent_id) {
                $this->projects->assertNameFree($client->workspace_id, $parentId, (string) ($values['name'] ?? $client->name), $client->id);
            }
            $client->fill(['parent_id' => $parentId, ...$values])->save();

            return $client;
        });
        if (array_key_exists('link_yes', $data)) {
            app(LinkYes::class)->say($client, (bool) $data['link_yes']);
        }

        return response()->json(['data' => $this->projects->payload($client)]);
    }

    /** POST /api/clients/{id}/archive (since 2.0.0-ai, UX-09): with every subproject in it. Idempotent. */
    public function archiveClient(Request $request, string $id): JsonResponse
    {
        return response()->json(['data' => $this->projects->payload($this->projects->archive($this->client($request, $id)))]);
    }

    /** POST /api/clients/{id}/unarchive (since 2.0.0-ai, UX-09): with its subprojects and the projects above it. Idempotent. */
    public function unarchiveClient(Request $request, string $id): JsonResponse
    {
        return response()->json(['data' => $this->projects->payload($this->projects->unarchive($this->client($request, $id)))]);
    }

    /**
     * DELETE /api/clients/{id} (since v1.5): its recordings go to the Inbox and its subfolders up a level; its files,
     * brief, notes, memory and rules go with it. Owners only.
     */
    public function destroyClient(Request $request, string $id): JsonResponse
    {
        $client = $this->client($request, $id);

        return response()->json($this->projects->delete($client, $this->device($request)->user));
    }

    private function client(Request $request, string $id): Client
    {
        $client = Client::query()->where('workspace_id', $this->device($request)->workspace_id)->where('user_id', $this->device($request)->user_id)->find($id);
        if (! $client instanceof Client) {
            throw new ApiError(404, 'client_not_found', 'Project not found.');
        }

        return $client;
    }

    /** @return array<string, list<mixed>> */
    private static function clientRules(bool $creating): array
    {
        return [
            // Unique among the projects of one folder (ProjectTree::assertNameFree), capitals ignored.
            'name' => [$creating ? 'required' : 'sometimes', 'string', 'max:120'],
            'parent_id' => ['sometimes', 'nullable', 'string', 'size:26'],
            'color' => ['sometimes', 'nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'avatar' => ['sometimes', 'nullable', 'string', 'max:16'],
            'pinned' => ['sometimes', 'boolean'],
            'retention_days' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:365'],
            // Since 2.0.0-am (STO-A): "Keep this project's recordings forever".
            'keep_forever' => ['sometimes', 'boolean'],
            // Since 2.0.0-dt: its share links may open what came in by itself too (LinkYes). A new project has nothing to say it about.
            'link_yes' => $creating ? ['prohibited'] : ['sometimes', 'boolean'],
            // Since v1.1.2: the client's default language ("Use Urdu for Ali from now on").
            'language' => ['sometimes', 'nullable', 'string', 'max:16'],
            // Since v1.4: call notes and memory after each call for this client.
            'ai_notes' => ['sometimes', 'boolean'],
            // Since v1.5: whether the desktop keeps screen moments of its meetings.
            'screens' => ['sometimes', 'boolean'],
            // Since v1.8 (contract 1.8.0-e): "Always transcribe calls in this project".
            'transcribe_calls' => ['sometimes', Rule::in(['ask', 'always'])],
            // Since 2.0.0-cd: its icon, colour token (null = the one picked from the name) and one-line description.
            'icon' => ['sometimes', 'nullable', 'string', Rule::in(ProjectLooks::ICONS)],
            'color_token' => ['sometimes', 'nullable', 'string', Rule::in(ProjectLooks::COLOR_TOKENS)],
            'description' => ProjectLooks::descriptionRules(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function clientValues(array $data): array
    {
        $values = [];
        if (array_key_exists('name', $data)) {
            $values['name'] = trim((string) $data['name']);
        }
        if (array_key_exists('color', $data)) {
            $values['color'] = $data['color'] === null ? null : strtolower((string) $data['color']);
        }
        if (array_key_exists('avatar', $data)) {
            $values['avatar'] = self::avatar($data['avatar']);
        }
        if (array_key_exists('pinned', $data)) {
            $values['pinned'] = (bool) $data['pinned'];
        }
        if (array_key_exists('ai_notes', $data)) {
            $values['ai_notes'] = (bool) $data['ai_notes'];
        }
        if (array_key_exists('screens', $data)) {
            $values['screens'] = (bool) $data['screens'];
        }
        if (array_key_exists('transcribe_calls', $data)) {
            $values['transcribe_calls'] = (string) $data['transcribe_calls'];
        }
        if (array_key_exists('language', $data)) {
            $values['language'] = LanguageChoice::normalize($data['language']);
        }
        if (array_key_exists('retention_days', $data)) {
            $values['retention_days'] = $data['retention_days'] === null ? null : (int) $data['retention_days'];
        }
        if (array_key_exists('keep_forever', $data)) {
            $values['keep_forever'] = (bool) $data['keep_forever'];
        }
        foreach (['icon', 'color_token'] as $field) {
            if (array_key_exists($field, $data)) {
                $values[$field] = $data[$field] === null ? null : (string) $data[$field];
            }
        }
        if (array_key_exists('description', $data)) {
            $values['description'] = ProjectLooks::description($data['description']);
        }

        return $values;
    }

    /** One emoji or up to two letters; anything else is dropped. */
    public static function avatar(mixed $value): ?string
    {
        $text = is_string($value) ? trim((string) preg_replace('/\p{Cc}+/u', '', $value)) : '';
        if ($text === '') {
            return null;
        }
        $graphemes = preg_split('/(\X)/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [];

        return mb_strtoupper(implode('', array_slice($graphemes, 0, 2)));
    }

    private function device(Request $request): Device
    {
        /** @var Device $device */
        $device = $request->user();

        return $device;
    }
}
