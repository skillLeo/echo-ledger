<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Account;

use App\Exceptions\ApiError;
use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\User;
use App\Services\Retention\RetentionChoice;
use App\Support\Api\FieldErrors;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Settings › Storage › "Keep recordings for" and "What to delete" from the apps (STO-A, docs/API.md "Keeping
 * recordings"): the person's own setting, the same on every device.
 */
final class RetentionController extends Controller
{
    /** GET /api/settings/retention — `config:read`. */
    public function show(Request $request): JsonResponse
    {
        $device = $this->device($request);

        return response()->json($this->choice()->payload($this->owner($device), (int) $device->workspace_id));
    }

    /** PUT /api/settings/retention {"days"?, "scope"?} — `sessions:write`; answers as GET. */
    public function update(Request $request): JsonResponse
    {
        $device = $this->device($request);
        $user = $this->owner($device);
        $this->choice()->set($user, (int) $device->workspace_id, $request->only(['days', 'scope']));

        return response()->json($this->choice()->payload($user->refresh(), (int) $device->workspace_id));
    }

    /** GET /api/settings/retention/preview?days=&scope= — `config:read`: what that choice would move to Trash now. */
    public function preview(Request $request): JsonResponse
    {
        $data = FieldErrors::validate($request->query(), [
            'days' => ['present', 'nullable', 'integer', 'min:0', 'max:'.RetentionChoice::MAX_DAYS],
            'scope' => ['nullable', 'in:audio,all'],
        ]);
        $user = $this->owner($this->device($request));
        $scope = is_string($data['scope'] ?? null) ? $data['scope'] : RetentionChoice::scope($user);
        $days = $data['days'] === null ? null : (int) $data['days'];

        return response()->json($this->choice()->preview($user, $days, $scope));
    }

    /** Made for each call: the plan it reads is the one of this request. */
    private function choice(): RetentionChoice
    {
        return app(RetentionChoice::class);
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
