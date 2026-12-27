<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Madad;

use App\Http\Controllers\Controller;
use App\Jobs\CompareAfterCallJob;
use App\Models\CaptureSession;
use App\Models\Device;
use App\Services\Madad\CallLines;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * `PUT /api/madad/calls/{session}/lines` (docs/MADAD_API.md): the app sends the last record of every line once, when the
 * call is over and its live captions are here.
 */
final class CallLinesController extends Controller
{
    public function __invoke(Request $request, CallLines $lines, string $session): JsonResponse
    {
        /** @var Device $device */
        $device = $request->user();
        $recording = CaptureSession::query()->where('workspace_id', $device->workspace_id)->where('user_id', $device->user_id)->findOrFail($session);
        $kept = $lines->keep($recording, (string) $request->getContent());
        if ($kept['kept']) {
            CompareAfterCallJob::dispatch($recording->id);
        }

        return response()->json(['lines' => $kept['lines'], 'contract' => $kept['contract']], $kept['kept'] ? 201 : 200)->header('Cache-Control', 'no-store, private');
    }
}
