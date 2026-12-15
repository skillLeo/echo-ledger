<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Services\Entitlements\PlanChange;
use App\Services\Entitlements\UpgradeRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Since 2.0.0-ap (docs/API.md "Changing plan"): what moving to another plan would do, for the device's own person in
 * its workspace only; asking for it stays `POST /api/upgrade-requests`. The owner or an admin may cancel the change
 * waiting to start in the workspace.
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

    /**
     * POST /api/v1/plan-change/cancel — `sessions:write`: the change waiting to start in the device's workspace is
     * cancelled (`200 {"data": <the request>}`); `403 not_allowed`, `404 not_found`, `409 plan_change_started`.
     */
    public function cancel(Request $request, UpgradeRequests $requests): JsonResponse
    {
        /** @var Device $device */
        $device = $request->user();

        return response()->json(['data' => $requests->payload($requests->cancelWaiting((int) $device->workspace_id, $device->user))]);
    }
}
