<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Middleware\EnsureNotSuspended;
use App\Services\AuditLog;
use App\Services\Passkeys;
use Filament\Facades\Filament;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * "Sign in with a passkey" on the console login page (plan B16). A verified passkey (with user verification) is
 * both factors, so the two-step code is not asked for. Both routes are throttled per IP.
 */
final class PasskeyLoginController extends Controller
{
    public function __construct(private readonly Passkeys $passkeys) {}

    /** POST /passkeys/login/options */
    public function options(): JsonResponse
    {
        return response()->json(json_decode($this->passkeys->loginOptions(), true, flags: JSON_THROW_ON_ERROR));
    }

    /** POST /passkeys/login */
    public function login(Request $request, AuditLog $audit): JsonResponse
    {
        $data = $request->validate(['credential' => ['required', 'array']]);
        $user = $this->passkeys->verifyLogin(json_encode($data['credential'], JSON_THROW_ON_ERROR));
        $panel = Filament::getPanel('app');
        // Since the pre-launch audit, as the password sign-in: a suspended account is told why, and stays out.
        if ($user !== null && $user->isSuspended()) {
            $audit->record('login_failed', $user->id, null, 'Sign-in with a passkey refused: the account is suspended');

            return response()->json(['message' => EnsureNotSuspended::message()], 422);
        }
        if ($user === null || ! $user->canAccessPanel($panel)) {
            $audit->record('login_failed', $user?->id, null, 'Sign-in with a passkey failed');

            return response()->json(['message' => __('That passkey could not sign you in. Try again or use your password.')], 422);
        }
        $request->session()->put('audit.passkey_login', true);
        Auth::guard('web')->login($user);
        $request->session()->regenerate();
        $audit->record('passkey_login', $user->id);

        // Back to where the sign-in was asked for (the apps' browser sign-in since v1.5), else the console.
        return response()->json(['redirect' => $request->session()->pull('url.intended', $panel->getUrl())]);
    }
}
