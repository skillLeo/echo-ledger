<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Services\Entitlements\PlanChange;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Since 2.0.0-ap (docs/API.md "Changing plan"): what moving to another plan would do, for the device's own person in
 * its workspace only; asking for it stays `POST /api/upgrade-requests`.
 */
final class PlanChangeController extends Controller
{
    /** GET /api/v1/plan-change?plan= — `config:read`. */
    public function show(Request $request, PlanChange $change): JsonResponse
    {
        /** @var Device $device */
        $device = $request->user();
        $data = $request->validate(['plan' => ['required', 'string', 'max:32']]);
        $workspaceId = (int) $device->workspace_id;

        return response()->json(['data' => $change->preview($device->user, $workspaceId, $change->target($workspaceId, $data['plan']))]);
    }
}
