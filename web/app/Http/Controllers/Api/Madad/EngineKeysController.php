<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Madad;

use App\Http\Controllers\Controller;
use App\Services\Madad\EngineKeys;
use Illuminate\Http\JsonResponse;

/** `GET /api/internal/madad/engine-keys` (docs/MADAD_API.md): the companies' keys for calls, for the relay alone. */
final class EngineKeysController extends Controller
{
    public function __invoke(EngineKeys $keys): JsonResponse
    {
        return response()->json(['keys' => (object) $keys->give()])->header('Cache-Control', 'no-store, private');
    }
}
