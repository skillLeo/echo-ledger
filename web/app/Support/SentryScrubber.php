<?php

namespace App\Support;

use App\Services\Health\ErrorAlerts;
use Illuminate\Routing\Route;
use Sentry\Breadcrumb;
use Sentry\Event;
use Sentry\EventHint;
use Sentry\UserDataBag;

/**
 * The last step before an error report leaves for Sentry (config/sentry.php's before_send). What goes out: the kind of
 * error, the file and line, the code around it, the request's method and route pattern (/s/{token}, never the address
 * with its tokens, names and ids), and the account id. Messages go through the same clean-up as the error alerts (no
 * email addresses, links, long numbers or quoted names). What never goes out: function arguments, query strings,
 * headers, cookies, bodies, the user's email or name, extra data and the server's host name.
 */
final class SentryScrubber
{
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
