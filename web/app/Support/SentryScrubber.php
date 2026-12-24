<?php

namespace App\Support;

use App\Services\Health\ErrorAlerts;
use Illuminate\Routing\Route;
use ReflectionProperty;
use Sentry\Breadcrumb;
use Sentry\Event;
use Sentry\EventHint;
use Sentry\UserDataBag;

/**
 * The last step before an error report leaves for Sentry (config/sentry.php's before_send). What goes out: the kind of
 * error, the file and line, the code around it, the request's method and route pattern (/s/{token}, never the address
 * with its tokens, names and ids), and the account id. Messages go through the same clean-up as the error alerts (no
 * email addresses, links, IP addresses, long numbers or quoted names). What never goes out: function arguments, query
 * strings, headers, cookies, bodies, the user's email or name, extra data, the server's host name, and any tag or
 * context but the few named here.
 */
final class SentryScrubber
{
    /** The tags that may go out: the artisan command's name (the Sentry package's own). */
    private const TAGS = ['command'];

    /** The contexts that may go out besides the runtime and the system: the ids that tie an error to its request. */
    private const CONTEXTS = ['trace'];

    public static function beforeSend(Event $event, ?EventHint $hint = null): Event
    {
        $message = $event->getMessage();
        if ($message !== null && $message !== '') {
            $event->setMessage(ErrorAlerts::clean($message));
        }

        foreach ($event->getExceptions() as $exception) {
            $exception->setValue(ErrorAlerts::clean($exception->getValue()));
            foreach ($exception->getStacktrace()?->getFrames() ?? [] as $frame) {
                $frame->setVars([]);
            }
        }

        $request = $event->getRequest();
        $event->setRequest(array_filter([
            'method' => isset($request['method']) ? (string) $request['method'] : null,
            'url' => isset($request['url']) ? self::address((string) $request['url']) : null,
        ]));

        $id = $event->getUser()?->getId();
        $event->setUser($id === null ? null : new UserDataBag($id));

        $event->setExtra([]);
        // Only the tags and contexts named above, as the relay does: a later Context::add() or setTag() with a name or an
        // email stays on the server. An event has no way to take a context out, hence the reflection.
        $event->setTags(array_intersect_key($event->getTags(), array_flip(self::TAGS)));
        (new ReflectionProperty(Event::class, 'contexts'))->setValue($event, array_intersect_key($event->getContexts(), array_flip(self::CONTEXTS)));
        // The server's host name, also part of the full kernel line.
        $event->setServerName(null);
        $event->getOsContext()?->setKernelVersion(null);

        if (isset($request['url'])) {
            $event->setTransaction(self::routePattern());
        }

        $event->setBreadcrumb(array_map(fn (Breadcrumb $crumb): Breadcrumb => new Breadcrumb(
            $crumb->getLevel(),
            $crumb->getType(),
            $crumb->getCategory(),
            $crumb->getMessage() === null ? null : ErrorAlerts::clean($crumb->getMessage()),
            [],
            $crumb->getTimestamp(),
        ), $event->getBreadcrumbs()));

        return $event;
    }

    /** The request's address as its route's pattern: the address itself can hold a token, a name or an email anywhere. */
    private static function address(string $url): string
    {
        $parts = parse_url($url);
        $origin = is_array($parts) && isset($parts['host'])
            ? ($parts['scheme'] ?? 'https').'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '')
            : '';

        return $origin.(self::routePattern() ?? '/[no route]');
    }

    private static function routePattern(): ?string
    {
        $route = app()->bound('request') ? request()->route() : null;

        return $route instanceof Route ? '/'.ltrim($route->uri(), '/') : null;
    }
}
