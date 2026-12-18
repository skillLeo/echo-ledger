<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\AppFeedbackRequest;
use App\Models\Device;
use App\Services\Feedback\AppFeedbacks;
use Illuminate\Http\JsonResponse;

/**
 * POST /api/v1/feedback (PR-H09): "Send feedback" from the phone or computer app. Body: `message` (1 to 2000
 * characters), optional `kind` (idea | problem | other, default other) and `app_version` (at most 40). 201
 * `{"id": "<ulid>"}`; 422 `validation_failed` on bad input; 10 an hour per person (429 `too_many_attempts`). The token
 * decides the person and the platform: any id in the body is ignored.
 */
final class AppFeedbackController extends Controller
{
    public function __invoke(AppFeedbackRequest $request, AppFeedbacks $feedback): JsonResponse
    {
        $device = $request->user();
        abort_unless($device instanceof Device, 401);
        /** @var array{message: string, kind?: string|null, app_version?: string|null} $data */
        $data = $request->validated();

        return response()->json(['id' => $feedback->record($device->user, $device, $data)->id], 201);
    }
}
