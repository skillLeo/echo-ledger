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
 * says why instead: `409 keep_nothing`. It looks only after a 404, so every other request costs nothing more. The Call
 * Assistant keeps what it hears, so it does not start on a device that reads such a call: only with a normal recording
 * of its own, or as Practice, which hears no call.
 */
final class RefuseUnsavedCalls
{
    public function __construct(private readonly UnsavedCalls $calls) {}

    public function handle(Request $request, Closure $next): Response
    {
        $device = $request->user();
        $response = $device instanceof Device && $request->routeIs('api.assist.sessions.store') && ! $request->boolean('practice')
            && ! $request->filled('recording_session_id') ? $this->startAssist($device, $request, $next) : $next($request);
        if ($response->getStatusCode() !== 404 || $request->isMethodSafe() || ! $device instanceof Device) {
            return $response;
        }
        foreach ([...array_values($request->route()->parameters()), $request->input('recording_session_id')] as $id) {
            if (is_string($id) && $this->calls->find($device, $id) !== null) {
                throw UnsavedCalls::refusal();
            }
        }

        return $response;
    }

    /**
     * Starts the Call Assistant unless the device reads a call without saving it. Where such a call can start, none does
     * until the assistant's own start is done.
     */
    private function startAssist(Device $device, Request $request, Closure $next): Response
    {
        $start = fn (): Response => $this->calls->onDevice($device) ? throw UnsavedCalls::refusal() : $next($request);

        return $this->calls->offered($device) ? $this->calls->alone($device, $start) : $start();
    }
}
