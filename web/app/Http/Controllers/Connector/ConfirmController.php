<?php

declare(strict_types=1);

namespace App\Http\Controllers\Connector;

use App\Exceptions\ApiError;
use App\Models\User;
use App\Services\Accounts\AccountProof;
use App\Services\Accounts\WebProof;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use SensitiveParameter;

/**
 * "Confirm it's you" before connecting Claude or ChatGPT (QA-H03 follow-up): the proof AccountProof accepts for the
 * account (wrong tries count like failed sign-ins), then back to the Allow page. Only an address of this server's own
 * consent page is followed back.
 */
final class ConfirmController
{
    public function __invoke(Request $request, AccountProof $proof): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);
        $data = $request->validate(['proof' => ['required', 'string', 'max:255'], 'back' => ['nullable', 'string', 'max:4096']]);
        $kind = AccountProof::accepts($user)[0] ?? 'password';
        try {
            $proof->check($user, [$kind => self::value($kind, (string) $data['proof'])]);
        } catch (ApiError $e) {
            return back()->withErrors(['proof' => __($e->getMessage())]);
        }
        WebProof::remember();

        return redirect()->to(self::back((string) ($data['back'] ?? '')));
    }

    /** "Email me a code" for an account with no password and no two-step (5 an hour), then back to the page. */
    public function sendCode(Request $request, AccountProof $proof): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);
        $back = self::back((string) $request->input('back', ''));
        if ((AccountProof::accepts($user)[0] ?? null) !== 'email_code') {
            return redirect()->to($back);
        }
        $sent = RateLimiter::attempt('web-proof-code:'.$user->id, 5, fn () => $proof->sendCode($user), 3600);

        return $sent === false
            ? redirect()->to($back)->withErrors(['proof' => __('Use the last code we sent, or try again in an hour.')])
            : redirect()->to($back)->with('connector.code_sent', true);
    }

    /** Only this server's own consent page, never another address. */
    private static function back(string $back): string
    {
        $back = str_starts_with($back, '/oauth/authorize?') ? url($back) : $back;

        return str_starts_with($back, url('/oauth/authorize').'?') ? $back : url('/app');
    }

    private static function value(string $kind, #[SensitiveParameter] string $value): string
    {
        return $kind === 'password' ? $value : trim($value);
    }
}
