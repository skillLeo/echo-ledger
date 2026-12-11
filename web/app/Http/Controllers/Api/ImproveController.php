<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Exceptions\ApiError;
use App\Exceptions\RetranscribeRefused;
use App\Http\Controllers\Controller;
use App\Models\CaptureSession;
use App\Models\Device;
use App\Services\TranscriptImprover;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Improve a transcript and its versions (since 2.1, RTX-01; docs/API.md "Improve a transcript"). The recording is the
 * person's own, as for Re-transcribe as. Only the service's own refusals answer 409 or 404; anything else (a database
 * error) is a 500 like everywhere, never its text.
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
        // An audio-only recording answers as Transcribe does (ApiError: budget_exceeded, needs_transcription_key).
        [$job, $started] = $this->turn(fn (): array => app(TranscriptImprover::class)->start($session, $choice),
            'This recording is being improved already. Try again in a moment.');

        return response()->json(['job' => $job->toApi()], $started ? 202 : 200);
    }

    /**
     * GET /api/sessions/{id}/improve — the newest job (waiting, running or finished) or null, the plan minutes an
     * Improve would use (null: nothing is billed) and whether Speakers is used for this recording.
     */
    public function show(Request $request, string $id): JsonResponse
    {
        return response()->json(app(TranscriptImprover::class)->overview($this->ownSession($request, $id)));
    }

    /** DELETE /api/sessions/{id}/improve — stops the waiting or running job; the transcript stays as it was. */
    public function destroy(Request $request, string $id): JsonResponse
    {
        $session = $this->ownSession($request, $id);
        $job = $this->turn(fn () => app(TranscriptImprover::class)->cancel($session),
            'This recording is being changed right now. Try again in a moment.');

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
        $this->turn(fn () => $improver->useVersion($session, $transcript),
            'Wait until the transcript is improved, or stop it, then switch versions.');

        return response()->json(['versions' => $improver->versions($session->refresh())]);
    }

    /**
     * Runs [$work] on the recording's turn: another start, stop or switch of the same recording answers `409 busy`
     * ([$busy]); the service's refusals answer with their code (`not_found` as 404, the rest 409).
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    private function turn(callable $work, string $busy): mixed
    {
        try {
            return $work();
        } catch (LockTimeoutException) {
            throw new ApiError(409, 'busy', $busy);
        } catch (RetranscribeRefused $e) {
            throw new ApiError($e->errorCode === 'not_found' ? 404 : 409, $e->errorCode, $e->getMessage());
        }
    }

    private function ownSession(Request $request, string $id): CaptureSession
    {
        /** @var Device $device */
        $device = $request->user();

        return CaptureSession::query()->where('workspace_id', $device->workspace_id)->where('user_id', $device->user_id)->findOrFail($id);
    }
}
