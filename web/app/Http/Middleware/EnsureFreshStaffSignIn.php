<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\SessionGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * The admin panel opens on a sign-in from the last 12 hours, which for staff always asked for the two-step code.
 * "Keep me signed in" brings a browser back for months without one: such a browser signs in again before the admin panel
 * opens (the console stays as it is until then). Every sign-in notes in the session when and how it was made.
 */
final class EnsureFreshStaffSignIn
{
    public const SESSION = 'staff_sign_in';

    public const HOURS = 12;

    /** Flashed for the sign-in page, which says why. */
    public const AGAIN = 'staff_sign_in_again';

    /** Login: a sign-in (password, code, Google, passkey), or "Keep me signed in" bringing a browser back (no time). */
    public static function signedIn(Login $event): void
    {
        $guard = Auth::guard($event->guard);
        if ($guard instanceof SessionGuard) {
            // The session the sign-in itself is kept in.
            $guard->getSession()->put(self::SESSION, ['user' => $event->user->getAuthIdentifier(), 'at' => $guard->viaRemember() ? null : now()->getTimestamp()]);
        }
    }

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return $next($request);
        }
        // A session that noted nothing (one from before this check) signs in again too.
        $signIn = $request->session()->get(self::SESSION);
        $at = is_array($signIn) ? ($signIn['at'] ?? null) : null;
        if (is_array($signIn) && ($signIn['user'] ?? null) === $user->getAuthIdentifier() && is_int($at) && now()->getTimestamp() - $at <= self::HOURS * 3600) {
            return $next($request);
        }
        // Only this browser: logout() would give the account a new "Keep me signed in" token and so sign out its others.
        $guard = Filament::auth();
        if ($guard instanceof SessionGuard) {
            $guard->logoutCurrentDevice();
        } else {
            $guard->logout();
        }
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        $request->session()->flash(self::AGAIN, true);
        abort_unless($request->isMethod('GET') && ! $request->hasHeader('X-Livewire'), 403, 'Sign in again to open the admin panel.');

        return redirect()->guest(Filament::getPanel('app')->getLoginUrl() ?? '/app/login');
    }
}
