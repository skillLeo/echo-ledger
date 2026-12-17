<?php

declare(strict_types=1);

namespace App\Http\Controllers\Connector;

use App\Exceptions\ApiError;
use App\Models\User;
use App\Services\Accounts\AccountProof;
use App\Services\Accounts\WebProof;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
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
        $back = (string) ($data['back'] ?? '');
        $back = str_starts_with($back, '/oauth/authorize?') ? url($back) : $back;

        return redirect()->to(str_starts_with($back, url('/oauth/authorize').'?') ? $back : url('/app'));
    }

    private static function value(string $kind, #[SensitiveParameter] string $value): string
    {
        return $kind === 'password' ? $value : trim($value);
    }
}
