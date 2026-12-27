<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Device;
use App\Models\User;
use App\Services\InterfaceFlags;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The first lock of every Madad address (App\Providers\MadadServiceProvider): 404 while the door is shut, so shutting it
 * needs no new route cache. With flags (`EnsureMadadOpen:md_window`, or `:gt_captions,md_window` for any one of them), after
 * the sign-in: also 404 while they are off for the person asking, in the workspace they ask from. The relay's and the public pages' addresses have nobody signed
 * in, so their cards ask the flag for the person whose call or link it is.
 */
final class EnsureMadadOpen
{
    public function handle(Request $request, Closure $next, string ...$flags): Response
    {
        if (config('madad.open') !== true || ($flags !== [] && ! self::on($flags, $request->user()))) {
            throw new NotFoundHttpException;
        }

        return $next($request);
    }

    /** @param  array<string>  $flags */
    private static function on(array $flags, mixed $asking): bool
    {
        $user = $asking instanceof Device ? $asking->user : $asking;
        foreach ($flags as $flag) {
            if ($user instanceof User && app(InterfaceFlags::class)->active($flag, $user, $asking instanceof Device ? $asking->workspace_id : null)) {
                return true;
            }
        }

        return false;
    }
}
