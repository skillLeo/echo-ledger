<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Device;
use App\Services\InterfaceFlags;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The sidebar's routes exist only for a person the `sidebar_custom` interface flag is on for (contract 2.0.0-cg): for
 * everyone else they answer `404 not_found`, as a route that is not there (as EnsureCallRules does).
 */
final class EnsureSidebarCustom
{
    public function handle(Request $request, Closure $next): Response
    {
        $device = $request->user();
        if (! $device instanceof Device || ! app(InterfaceFlags::class)->active(InterfaceFlags::SIDEBAR_CUSTOM, $device->user, $device->workspace_id)) {
            throw new NotFoundHttpException;
        }

        return $next($request);
    }
}
