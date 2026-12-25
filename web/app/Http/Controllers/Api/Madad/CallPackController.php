<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Madad;

use App\Enums\SessionStatus;
use App\Http\Controllers\Controller;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\User;
use App\Services\InterfaceFlags;
use App\Services\Madad\Pack\CallPack;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `POST /api/internal/madad/calls/pack` (docs/MADAD_API.md): the call pack for the relay, for a call that runs now and the
 * project the person picked for it. Nobody is signed in here, so the workspace and the person are read from the call's
 * own row, and the project must be made by that person in that workspace. Anything else is not found.
 *
 * The project is always named. The one a call was filed in by its number, its name or a rule never opens by itself:
 * somebody else can have that name on the screen.
 */
final class CallPackController extends Controller
{
    public function __invoke(Request $request, InterfaceFlags $flags): JsonResponse
    {
        $asked = $request->validate(['call' => ['required', 'string', 'max:64'], 'file_id' => ['required', 'string', 'max:64']]);
        $call = CaptureSession::acrossPeople()->whereKey($asked['call'])->where('status', SessionStatus::Recording)->whereNull('ended_at')->first();
        $person = $call === null ? null : User::query()->find($call->user_id);
        if ($call === null || $person === null || ! $flags->active(InterfaceFlags::MD_CHECK, $person, (int) $call->workspace_id)) {
            throw new NotFoundHttpException;
        }
        $file = Client::acrossPeople()->whereKey($asked['file_id'])->where('workspace_id', $call->workspace_id)->where('user_id', $call->user_id)->first()
            ?? throw new NotFoundHttpException;

        return response()->json(CallPack::of($file))->header('Cache-Control', 'no-store')->setEncodingOptions(JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
