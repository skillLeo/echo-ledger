<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\SettingsRepository;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The browser's own time zone (Intl), sent once by a console page while the person has none (BrowserTimezone): kept
 * only then, so a zone chosen in Settings › Profile, or one kept before, is never replaced. Only IANA names PHP knows.
 */
final class BrowserTimezoneController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $zone = $request->input('zone');
        abort_unless(is_string($zone) && SettingsRepository::isTimezone($zone), 422);
        /** @var User $user */
        $user = $request->user('web');
        User::query()->whereKey($user->id)->whereNull('timezone')->update(['timezone' => $zone]);

        return response()->noContent();
    }
}
