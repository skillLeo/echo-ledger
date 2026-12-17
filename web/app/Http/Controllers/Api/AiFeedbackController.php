<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\AiFeedbackRequest;
use App\Models\Device;
use App\Services\Feedback\AiFeedbacks;
use Illuminate\Http\JsonResponse;

/**
 * POST /api/v1/ai-feedback (PR-H08): a thumbs up or down on an AI answer, or a report of a bad one, from the phone or
 * computer app. Body: `surface` (ask | live_assist | practice), `client` (desktop | android | web), and `rating`
 * (up | down) and/or `reason` (wrong | harmful | offensive | other); optional `note` (at most 500 characters) and
 * `answer_excerpt` (at most 2000). 201 `{"id": "<ulid>"}`; 422 `validation_failed` on bad input; 30 a minute per person
 * (429). The token decides the person: any id in the body is ignored.
 */
final class AiFeedbackController extends Controller
{
    public function __invoke(AiFeedbackRequest $request, AiFeedbacks $feedback): JsonResponse
    {
        $device = $request->user();
        abort_unless($device instanceof Device, 401);
        /** @var array{surface: string, client: string, rating?: string|null, reason?: string|null, note?: string|null, answer_excerpt?: string|null} $data */
        $data = $request->validated();

        return response()->json(['id' => $feedback->record($device->user, $data)->id], 201);
    }
}
