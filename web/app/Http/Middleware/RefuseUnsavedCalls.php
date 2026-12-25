<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Device;
use App\Services\UnsavedCalls;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A call read without saving is no recording, so a request that would keep something of it finds nothing (404). This
 * says why instead: `409 keep_nothing`. It looks only after a 404, so every other request costs nothing more.
 */
final class RefuseUnsavedCalls
{
    public function __construct(private readonly UnsavedCalls $calls) {}

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $device = $request->user();
        if ($response->getStatusCode() !== 404 || $request->isMethodSafe() || ! $device instanceof Device) {
            return $response;
        }
        foreach ([$request->route('id'), $request->input('recording_session_id')] as $id) {
            if (is_string($id) && $this->calls->find($device, $id) !== null) {
                throw UnsavedCalls::refusal();
            }
        }

        return $response;
    }
}
