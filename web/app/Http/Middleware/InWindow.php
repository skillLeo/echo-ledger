<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\Madad\Checking\CheckPage;
use App\Services\Madad\Window\PagePass;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * The lock of Check and Send in a window of the app (AG-17), in place of the web's sign-in: whoever came through the door may see the one
 * call their app asked for, and is signed in nowhere. Every request looks again whether that app is still signed in, in the same
 * workspace, with this person in it. The controllers behind it are those of the web and ask the same as there.
 */
final class InWindow
{
    /** What the door wrote into the session of the window: a pass without its proof. */
    public const PASS = 'madad_window';

    public function handle(Request $request, Closure $next): Response
    {
        $pass = PagePass::read($request->session()->get(self::PASS));
        $person = $pass?->person();
        abort_if($pass === null || $person === null, 401);
        self::be($person);
        abort_unless($pass->isOpen($person) && self::isOfThisCall($request, $pass, $person), 404);
        $request->attributes->set(self::PASS, $pass->call);

        return $next($request);
    }

    /** Whose requests are counted together: the limit is looked at before this lock, so the pass says whose window it is. */
    public static function counts(Request $request): string
    {
        $pass = $request->hasSession() ? PagePass::read($request->session()->get(self::PASS)) : null;

        return 'madad-window:'.($pass === null ? 'at:'.$request->ip() : $pass->user);
    }

    /**
     * Whether a row of the sessions is that of a window: no browser that is signed in. Only what the door itself wrote counts, never a word that
     * somebody typed into a form.
     */
    public static function isSession(string $payload): bool
    {
        $kept = json_decode((string) base64_decode($payload, true), true);

        return is_array($kept) && isset($kept[self::PASS]);
    }

    /** The call whose window this is; null: this is a page of the web. */
    public static function call(Request $request): ?string
    {
        $call = $request->attributes->get(self::PASS);

        return is_string($call) ? $call : null;
    }

    /** The name of [$route], a page after a call: the one of the window in a window. */
    public static function route(Request $request, string $route): string
    {
        return (self::call($request) === null ? 'madad.' : 'madad.window.').$route;
    }

    /** For this request only: nothing of it goes into a session. */
    public static function be(User $person): void
    {
        Auth::shouldUse('web');
        Auth::guard('web')->setUser($person);
    }

    private static function isOfThisCall(Request $request, PagePass $pass, User $person): bool
    {
        [$call, $page] = [$request->route('session'), $request->route('page')];

        return ($call !== null || $page !== null) && ($call === null || $call === $pass->call)
            && ($page === null || $page === CheckPage::of($pass->call, $person, $pass->workspace)?->pageId());
    }
}
