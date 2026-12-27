<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Madad;

use App\Http\Controllers\Controller;
use App\Services\Madad\CallNumbers;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** `POST /api/internal/madad/calls/numbers` (docs/MADAD_API.md): what one part of a call used, in counts and money. */
final class CallNumbersController extends Controller
{
    public function __invoke(Request $request, CallNumbers $numbers): JsonResponse
    {
        // The body as it was sent: the framework trims texts and makes empty ones null, and here a text is a fault.
        $counted = $numbers->take(json_decode($request->getContent(), true, 8));

        return response()->json(['counted' => $counted])->header('Cache-Control', 'no-store, private');
    }
}
