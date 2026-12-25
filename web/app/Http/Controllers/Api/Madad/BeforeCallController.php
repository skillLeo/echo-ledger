<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Madad;

use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\Device;
use App\Services\Madad\Pack\BeforeCall;
use App\Services\Madad\Pack\NameForms;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** `GET /api/madad/projects/{project}/before` (docs/MADAD_API.md): what the page before a call shows of the person's own project. */
final class BeforeCallController extends Controller
{
    public function __invoke(Request $request, string $project): JsonResponse
    {
        /** @var Device $device */
        $device = $request->user();
        $own = Client::query()->whereKey($project)->where('workspace_id', $device->workspace_id)->where('user_id', $device->user_id)->first()
            ?? throw new NotFoundHttpException;
        NameForms::wanted($own);

        return response()->json(BeforeCall::of($own))->header('Cache-Control', 'no-store, private');
    }
}
