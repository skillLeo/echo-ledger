<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Device;
use App\Support\AppVersionHeader;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Keeps a device's app version current (since 2.0.0-am): an app updated in place sends its new `X-App-Version` and the
 * device row follows, without signing in again. Written only when it changed, and at most once per device every ten
 * minutes, so a busy device never writes on every call. A failure here is reported, never answered.
 */
final class RecordAppVersion
{
    public const THROTTLE_SECONDS = 600;

    public function handle(Request $request, Closure $next): Response
    {
        try {
            $this->record($request);
        } catch (Throwable $e) {
            report($e);
        }

        return $next($request);
    }

    private function record(Request $request): void
    {
        $device = $request->user();
        if (! $device instanceof Device) {
            return;
        }
        $version = AppVersionHeader::of($request);
        if ($version === null || $version === $device->app_version) {
            return;
        }
        if (! Cache::add(self::cacheKey($device), true, self::THROTTLE_SECONDS)) {
            return;
        }
        // Written by query, so a failed write leaves the device in memory as it was for the rest of the call.
        Device::query()->withoutGlobalScopes()->whereKey($device->getKey())->update(['app_version' => $version]);
        $device->forceFill(['app_version' => $version])->syncOriginalAttribute('app_version');
    }

    public static function cacheKey(Device $device): string
    {
        return "device:{$device->id}:app-version-written";
    }
}
