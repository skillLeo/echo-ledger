<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Madad;

use App\Enums\SourceApp;
use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Services\Madad\WhoIsOnTheCall;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * `POST /api/madad/calls/who` (docs/MADAD_API.md, MM-16b): what stands first in the list a person picks from. A POST, because
 * a name or a number in an address would stand in every server's log. It keeps nothing.
 */
final class WhoIsOnTheCallController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        /** @var array{name?: string|null, number?: string|null, title?: string|null, app?: string|null} $seen */
        $seen = $request->validate([
            'name' => ['sometimes', 'nullable', 'string', 'max:300'],
            'number' => ['sometimes', 'nullable', 'string', 'max:190'],
            'title' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'app' => ['sometimes', 'nullable', Rule::enum(SourceApp::class)],
        ]);
        /** @var Device $device */
        $device = $request->user();
        $who = new WhoIsOnTheCall((int) $device->workspace_id, (int) $device->user_id);

        return response()->json($who->find($seen['name'] ?? null, $seen['number'] ?? null, $seen['title'] ?? null, SourceApp::tryFrom($seen['app'] ?? '')))
            ->header('Cache-Control', 'no-store, private');
    }
}
