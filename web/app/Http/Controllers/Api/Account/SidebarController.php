<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Account;

use App\Exceptions\ApiError;
use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\User;
use App\Services\Sidebar\SidebarLayout;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The person's own sidebar from the apps (contract 2.0.0-cg, docs/API.md "Customizing the sidebar"): the same on every
 * device and in the web console, only while `sidebar_custom` is on for them (EnsureSidebarCustom).
 */
final class SidebarController extends Controller
{
    public function __construct(private readonly SidebarLayout $sidebar) {}

    /** GET /api/settings/sidebar — `config:read`. */
    public function show(Request $request): JsonResponse
    {
        $device = $this->device($request);

        return response()->json($this->sidebar->payload($this->owner($device), (int) $device->workspace_id));
    }

    /** PUT /api/settings/sidebar {order?, hidden?, names?, seen?, phone_tabs?, reset?} — `sessions:write`; answers as GET. */
    public function update(Request $request): JsonResponse
    {
        $device = $this->device($request);
        $user = $this->owner($device);
        $this->sidebar->update($user, (int) $device->workspace_id, $request->json()->all());

        return response()->json($this->sidebar->payload($user, (int) $device->workspace_id));
    }

    private function device(Request $request): Device
    {
        $device = $request->user();
        if (! $device instanceof Device) {
            throw new ApiError(401, 'unauthenticated', 'Unauthenticated.');
        }

        return $device;
    }

    private function owner(Device $device): User
    {
        return User::query()->findOrFail($device->user_id);
    }
}
