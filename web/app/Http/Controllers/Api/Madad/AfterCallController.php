<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Madad;

use App\Http\Controllers\Controller;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\Device;
use App\Services\Madad\AfterCall;
use App\Services\UnsavedCalls;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /api/madad/calls/{recording}/after` (docs/MADAD_API.md, MM-04a): what the page after a call shows, for the person
 * who made the recording. A call read without saving has no recording: its app asks with the `client_ref` it gave the
 * call, and hears that nothing was kept.
 */
final class AfterCallController extends Controller
{
    public function __invoke(Request $request, UnsavedCalls $unsaved, string $recording): JsonResponse
    {
        /** @var Device $device */
        $device = $request->user();
        $own = ['workspace_id' => $device->workspace_id, 'user_id' => $device->user_id];
        $call = CaptureSession::query()->whereKey($recording)->where($own)->first();
        if ($call === null) {
            return self::answer($unsaved->find($device, $recording) !== null || $unsaved->remembers($device, $recording) ? AfterCall::KEPT_NOTHING : throw new NotFoundHttpException);
        }

        // A call filed in somebody else's project is not read for facts, and shows none of that project.
        return self::answer(AfterCall::of($call, $call->client_id === null ? null : Client::query()->whereKey($call->client_id)->where($own)->first()));
    }

    /** @param  array<string, mixed>  $page */
    private static function answer(array $page): JsonResponse
    {
        return response()->json($page)->header('Cache-Control', 'no-store, private');
    }
}
