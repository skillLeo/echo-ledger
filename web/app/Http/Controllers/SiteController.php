<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\AppRelease;
use App\Models\Plan;
use App\Services\Accounts\SignUp;
use App\Services\Entitlements\Entitlements;
use App\Services\Entitlements\Trials;
use App\Support\Company;
use App\Support\SitePages;
use App\Support\SitePricing;
use App\Support\WebsiteV2;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** The public landing page (since v1.5): what EchoLedger is, the apps, sign in. It shows nobody's data. */
final class SiteController
{
    /** What robots.txt keeps crawlers out of: the console, the staff panel, the API, app sign-in and the connector. */
    public const ROBOTS_DISALLOW = ['/app/', '/admin/', '/api/', '/oauth/', '/mcp'];

    public function home(Request $request): View
    {
        // Since v2.0 (ui_v2.website): the new design, with the same words.
        return view(WebsiteV2::on($request) ? 'site.v2.home' : 'site.home', ['hasBuilds' => AppRelease::query()->exists()]);
    }

    /**
     * `/pricing` (since v2.0; for every visitor since v2.1, echoledger.site.pricing): the plans on offer from Admin ›
     * Plans, cheapest first, in rupees or US dollars (SitePricing::currency) and by month or year. A currency picked on
     * the page is kept; the answer varies with what decides the currency, so no cache hands one visitor's to another.
     */
    public function pricing(Request $request, Entitlements $entitlements): Response
    {
        abort_unless(SitePricing::on($request), 404);

        $plans = $entitlements->offered();
        $currency = SitePricing::currency($request);
        $cards = SitePricing::cards($plans);
        $response = response()->view(WebsiteV2::on($request) ? 'site.v2.pricing' : 'site.pricing', [
            'cards' => $cards,
            'comparison' => SitePricing::comparison($plans),
            'currency' => $currency['currency'],
            'guessed' => $currency['guessed'],
            'period' => SitePricing::period($request),
            'saving' => SitePricing::bestYearSaving($cards),
            'freeDays' => Plan::free()->limit('retention_days'),
        ]);
        if ($currency['picked'] !== null) {
            $response->withCookie(cookie(SitePricing::COOKIE, $currency['picked'], 60 * 24 * 365, httpOnly: false));
        }
        $country = config('echoledger.country_header');
        $vary = ['Accept-Language', 'Cookie'];
        if (is_string($country) && $country !== '') {
            $vary[] = $country;
        }

        return $response->setVary($vary, replace: false);
    }

    /**
     * `/interview-coach` (since PR-H01): Call Assistant, the interview and meeting coach: prepare, practise, get help live,
     * the honest-use note, and what each plan on offer gives (Admin › Plans).
     */
    public function interviewCoach(Entitlements $entitlements): View
    {
        return view('site.interview-coach', ['plans' => SitePricing::coach($entitlements->offered()), 'pricing' => SitePricing::on(request()),
            'trial' => app(Trials::class)->on() && Trials::plan() !== null]);
    }

    /** `/refund` (since v2.1): the refund policy, 14 days on the first payment. */
    public function refund(): View
    {
        return view('site.refund');
    }

    /** `/contact` (since v2.1): the company, its address, the support address and WhatsApp. */
    public function contact(): View
    {
        return view('site.contact');
    }

    /** `/about` (since v2.1): the company behind the product and its registrations. */
    public function about(): View
    {
        return view('site.about');
    }

    /** `/security` (since v2.1, PR-H05): how recordings are protected and how to report a security problem. */
    public function security(): View
    {
        return view('site.security');
    }

    /**
     * `/sitemap.xml` (since v2.1, QA-H06): the site's public pages, for search engines; Pricing while it is public.
     */
    public function sitemap(Request $request): Response
    {
        $routes = array_values(array_filter(SitePages::ROUTES, fn (string $route): bool => $route !== 'site.pricing' || SitePricing::on($request)));
        $xml = '<?xml version="1.0" encoding="UTF-8"?>'."\n".'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'."\n";
        foreach ($routes as $route) {
            $xml .= '  <url><loc>'.e(route($route)).'</loc></url>'."\n";
        }

        return response($xml.'</urlset>'."\n", 200, ['Content-Type' => 'application/xml; charset=UTF-8']);
    }

    /**
     * `/robots.txt` (since v2.1, QA-H06): crawlers welcome on the public pages and on shared links (/s/), kept out of the
     * console, the staff panel, the API, sign-in for apps and the connector; and where the sitemap is.
     */
    public function robots(): Response
    {
        $lines = ['User-agent: *', ...array_map(fn (string $path): string => 'Disallow: '.$path, self::ROBOTS_DISALLOW), '', 'Sitemap: '.route('site.sitemap')];

        return response(implode("\n", $lines)."\n", 200, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }

    /**
     * `/.well-known/security.txt` (since v2.1, RFC 9116): where to report a security problem. It expires within the
     * year the RFC allows and is written fresh on each request, so it never goes stale.
     */
    public function securityTxt(): Response
    {
        $lines = [
            'Contact: mailto:'.Company::supportEmail(),
            'Expires: '.now()->utc()->addMonths(6)->startOfDay()->format('Y-m-d\TH:i:s\Z'),
            'Preferred-Languages: en, ur',
            'Canonical: '.route('site.security-txt'),
            'Policy: '.route('site.security'),
        ];

        return response(implode("\n", $lines)."\n", 200, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }

    /** `/sign-up` (since v1.6): the console's sign-up page while sign-up is open, else its sign-in page. */
    public function signUp(SignUp $signUp): RedirectResponse
    {
        return redirect()->to($signUp->open() ? route('filament.app.auth.register') : route('filament.app.auth.login'));
    }
}
