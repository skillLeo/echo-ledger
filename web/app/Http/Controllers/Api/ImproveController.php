<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Exceptions\ApiError;
use App\Http\Controllers\Controller;
use App\Models\CaptureSession;
use App\Models\Device;
use App\Models\RetranscribeJob;
use App\Services\TranscriptImprover;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * Improve a transcript and its versions (since 2.1, RTX-01; docs/API.md "Improve a transcript"). The recording is the
 * person's own, as for Re-transcribe as.
 */
final class ImproveController extends Controller
{
    /**
     * POST /api/sessions/{id}/improve — `{"language": "ur" | "auto" | null, "speakers": "auto" | 2 | 3}`, both optional
     * (no language: the recording's own). 202 with the job started, or 200 with the one already waiting or running.
     */
    public function store(Request $request, string $id): JsonResponse
    {
        $session = $this->ownSession($request, $id);
        $data = $request->validate([
            'language' => ['sometimes', 'nullable', 'string', 'max:16'],
            'speakers' => ['sometimes', 'nullable', Rule::in(['auto', 2, 3, '2', '3'])],
        ]);
        $choice = [];
        if (array_key_exists('language', $data)) {
            $choice['language'] = $data['language'];
        }
        $speakers = $data['speakers'] ?? null;
        $choice['speakers'] = is_numeric($speakers) ? (int) $speakers : null;
        try {
            [$job, $started] = app(TranscriptImprover::class)->start($session, $choice);
        } catch (ApiError $e) {
            throw $e; // an audio-only recording answers as Transcribe does (budget_exceeded, needs_transcription_key)
        } catch (LockTimeoutException) {
            throw new ApiError(409, 'busy', 'This recording is being improved already. Try again in a moment.');
        } catch (RuntimeException $e) {
            throw new ApiError(409, 'cannot_retranscribe', $e->getMessage());
        }

        return response()->json(['job' => $job->toApi()], $started ? 202 : 200);
    }

    /** GET /api/sessions/{id}/improve — the newest job (waiting, running or finished), or `{"job": null}`. */
    public function show(Request $request, string $id): JsonResponse
    {
        $job = app(TranscriptImprover::class)->latest($this->ownSession($request, $id));

        return response()->json(['job' => $job?->toApi()]);
    }

    /** DELETE /api/sessions/{id}/improve — stops the waiting or running job; the transcript stays as it was. */
    public function destroy(Request $request, string $id): JsonResponse
    {
        $improver = app(TranscriptImprover::class);
        $job = $improver->running($this->ownSession($request, $id));
        if (! $job instanceof RetranscribeJob) {
            throw new ApiError(409, 'not_running', 'Nothing is being improved for this recording.');
        }
        try {
            $job = $improver->cancel($job);
        } catch (RuntimeException $e) {
            throw new ApiError(409, 'cannot_cancel', $e->getMessage());
        }

        return response()->json(['job' => $job->toApi()]);
    }

    /** GET /api/sessions/{id}/versions — the transcript and its earlier versions, the current one first. */
    public function versions(Request $request, string $id): JsonResponse
    {
        return response()->json(['versions' => app(TranscriptImprover::class)->versions($this->ownSession($request, $id))]);
    }

    /** POST /api/sessions/{id}/versions/{transcript}/use — that version becomes the recording's transcript again. */
    public function useVersion(Request $request, string $id, string $transcript): JsonResponse
    {
        $session = $this->ownSession($request, $id);
        $improver = app(TranscriptImprover::class);
        try {
            $improver->useVersion($session, $transcript);
        } catch (RuntimeException $e) {
            throw $e->getMessage() === 'busy'
                ? new ApiError(409, 'busy', 'Wait until the transcript is improved, or stop it, then switch versions.')
                : new ApiError(404, 'not_found', 'That version is not kept any more.');
        }

        return response()->json(['versions' => $improver->versions($session->refresh())]);
    }

    private function ownSession(Request $request, string $id): CaptureSession
    {
        /** @var Device $device */
        $device = $request->user();

        return CaptureSession::query()->where('workspace_id', $device->workspace_id)->where('user_id', $device->user_id)->findOrFail($id);
    }
}
