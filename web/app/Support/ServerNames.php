<?php

declare(strict_types=1);

namespace App\Support;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Exception\SuspiciousOperationException;
use Symfony\Component\Mime\Email;

/**
 * The names this server answers to: APP_URL, the main one, where links made for other people point (emails, share
 * links), and ECHOLEDGER_OTHER_URLS, older names that keep working with nothing redirected (an app signed in there
 * stays there). Within a request, links follow the name the request came to when it is one of these; any other Host
 * gets APP_URL, so a made-up Host never reaches a link.
 */
final class ServerNames
{
    /** The container key of the root useRoot() last gave links (null: the request's own). */
    private const ROOT = 'echoledger.links_root';

    /** The main name: APP_URL without the slash at the end. */
    public static function main(): string
    {
        return rtrim((string) config('app.url'), '/');
    }

    /** @return list<string> every name, the main one first, each scheme://host[:port] without the slash at the end */
    public static function all(): array
    {
        $names = [self::main()];
        foreach ((array) config('echoledger.other_urls', []) as $url) {
            $url = rtrim(trim((string) $url), '/');
            $host = parse_url($url, PHP_URL_HOST);
            if (is_string($host) && $host !== '' && ! in_array($url, $names, true)) {
                $names[] = $url;
            }
        }

        return $names;
    }

    /** @return list<string> the hosts of every name, in lower case */
    public static function hosts(): array
    {
        return array_values(array_unique(array_filter(array_map(
            fn (string $url): string => mb_strtolower((string) parse_url($url, PHP_URL_HOST)), self::all()))));
    }

    /** The name with this host (and port, when the name has one), or null when the server has no such name. */
    public static function named(?string $host, ?int $port = null): ?string
    {
        foreach (self::all() as $url) {
            $parts = parse_url($url);
            if (is_string($host) && strcasecmp($host, (string) ($parts['host'] ?? '')) === 0 && ($parts['port'] ?? null) === $port) {
                return $url;
            }
        }

        return null;
    }

    /** Whether [$url] is an address on one of the names (the name itself, or a path or query under it). */
    public static function owns(string $url): bool
    {
        foreach (self::all() as $name) {
            if ($name !== '' && ($url === $name || str_starts_with($url, $name.'/') || str_starts_with($url, $name.'?'))) {
                return true;
            }
        }

        return false;
    }

    /** The name [$request] came to when it is one of the names, else the main one (and outside a request). */
    public static function forRequest(?Request $request): string
    {
        if (! $request instanceof Request) {
            return self::main();
        }
        // Asked of a copy: Symfony refuses a malformed Host once per request, and that refusal belongs to the host
        // check, which answers 400.
        $probe = clone $request;
        try {
            $host = $probe->getHost();
            $port = (int) $probe->getPort();
            $default = $probe->getScheme() === 'https' ? 443 : 80;
        } catch (SuspiciousOperationException) {
            return self::main();
        }

        return self::named($host, $port === $default ? null : $port) ?? self::main();
    }

    /** The name of the request being handled, if any, else the main one. */
    public static function current(): string
    {
        return self::forRequest(app()->bound('request') ? app('request') : null);
    }

    /** Makes links start with [$root] (scheme://host[:port]) from now on; null leaves them to the request. */
    public static function useRoot(?string $root): void
    {
        app()->instance(self::ROOT, $root);
        URL::forceRootUrl($root);
        URL::forceScheme($root === null ? null : (parse_url($root, PHP_URL_SCHEME) ?: null));
    }

    /**
     * What [$make] returns, with its links made on the main name: a link someone else opens later (a share link, an
     * email's) lands there whichever name it was asked for on. A server with one name runs [$make] as it is.
     *
     * @template T
     *
     * @param  Closure(): T  $make
     * @return T
     */
    public static function onMain(Closure $make): mixed
    {
        if (count(self::all()) < 2) {
            return $make();
        }
        $before = app()->bound(self::ROOT) ? app(self::ROOT) : null;
        self::useRoot(self::main());
        try {
            return $make();
        } finally {
            self::useRoot($before);
        }
    }

    /**
     * [$text] with its links to the older names on the main name instead. A signed link stays as it is: its signature
     * covers its name (those are made with onMain()).
     */
    public static function linksOnMain(string $text): string
    {
        $main = self::main();
        foreach (array_slice(self::all(), 1) as $name) {
            $text = (string) preg_replace_callback('~'.preg_quote($name, '~').'(?![\w.-]|:\d)([^\s"\'<>]*)~i',
                fn (array $m): string => str_contains($m[1], 'signature=') ? $m[0] : $main.$m[1], $text);
        }

        return $text;
    }

    /** Moves the links of an email about to be sent to the main name (linksOnMain()). */
    public static function mailOnMain(Email $message): void
    {
        if (count(self::all()) < 2) {
            return;
        }
        if (is_string($html = $message->getHtmlBody())) {
            $message->html(self::linksOnMain($html), $message->getHtmlCharset() ?? 'utf-8');
        }
        if (is_string($text = $message->getTextBody())) {
            $message->text(self::linksOnMain($text), $message->getTextCharset() ?? 'utf-8');
        }
    }
}
