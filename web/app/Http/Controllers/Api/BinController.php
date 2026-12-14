<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Exceptions\ApiError;
use App\Http\Controllers\Controller;
use App\Http\Resources\LibraryItemResource;
use App\Models\CaptureSession;
use App\Models\Device;
use App\Services\Retention\RetentionChoice;
use App\Services\RetentionPolicy;
use App\Services\Workspaces\Workspaces;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** The 48-hour undo bin and the storage meter for device apps (since v1.1, plan B17). */
final class BinController extends Controller
{
    public function __construct(private readonly RetentionPolicy $policy) {}

    /** GET /api/bin */
    public function index(Request $request): JsonResponse
    {
        $workspaceId = $this->device($request)->workspace_id;
        $row = fn (CaptureSession $s, bool $audioOnly): array => [
            'id' => $s->id,
            'title' => $s->displayTitle(),
            'client' => $s->client ? ['id' => $s->client->id, 'name' => $s->client->name] : null,
            'started_at' => $s->started_at->toAtomString(),
            'duration_ms' => $s->duration_ms,
            'deleted_at' => ($audioOnly ? $s->audio_deleted_at : $s->deleted_at)?->toAtomString(),
            'erase_at' => ($audioOnly ? $s->audio_deleted_at : $s->deleted_at)?->copy()->addHours(CaptureSession::binHours())->toAtomString(),
            // Since 2.0.0-al (STO-A): only its audio is in Trash (retention's "Audio only"); the recording and its text stay.
            'audio_only' => $audioOnly,
        ];
        $items = $this->policy->bin($workspaceId)->map(fn (CaptureSession $s): array => $row($s, false))
            ->concat($this->policy->audioBin($workspaceId)->map(fn (CaptureSession $s): array => $row($s, true)))
            ->sortByDesc('deleted_at');

        return response()->json(['data' => $items->values()]);
    }

    /** POST /api/sessions/{id}/restore */
    public function restore(Request $request, string $id): JsonResponse
    {
        $binned = $this->binned($request, $id);
        app(Workspaces::class)->assertCanDeleteSession($this->device($request)->user, $binned);
        $session = $this->policy->restore($binned);
        $session->load(['device', 'client', 'transcripts', 'markers:id,capture_session_id,tag,at_ms', 'labels']);

        return response()->json(['data' => (new LibraryItemResource($session))->resolve($request)]);
    }

    /** DELETE /api/bin/{id}: erase now instead of after 48 hours. */
    public function destroy(Request $request, string $id): Response
    {
        $binned = $this->binned($request, $id);
        app(Workspaces::class)->assertCanDeleteSession($this->device($request)->user, $binned);
        $this->policy->deleteNow($binned);

        return response()->noContent();
    }

    /** GET /api/storage */
    public function storage(Request $request): JsonResponse
    {
        return response()->json([
            ...$this->policy->storage($this->device($request)->workspace_id),
            // Since 2.0.0-al (STO-A): the person's own (their choice, held to the plan); 0 = never deleted.
            'retention_days' => app(RetentionChoice::class)->effectiveDays($this->device($request)->user, $this->device($request)->workspace_id) ?? 0,
        ]);
    }

    private function binned(Request $request, string $id): CaptureSession
    {
        $session = CaptureSession::onlyTrashed()->where('workspace_id', $this->device($request)->workspace_id)->where('user_id', $this->device($request)->user_id)->find($id)
            // Since 2.0.0-al (STO-A): a recording whose audio only retention moved to Trash.
            ?? CaptureSession::query()->where('workspace_id', $this->device($request)->workspace_id)->where('user_id', $this->device($request)->user_id)->whereNotNull('audio_deleted_at')->find($id);
        if (! $session instanceof CaptureSession) {
            throw new ApiError(404, 'session_not_found', 'Session not found.');
        }

        return $session;
    }

    private function device(Request $request): Device
    {
        /** @var Device $device */
        $device = $request->user();

        return $device;
    }
}
