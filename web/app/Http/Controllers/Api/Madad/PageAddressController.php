<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Madad;

use App\Http\Controllers\Controller;
use App\Http\Middleware\OwnWindow;
use App\Models\Device;
use App\Services\Madad\Checking\CheckPage;
use App\Services\Madad\Window\PagePass;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * POST /api/madad/calls/{session}/page-address: the app of the person asks for the one address that opens Check of this call in a window of
 * its own (AG-17, docs/MADAD_API.md). The secret stands behind the "#", so that it is in no log of any server.
 */
final class PageAddressController extends Controller
{
    public function __invoke(Request $request, string $session): JsonResponse
    {
        /** @var Device $device */
        $device = $request->user();
        $proof = $request->validate(['proof' => ['required', 'string', 'regex:/^[0-9a-f]{64}$/D']])['proof'];
        $token = $device->currentAccessToken();
        CheckPage::of($session, $device->user, (int) $device->workspace_id) ?? throw new NotFoundHttpException;

        return response()->json(['page' => OwnWindow::PATH.'#'.PagePass::give($device, $token instanceof PersonalAccessToken ? (int) $token->getKey() : 0, $session, $proof), 'seconds' => PagePass::SECONDS])
            ->header('Cache-Control', 'no-store, private');
    }
}
