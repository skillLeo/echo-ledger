<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Http\Request;

/**
 * The site's public pages (since v2.1): the only pages the site frame offers to search engines and link previews. The
 * same frame also shows account and sign-in pages (an invitation, an invite link, a device sign-in, account deletion);
 * their address can hold a secret token and their title a workspace's name, so they get no canonical address, no
 * preview and noindex, whatever ECHOLEDGER_SITE_INDEXABLE says.
 */
final class SitePages
{
    /** The routes of the public pages, as in /sitemap.xml. */
    public const ROUTES = ['site.home', 'downloads', 'site.pricing', 'site.interview-coach', 'site.about', 'site.security', 'site.contact', 'site.refund',
        'legal.terms', 'legal.privacy'];

    public static function isPublic(Request $request): bool
    {
        return $request->route() !== null && $request->routeIs(...self::ROUTES);
    }

    /** Whether search engines may index this page: a public page, once the site is open to them. */
    public static function indexable(Request $request): bool
    {
        return self::isPublic($request) && (bool) config('echoledger.site_indexable');
    }
}
