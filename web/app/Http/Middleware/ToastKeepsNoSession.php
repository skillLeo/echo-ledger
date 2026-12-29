<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Filament\Livewire\Notifications;
use Filament\Notifications\Livewire\Notifications as BaseNotifications;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The answer to "this small message closed" says nothing about the session. A message closes itself after some seconds
 * and tells the server so, with the cookies of that moment. When the person presses "Create my account" (or signs in or
 * out) right then, that request changes the session; the closing one still carries the old cookie, and when its answer
 * comes last it would put the old session back: the new customer stood on the sign-in page. So this answer sets neither
 * the session cookie nor the XSRF one; the browser keeps what it has, and its next request renews them.
 *
 * The request itself is worked on as ever, and every other request keeps its cookies, also one that carries another
 * component beside the messages. Outside StartSession, EncryptCookies and the CSRF check (bootstrap/app.php), which set
 * the two. Only the body tells these requests apart, and it comes from the browser: anything it does not know changes
 * nothing.
 */
final class ToastKeepsNoSession
{
    /** The messages' component, by each name a page may give it. */
    private const COMPONENTS = [Notifications::class, BaseNotifications::class, 'notifications'];

    private const CLOSED = ['notificationsClosed', 'notificationClosed'];

    public function handle(Request $request, Closure $next): Response
    {
        $onlyClosed = $this->onlyClosesMessages($request);
        $response = $next($request);
        if ($onlyClosed) {
            foreach ($response->headers->getCookies() as $cookie) {
                if (in_array($cookie->getName(), [config('session.cookie'), 'XSRF-TOKEN'], true)) {
                    $response->headers->removeCookie($cookie->getName(), $cookie->getPath(), $cookie->getDomain());
                }
            }
        }

        return $response;
    }

    private function onlyClosesMessages(Request $request): bool
    {
        if (! $request->route()?->named('*livewire.update') || ! $request->hasHeader('X-Livewire') || ! $request->isJson()) {
            return false;
        }
        $content = (string) $request->getContent();
        // Every press in the console comes by here: only a body with the words in it is read a second time.
        if (! str_contains($content, self::CLOSED[0]) && ! str_contains($content, self::CLOSED[1])) {
            return false;
        }
        $components = self::read($content)['components'] ?? null;
        if (! is_array($components) || $components === []) {
            return false;
        }
        foreach ($components as $component) {
            if (! is_array($component) || ! self::isClosedMessage($component)) {
                return false;
            }
        }

        return true;
    }

    /** @param  array<mixed>  $component */
    private static function isClosedMessage(array $component): bool
    {
        $memo = self::read($component['snapshot'] ?? null)['memo'] ?? null;
        $calls = $component['calls'] ?? null;
        if (! is_array($memo) || ! in_array($memo['name'] ?? null, self::COMPONENTS, true)
            || ($component['updates'] ?? null) !== [] || ! is_array($calls) || $calls === []) {
            return false;
        }
        foreach ($calls as $call) {
            $params = is_array($call) && ($call['method'] ?? null) === '__dispatch' ? ($call['params'] ?? null) : null;
            if (! is_array($params) || ! in_array($params[0] ?? null, self::CLOSED, true)) {
                return false;
            }
        }

        return true;
    }

    /** @return array<mixed> what the text holds, or nothing when it is no JSON list or object */
    private static function read(mixed $json): array
    {
        $read = is_string($json) ? json_decode($json, true) : null;

        return is_array($read) ? $read : [];
    }
}
