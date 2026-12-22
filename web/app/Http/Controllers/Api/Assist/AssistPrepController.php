<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Assist;

use App\Exceptions\ApiError;
use App\Http\Controllers\Controller;
use App\Models\AssistPrep;
use App\Models\AssistPrepItem;
use App\Models\Client;
use App\Models\ClientFile;
use App\Models\Device;
use App\Models\Scopes\WorkspaceScope;
use App\Services\Assist\AssistDefaults;
use App\Services\Assist\AssistRecords;
use App\Services\Assist\PrepLimits;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Live Assist preps (docs/API_ASSIST.md "Preps"): the device's own person's, in the device's workspace; another
 * workspace's or person's id answers 404. Reads need `library:read`, writes `sessions:write`.
 */
final class AssistPrepController extends Controller
{
    /**
     * GET /api/assist/preps?status=. Without a status (since 1.10.2): what is coming up, the preps with something in them
     * (armed ones still waiting, scheduled ones, and drafts with a bubble, a project file, a preparation or a field
     * typed), armed first, then scheduled soonest first, then drafts last changed first, and last the scheduled ones
     * whose meeting is over (past its time and the 10 minutes an armed prep waits), the latest first: last week's
     * meeting never sits on top. With one, that status's (an armed prep past its wait is `cancelled`; an empty draft is
     * never listed). Chosen before the 200 are counted, so empty drafts never push a prep out.
     */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['status' => ['sometimes', 'nullable', Rule::in(AssistPrep::STATUSES)]]);
        $status = $data['status'] ?? null;
        // The list carries no texts: the bubbles without their words, the limits read once.
        $query = $this->query($request)->with(['documents', 'items' => fn ($q) => $q->select(self::ITEM_LIST_COLUMNS)]);
        $preps = self::listed($query, $status)->limit(200)->get();
        $device = $this->device($request);
        $limits = app(PrepLimits::class)->for($device->workspace_id, $device->user_id);

        return response()->json(['data' => $preps->map(fn (AssistPrep $p): array => self::payload($p, limits: $limits))->values()->all()]);
    }

    /**
     * The list's rows for [$status] (null: coming up), in its order.
     *
     * @param  Builder<AssistPrep>  $query
     * @return Builder<AssistPrep>
     */
    private static function listed(Builder $query, ?string $status): Builder
    {
        $now = now();
        $waiting = fn (Builder $q) => $q->where('status', 'armed')->where(fn (Builder $q) => $q->whereNull('armed_until')->orWhere('armed_until', '>', $now));
        $draft = fn (Builder $q) => $q->where('status', 'draft')->where(function (Builder $q): void {
            foreach (AssistPrep::TEXT_FIELDS as $field) {
                $q->orWhereNotNull($field);
            }
            $q->orWhere('prep_status', '!=', 'none')
                ->orWhereExists(fn ($e) => $e->selectRaw('1')->from('assist_prep_items')->whereColumn('assist_prep_items.assist_prep_id', 'assist_preps.id'))
                ->orWhereExists(fn ($e) => $e->selectRaw('1')->from('assist_prep_documents')->whereColumn('assist_prep_documents.assist_prep_id', 'assist_preps.id'));
        });
        if (in_array($status, ['done', 'cancelled'], true)) {
            // The past, the latest first, as before 1.10.2.
            return $query->where(fn (Builder $q) => $q->where('status', $status)->when($status === 'cancelled', fn (Builder $q) => $q
                ->orWhere(fn (Builder $q) => $q->where('status', 'armed')->where('armed_until', '<=', $now))))
                ->orderByDesc('scheduled_at')->orderByDesc('created_at');
        }
        match ($status) {
            'draft' => $query->where($draft),
            'armed' => $query->where($waiting),
            'scheduled' => $query->where('status', 'scheduled'),
            default => $query->where(fn (Builder $q) => $q->where('status', 'scheduled')->orWhere($waiting)->orWhere($draft)),
        };

        // Armed, then scheduled ones still to come (each soonest first, one with no time after those with one), then
        // drafts last changed first, then scheduled ones whose meeting is over, the latest first.
        $over = $now->copy()->subMinutes(AssistPrep::ARMED_MINUTES);
        $coming = "(status = 'armed' OR (status = 'scheduled' AND (scheduled_at IS NULL OR scheduled_at > ?)))";

        return $query->orderByRaw("CASE WHEN status = 'armed' THEN 0 WHEN {$coming} THEN 1 WHEN status = 'draft' THEN 2 ELSE 3 END", [$over])
            ->orderByRaw("CASE WHEN {$coming} AND scheduled_at IS NOT NULL THEN 0 ELSE 1 END", [$over])
            ->orderByRaw("CASE WHEN {$coming} THEN scheduled_at END", [$over])
            ->orderByRaw("CASE WHEN status = 'scheduled' THEN scheduled_at END DESC")
            ->orderByDesc('updated_at')->orderByDesc('id');
    }

    /** POST /api/assist/preps */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->rules(true));
        $device = $this->device($request);
        $type = (string) $data['meeting_type'];
        // What the request leaves out comes from the person's Live Assist settings for this meeting type (L8).
        $defaults = AssistDefaults::for($device->user, $type);
        $prep = new AssistPrep([
            'workspace_id' => $device->workspace_id,
            'user_id' => $device->user_id,
            'meeting_type' => $type,
            'hint_level' => $data['hint_level'] ?? $defaults['hint_level'],
            'mode' => $data['mode'] ?? $defaults['mode'],
            'language_help' => $data['language_help'] ?? $defaults['language_help'],
            'status' => $data['status'] ?? (isset($data['scheduled_at']) ? 'scheduled' : 'draft'),
        ]);
        $this->fill($request, $prep, $data);
        $prep->save();

        return response()->json(self::payload($prep->load(['documents', 'items'])), 201);
    }

    /** GET /api/assist/preps/{id} */
    public function show(Request $request, string $id): JsonResponse
    {
        return response()->json(self::payload($this->find($request, $id)->load(['documents', 'items']), withText: true));
    }

    /** PATCH /api/assist/preps/{id} */
    public function update(Request $request, string $id): JsonResponse
    {
        $prep = $this->find($request, $id);
        $data = $request->validate($this->rules(false));
        foreach (['meeting_type', 'hint_level', 'mode', 'language_help', 'status'] as $field) {
            if (array_key_exists($field, $data) && $data[$field] !== null) {
                $prep->setAttribute($field, $data[$field]);
            }
        }
        $this->fill($request, $prep, $data);
        $prep->save();

        return response()->json(self::payload($prep->load('documents')));
    }

    /** DELETE /api/assist/preps/{id} */
    public function destroy(Request $request, string $id): Response
    {
        AssistRecords::erasePrep($this->find($request, $id));

        return response()->noContent();
    }

    /** POST /api/assist/preps/{id}/documents {"file_ids": [...]} */
    public function attach(Request $request, string $id): JsonResponse
    {
        $prep = $this->find($request, $id);
        $data = $request->validate(['file_ids' => ['required', 'array', 'min:1', 'max:20'], 'file_ids.*' => ['string', 'max:26']]);
        $device = $this->device($request);
        // Files of the person's own projects in this workspace (projects are private, v1.5).
        $files = ClientFile::query()->withoutGlobalScope(WorkspaceScope::class)->where('workspace_id', $device->workspace_id)
            ->whereIn('client_id', Client::query()->withoutGlobalScope(WorkspaceScope::class)->where('workspace_id', $device->workspace_id)
                ->where('user_id', $device->user_id)->select('id'))
            ->whereIn('id', array_unique($data['file_ids']))->get();
        if ($files->count() !== count(array_unique($data['file_ids']))) {
            throw new NotFoundHttpException;
        }
        foreach ($files as $file) {
            // About four characters a token, which is what the relay's budget expects of a document.
            $prep->documents()->syncWithoutDetaching([$file->id => ['tokens' => (int) ceil(mb_strlen((string) $file->text) / 4)]]);
        }

        return response()->json(self::payload($prep->load('documents')));
    }

    /** DELETE /api/assist/preps/{id}/documents/{fileId} */
    public function detach(Request $request, string $id, string $fileId): Response
    {
        $prep = $this->find($request, $id);
        if ($prep->documents()->detach($fileId) === 0) {
            throw new NotFoundHttpException;
        }

        return response()->noContent();
    }

    /** POST /api/assist/preps/{id}/arm → `{"armed_until"}`: it waits for its meeting until 10 minutes after the time set. */
    public function arm(Request $request, string $id): JsonResponse
    {
        $prep = $this->find($request, $id);
        if (in_array($prep->currentStatus(), ['done', 'cancelled'], true)) {
            throw new ApiError(422, 'validation_failed', 'This prep is closed.', ['errors' => ['status' => ['This prep is closed.']]]);
        }
        $from = $prep->scheduled_at !== null && $prep->scheduled_at->isFuture() ? $prep->scheduled_at : now();
        $prep->forceFill(['status' => 'armed', 'armed_until' => $from->copy()->addMinutes(AssistPrep::ARMED_MINUTES)])->save();

        return response()->json(['armed_until' => $prep->armed_until?->toAtomString()]);
    }

    /** A bubble's columns in the list (no text, no digest). */
    private const ITEM_LIST_COLUMNS = ['id', 'assist_prep_id', 'workspace_id', 'user_id', 'section', 'kind', 'name', 'mime', 'size_bytes', 'pages',
        'duration_ms', 'library_file_id', 'language', 'status', 'error', 'edited', 'position', 'created_at'];

    /**
     * @param  array<string, mixed>|null  $limits  the person's prep limits when the caller has them already
     * @return array<string, mixed> a prep as the apps read it
     */
    public static function payload(AssistPrep $prep, bool $withText = false, ?array $limits = null): array
    {
        $items = $prep->relationLoaded('items') ? $prep->items : $prep->items()->get();

        return [
            'id' => $prep->id,
            'meeting_type' => $prep->meeting_type,
            'title' => $prep->title,
            'counterpart' => $prep->counterpart,
            'company' => $prep->company,
            'project_id' => $prep->client_id,
            'goals' => $prep->goals,
            'done' => $prep->done,
            'not_done' => $prep->not_done,
            'to_discuss' => $prep->to_discuss,
            'instructions' => $prep->instructions,
            'hint_level' => $prep->hint_level,
            'mode' => $prep->mode,
            'language_help' => $prep->language_help,
            'scheduled_at' => $prep->scheduled_at?->toAtomString(),
            'armed_until' => $prep->armed_until?->toAtomString(),
            'status' => $prep->currentStatus(),
            // Since 1.9.0-m the extracted text too, on the single read only (the app sends it to the relay), never in lists.
            'documents' => $prep->documents->map(fn (ClientFile $f): array => [
                'file_id' => $f->id, 'name' => $f->name, 'tokens' => (int) $f->getRelationValue('pivot')?->getAttribute('tokens'),
                ...($withText ? ['text' => (string) $f->text] : []),
            ])->values()->all(),
            // Since 1.9.0-t (Get ready, V23-14): the bubbles (their text on the single read only), how Me introduces
            // themself, retention, the preparation (its result and pack on the single read only) and the limits.
            'my_name' => $prep->my_name,
            'use_project' => $prep->use_project,
            'keep' => $prep->keep,
            'delete_after' => $prep->delete_after?->toAtomString(),
            'items' => $items->map(fn (AssistPrepItem $i): array => AssistPrepItemController::item($i, $withText))->values()->all(),
            'prep' => [
                'status' => $prep->prepState(),
                'tier' => $prep->prep_tier,
                'model' => $prep->prep_model,
                'built_at' => $prep->prep_built_at?->toAtomString(),
                'error' => $prep->prep_error,
                'notice' => $prep->prep_notice,
                'corrections_used' => $prep->corrections_used,
                'corrections_left' => max(0, (int) config('assist_prep.corrections', 5) - $prep->corrections_used),
                ...($withText ? ['result' => $prep->prep_result, 'pack' => $prep->prep_pack] : []),
            ],
            'limits' => $limits ?? app(PrepLimits::class)->for($prep->workspace_id, $prep->user_id),
            // Since 1.10.2: the voice notes this prep has used of `limits.voice_notes` (deleting one gives none back).
            'voice_notes_added' => $prep->voice_notes_added,
            'created_at' => $prep->created_at?->toAtomString(),
            // When the prep or its bubbles last changed.
            'updated_at' => $prep->updated_at?->toAtomString(),
        ];
    }

    /** @return array<string, mixed> */
    private function rules(bool $creating): array
    {
        $text = ['sometimes', 'nullable', 'string', 'max:'.AssistPrep::MAX_TEXT];

        return [
            'meeting_type' => [$creating ? 'required' : 'sometimes', Rule::in(AssistPrep::MEETING_TYPES)],
            ...array_fill_keys(AssistPrep::TEXT_FIELDS, $text),
            'project_id' => ['sometimes', 'nullable', 'string', 'max:26'],
            'hint_level' => ['sometimes', Rule::in(AssistPrep::HINT_LEVELS)],
            'mode' => ['sometimes', Rule::in(AssistPrep::MODES)],
            'language_help' => ['sometimes', Rule::in(AssistPrep::LANGUAGE_HELP)],
            'scheduled_at' => ['sometimes', 'nullable', 'date'],
            'status' => ['sometimes', Rule::in(AssistPrep::STATUSES)],
            'my_name' => ['sometimes', 'nullable', 'string', 'max:100'],
            'use_project' => ['sometimes', 'boolean'],
            'keep' => ['sometimes', 'boolean'],
        ];
    }

    /** @param  array<string, mixed>  $data */
    private function fill(Request $request, AssistPrep $prep, array $data): void
    {
        foreach (AssistPrep::TEXT_FIELDS as $field) {
            if (array_key_exists($field, $data)) {
                $value = is_string($data[$field]) ? trim($data[$field]) : null;
                $prep->setAttribute($field, $value === '' ? null : $value);
            }
        }
        if (array_key_exists('my_name', $data)) {
            $name = is_string($data['my_name']) ? trim($data['my_name']) : '';
            $prep->my_name = $name === '' ? null : $name;
        }
        foreach (['use_project', 'keep'] as $flag) {
            if (array_key_exists($flag, $data)) {
                $prep->setAttribute($flag, (bool) $data[$flag]);
            }
        }
        if (array_key_exists('scheduled_at', $data)) {
            $prep->scheduled_at = $data['scheduled_at'] !== null ? now()->parse((string) $data['scheduled_at'])->utc() : null;
        }
        if (array_key_exists('project_id', $data)) {
            $prep->client_id = $data['project_id'] === null ? null : $this->project($request, (string) $data['project_id']);
        }
    }

    /** A project of the device's workspace, or 404. */
    private function project(Request $request, string $id): string
    {
        // The person's own project in this workspace: a teammate's is as unknown as any other (projects are private, v1.5).
        $device = $this->device($request);
        $exists = Client::query()->withoutGlobalScope(WorkspaceScope::class)->where('workspace_id', $device->workspace_id)
            ->where('user_id', $device->user_id)->whereKey($id)->exists();
        if (! $exists) {
            throw new NotFoundHttpException;
        }

        return $id;
    }

    /** @return Builder<AssistPrep> */
    private function query(Request $request): Builder
    {
        $device = $this->device($request);

        return AssistPrep::query()->withoutGlobalScope(WorkspaceScope::class)->where('workspace_id', $device->workspace_id)->where('user_id', $device->user_id);
    }

    private function find(Request $request, string $id): AssistPrep
    {
        $prep = $this->query($request)->find($id);
        if (! $prep instanceof AssistPrep) {
            throw new NotFoundHttpException;
        }

        return $prep;
    }

    private function device(Request $request): Device
    {
        /** @var Device $device */
        $device = $request->user();

        return $device;
    }
}
