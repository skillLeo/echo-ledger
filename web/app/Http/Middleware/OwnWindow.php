<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\Madad\Window\PagePass;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;

/**
 * Around everything of a page in a window of the app (AG-17, docs/MADAD_API.md): its session is not that of the web. One cookie of its
 * own, sent to these addresses only and gone with the window, and no other one, whatever the rest of the site would set. Whatever is
 * refused or breaks leads a window to OVER, where the app closes it and opens the browser as before; a script gets the plain answer.
 * The app acts on OVER and CLOSED when it is led there, so there is no page at either.
 */
final class OwnWindow
{
    public const COOKIE = 'echoledger_page';

    public const PATH = '/madad/window';

    /** It cannot go on here. */
    public const OVER = self::PATH.'/over';

    /** The person is done with it. */
    public const CLOSED = self::PATH.'/closed';

    public function handle(Request $request, Closure $next): Response
    {
        $web = (array) config('session');
        config(['session' => ['cookie' => self::COOKIE, 'path' => self::PATH, 'expire_on_close' => true, 'same_site' => 'strict', 'http_only' => true, 'lifetime' => min((int) $web['lifetime'], PagePass::HOURS * 60),
            'lottery' => [0, 100]] + $web]); // its shorter life must not clean up the sign-ins of the web, which lie in the same table
        app('session')->driver()->setName(self::COOKIE);
        try {
            /** @var Response $response */
            $response = $next($request);
        } finally {
            config(['session' => $web]);
            app('session')->driver()->setName($web['cookie']);
        }
        $isScript = $request->expectsJson();
        $status = $response->getStatusCode();
        $over = $status >= 400 && $status !== 422 && ! $isScript ? redirect()->to(self::OVER, 303)->withHeaders(['Cache-Control' => 'no-store, private']) : $response;
        $kept = array_filter($response->headers->getCookies(), static fn (Cookie $one): bool => $one->getName() === self::COOKIE);
        foreach ($over->headers->getCookies() as $one) {
            $over->headers->removeCookie($one->getName(), $one->getPath(), $one->getDomain());
        }
        array_walk($kept, static fn (Cookie $one) => $over->headers->setCookie($one));

        return $over;
    }
}
