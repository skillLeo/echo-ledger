<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\BrowserNotifications;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The console page's check for its browser notifications (PARITY 95, App\Services\BrowserNotifications): the person's
 * newest unread items of the kinds they have on, or null while they are off (the page's script then stops asking).
 * Its own check, every 30 seconds from each console tab, so it works whichever frame draws the bell.
 */
final class BrowserNotificationsController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $user = $request->user('web');

        // A real null while off (Laravel's json() would send {} for it).
        return JsonResponse::fromJsonString(json_encode(BrowserNotifications::fresh($user instanceof User ? $user : null), JSON_THROW_ON_ERROR))
            ->header('Cache-Control', 'no-store, private');
    }
}
