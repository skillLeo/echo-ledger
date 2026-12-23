<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Exceptions\ApiError;
use App\Models\Device;
use App\Support\Company;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The suspend switch on the device API (since v1.6, P1.5): a suspended account's devices keep their tokens but every
 * call is `403 account_suspended`, until the super admin lifts it.
 */
final class EnsureNotSuspended
{
    /** Since launch (2.3, PR-M10) it names our support address, not "the owner of this server". */
    public const MESSAGE = 'This account is suspended. To ask why, write to us at :email.';

    /** MESSAGE with the support address, in the request's language. */
    public static function message(): string
    {
        return __(self::MESSAGE, ['email' => Company::supportEmail()]);
    }

    public function handle(Request $request, Closure $next): Response
    {
        $device = $request->user();
        // The device's person, loaded once for the request (the routes after this read the same relation).
        if ($device instanceof Device && $device->user->isSuspended()) {
            throw new ApiError(403, 'account_suspended', self::message());
        }

        return $next($request);
    }
}
