<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Madad;

use App\Exceptions\ApiError;
use App\Http\Controllers\Controller;
use App\Services\Madad\CallsThatMustStop;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** `POST /api/internal/madad/calls/must-stop` (docs/MADAD_API.md): the relay names its running calls and hears which must stop. */
final class CallsThatMustStopController extends Controller
{
    public function __invoke(Request $request, CallsThatMustStop $calls): JsonResponse
    {
        $asked = $request->json('calls');
        // Looked at in one go: a validation rule for each of 1,000 entries takes longer than the whole answer.
        if (! is_array($asked) || ! array_is_list($asked) || count($asked) > CallsThatMustStop::MAX
            || ! array_all($asked, static fn (mixed $id): bool => is_string($id) && preg_match('/^[0-9A-Za-z]{1,64}$/D', $id) === 1)) {
            throw new ApiError(422, 'validation_failed', 'Send "calls": a list of at most '.CallsThatMustStop::MAX.' ids.');
        }

        return response()->json($calls->among($asked))->header('Cache-Control', 'no-store, private');
    }
}
