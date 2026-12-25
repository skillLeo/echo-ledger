<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Madad;

use App\Http\Controllers\Controller;
use App\Services\Madad\CallKeys;
use Illuminate\Http\JsonResponse;

/** `GET /api/internal/madad/call-keys` (docs/MADAD_API.md): the public keys the relay checks the tickets of calls with. */
final class CallKeysController extends Controller
{
    public function __invoke(CallKeys $keys): JsonResponse
    {
        return response()->json(['keys' => $keys->give()])->header('Cache-Control', 'no-store, private');
    }
}
