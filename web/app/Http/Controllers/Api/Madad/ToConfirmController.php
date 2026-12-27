<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Madad;

use App\Http\Controllers\Controller;
use App\Models\CaptureSession;
use App\Models\Device;
use App\Services\Madad\ComparedAfterCall;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** `/api/madad/calls/{session}/to-confirm` (docs/MADAD_API.md): what a call left to check, and what its person says about it. */
final class ToConfirmController extends Controller
{
    public function __construct(private readonly ComparedAfterCall $compared) {}

    public function index(Request $request, string $session): JsonResponse
    {
        return self::answered($this->compared->of(self::recording($request, $session)));
    }

    public function update(Request $request, string $session, string $point): JsonResponse
    {
        $recording = self::recording($request, $session);
        $right = $request->validate(['right' => ['present', 'nullable', 'string', Rule::in(ComparedAfterCall::RIGHT)]])['right'];

        return self::answered($this->compared->answer($recording, $point, $right));
    }

    private static function recording(Request $request, string $session): CaptureSession
    {
        /** @var Device $device */
        $device = $request->user();

        return CaptureSession::query()->where('workspace_id', $device->workspace_id)->where('user_id', $device->user_id)->findOrFail($session);
    }

    /** @param  array<string, mixed>  $list */
    private static function answered(array $list): JsonResponse
    {
        return response()->json($list)->header('Cache-Control', 'no-store, private');
    }
}
