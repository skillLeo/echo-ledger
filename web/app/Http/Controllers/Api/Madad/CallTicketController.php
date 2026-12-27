<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Madad;

use App\Exceptions\ApiError;
use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Services\Madad\CallTicket;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * `POST /api/madad/calls/{session}/ticket` (docs/MADAD_API.md): the ticket with which the app sends one captioned call to
 * the relay, and each new one while the call goes on.
 */
final class CallTicketController extends Controller
{
    /** A language tag as the captions use it: `ar`, `ar-AE`, `ur-Latn`. */
    private const LANGUAGE = 'regex:/^[a-z]{2,3}(-[A-Z][a-z]{3})?(-([A-Z]{2}|\d{3}))?$/D';

    public function __invoke(Request $request, CallTicket $tickets, string $session): JsonResponse
    {
        /** @var Device $device */
        $device = $request->user();
        // Each ticket locks its person's row, so the limit is the person's, whatever device they ask from.
        $limit = 'madad-call-ticket:'.$device->user_id;
        if (! RateLimiter::attempt($limit, (int) config('madad.MA-04d.tickets_per_minute'), static fn (): bool => true)) {
            throw new ApiError(429, 'rate_limited', 'Too many tickets. Try again in a minute.', headers: ['Retry-After' => (string) max(1, RateLimiter::availableIn($limit))]);
        }
        $asked = $request->validate([
            'file_id' => ['sometimes', 'nullable', 'string', 'max:64'],
            'file_v' => ['sometimes', 'integer:strict', 'min:0'],
            'file_ms' => ['sometimes', 'integer:strict', 'min:0'],
            'langs' => ['sometimes', 'array:me,them'],
            'langs.me' => ['sometimes', 'nullable', 'string', self::LANGUAGE],
            'langs.them' => ['sometimes', 'nullable', 'string', self::LANGUAGE],
        ]);

        return response()->json($tickets->for($device, $session, $asked))->header('Cache-Control', 'no-store, private');
    }
}
